<?php

declare(strict_types=1);

namespace App\Domain\Nutrition\Support;

use App\Models\Enums\MealSlot;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Reading a write's body. Validation errors are 422 `{code: "invalid", message, errors: {field:
 * [code...]}}` where every code is a stable snake_case word the screen translates (`required`,
 * `numeric`, `between`, `in`, `unknown_unit`, `weaker_source`...), never an English sentence.
 *
 * A PATCH merges field by field: a key that is present is written (null clears it), a key that
 * is absent is left alone - present() tells the two apart.
 */
final class Input
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function validate(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->failed() as $field => $failed) {
                $errors[$field] = array_values(array_unique(array_map(
                    fn (string $rule) => Str::snake(class_basename($rule)),
                    array_keys($failed),
                )));
            }
            self::throw($errors);
        }

        return $validator->validated();
    }

    /**
     * A JSON boolean under one of the named keys is 422 `integer` for that key: the validator's
     * number rules would read `true` as 1. `$prefix` names where the keys live ("zones.2.").
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    public static function refuseBooleans(array $data, array $keys, string $prefix = ''): void
    {
        $errors = [];
        foreach ($keys as $key) {
            if (is_bool($data[$key] ?? null)) {
                $errors[$prefix.$key] = ['integer'];
            }
        }
        if ($errors !== []) {
            self::throw($errors);
        }
    }

    /** A 422 for one field and one code. */
    public static function fail(string $field, string $code, array $extra = []): never
    {
        self::throw([$field => [$code]], $extra);
    }

    /** @param array<string, list<string>> $errors */
    public static function throw(array $errors, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(
            ['code' => 'invalid', 'message' => 'The given data was invalid.', 'errors' => $errors] + $extra, 422,
        ));
    }

    /** @return array<string, mixed> the JSON body (empty when there is none) */
    public static function body(Request $request): array
    {
        $json = $request->json()->all();

        return is_array($json) && $json !== [] ? $json : $request->all();
    }

    /** @param array<string, mixed> $body */
    public static function present(array $body, string $key): bool
    {
        return array_key_exists($key, $body);
    }

    /**
     * A number typed with a decimal comma or point (both are accepted, like the web's
     * parseDecimal); null for an empty value; the raw value back when it is not a number, so the
     * validator names it.
     */
    public static function decimal(mixed $value): mixed
    {
        if (is_string($value)) {
            $text = trim(str_replace(["\u{00A0}", ' '], '', $value));
            if ($text === '') {
                return null;
            }
            if (preg_match('/^-?\d+([.,]\d+)?$/', $text)) {
                return (float) str_replace(',', '.', $text);
            }
        }

        return $value;
    }

    /**
     * The body with the named keys read as decimals (see decimal()).
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function decimals(array $body, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $body)) {
                $body[$key] = self::decimal($body[$key]);
            }
        }

        return $body;
    }

    /**
     * The body with the named keys read as meal slots (see MealSlot::read()).
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function slots(array $body, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $body)) {
                $body[$key] = MealSlot::read($body[$key]);
            }
        }

        return $body;
    }
}
