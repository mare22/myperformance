<?php

declare(strict_types=1);

namespace App\Domain\Ai;

/**
 * Checks a tool call's arguments against the tool's own JSON schema before anything runs, so the
 * schema the model is shown is also the rule the server enforces: every object closed
 * (`additionalProperties: false` - a `user_id`, an email or a thread id the model adds is refused,
 * never read), types, enums, bounds, lengths, required keys. A small subset of JSON Schema: the
 * keywords the tools in this folder use.
 */
final class ArgumentSchema
{
    /**
     * The first problem with $value, as a sentence naming the path, or null when it fits.
     *
     * @param  array<string, mixed>  $schema
     */
    public static function problem(array $schema, mixed $value, string $path = 'arguments'): ?string
    {
        $types = (array) ($schema['type'] ?? []);
        if ($types !== [] && ! self::isOneOf($value, $types)) {
            return "{$path} must be ".implode(' or ', $types).', got '.self::kind($value).'.';
        }
        if ($value === null) {
            return null;
        }
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return "{$path} must be one of: ".implode(', ', array_map(fn ($v) => json_encode($v), $schema['enum'])).'.';
        }
        if (is_string($value)) {
            $length = mb_strlen($value);
            if (isset($schema['minLength']) && $length < $schema['minLength']) {
                return "{$path} is too short (at least {$schema['minLength']} characters).";
            }
            if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
                return "{$path} is too long (at most {$schema['maxLength']} characters).";
            }
            if (isset($schema['pattern']) && preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/u', $value) !== 1) {
                return "{$path} does not have the expected form ({$schema['pattern']}).";
            }
        }
        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                return "{$path} must be at least {$schema['minimum']}.";
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                return "{$path} must be at most {$schema['maximum']}.";
            }
            if (isset($schema['exclusiveMinimum']) && $value <= $schema['exclusiveMinimum']) {
                return "{$path} must be more than {$schema['exclusiveMinimum']}.";
            }
        }
        if (is_array($value) && self::isList($value) && in_array('array', $types, true)) {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                return "{$path} needs at least {$schema['minItems']} item(s).";
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                return "{$path} takes at most {$schema['maxItems']} item(s).";
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($value as $i => $item) {
                    if (($problem = self::problem($schema['items'], $item, "{$path}[{$i}]")) !== null) {
                        return $problem;
                    }
                }
            }

            return null;
        }
        if (is_array($value) && in_array('object', $types, true)) {
            $properties = (array) ($schema['properties'] ?? []);
            foreach ((array) ($schema['required'] ?? []) as $key) {
                if (! array_key_exists($key, $value)) {
                    return "{$path}.{$key} is required.";
                }
            }
            if (($schema['additionalProperties'] ?? true) === false) {
                foreach (array_keys($value) as $key) {
                    if (! array_key_exists((string) $key, $properties)) {
                        $known = $properties === [] ? 'none' : implode(', ', array_keys($properties));

                        return "{$path}.{$key} is not an argument of this tool (known: {$known}). "
                            .'The tool always acts for the signed-in user of this run; it takes no user, email or thread.';
                    }
                }
            }
            foreach ($value as $key => $item) {
                if (isset($properties[$key]) && ($problem = self::problem($properties[$key], $item, "{$path}.{$key}")) !== null) {
                    return $problem;
                }
            }
        }

        return null;
    }

    /** @param  list<string>  $types */
    private static function isOneOf(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'null' => $value === null,
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 2 ** 53),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && self::isList($value),
                'object' => is_array($value) && ($value === [] || ! self::isList($value)),
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<mixed>  $value */
    private static function isList(array $value): bool
    {
        return array_is_list($value);
    }

    private static function kind(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'a boolean',
            is_int($value) => 'an integer',
            is_float($value) => 'a number',
            is_string($value) => 'a string',
            is_array($value) && $value !== [] && array_is_list($value) => 'an array',
            is_array($value) => 'an object',
            default => gettype($value),
        };
    }
}
