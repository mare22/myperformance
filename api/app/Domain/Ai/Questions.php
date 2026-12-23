<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Enums\ChatRole;
use App\Models\User;

/**
 * The coach's questions as a form in the chat (ask_athlete) and the athlete's answers to it.
 *
 * The form is a block of the answer that asked it: {type: "questions", items: [{id, header,
 * question, multi, options: [{label, description}]}]}. It is written while the run is still going
 * and kept when the run's text is stored (RunFinisher). The answers are the athlete's next message:
 * their words for the coach (a line per question) and a block {type: "answers", message_id, items:
 * [{id, header, question, labels, other}]} for the screen. A form is open only while its answer is
 * the last message of the conversation: writing anything else instead closes it.
 */
final class Questions
{
    public const OTHER_CHARS = 500;

    /**
     * Store the form with the answer this run is writing.
     *
     * @param  list<array<string, mixed>>  $questions  checked against AskAthleteTool's schema
     * @return int how many were asked
     */
    public static function ask(McpRun $run, array $questions): int
    {
        /** @var ChatMessage|null $message */
        $message = ChatMessage::query()->where('ai_job_id', $run->runId())->where('role', ChatRole::Assistant->value)->lockForUpdate()->first();
        if ($message === null) {
            throw ToolError::of('not_in_chat', 'There is no conversation to ask in. Ask in your answer instead.');
        }
        if (self::blocks((array) $message->content) !== []) {
            throw ToolError::of('already_asked', 'This answer has asked its questions. End it now and wait for the athlete.');
        }
        $items = [];
        foreach (array_values($questions) as $i => $q) {
            $options = [];
            foreach ($q['options'] as $o) {
                $label = self::line($o['label']);
                if ($label !== '' && ! in_array($label, array_column($options, 'label'), true)) {
                    $description = self::line($o['description'] ?? '');
                    $options[] = ['label' => $label, 'description' => $description === '' ? null : $description];
                }
            }
            if (count($options) < 2) {
                throw ToolError::of('invalid_arguments', "questions[{$i}] needs at least two different options.");
            }
            $items[] = ['id' => 'q'.($i + 1), 'header' => self::line($q['header']), 'question' => self::line($q['question']),
                'multi' => (bool) ($q['multi'] ?? false), 'options' => $options];
        }
        $message->content = [...array_values((array) $message->content), ['type' => 'questions', 'items' => $items]];
        $message->save();

        return count($items);
    }

    /**
     * The form blocks of a stored message.
     *
     * @param  array<int, mixed>  $content
     * @return list<array<string, mixed>>
     */
    public static function blocks(array $content): array
    {
        return array_values(array_filter($content, fn ($b) => is_array($b) && ($b['type'] ?? null) === 'questions'));
    }

    /**
     * The athlete's answers as the message they become. An option is picked by its place in the
     * list, so the words stored are the form's own; a question with nothing picked was skipped.
     *
     * @param  array<string, mixed>  $answers  {message_id, items: [{id, picked: [index], other}]}, validated
     * @return array{text: string, block: array<string, mixed>}
     */
    public static function answer(User $user, ChatThread $thread, array $answers): array
    {
        /** @var ChatMessage|null $last */
        $last = ChatMessage::query()->where('chat_thread_id', $thread->getKey())
            ->whereIn('role', [ChatRole::User->value, ChatRole::Assistant->value])->orderByDesc('id')->first();
        $form = $last === null || $last->role !== ChatRole::Assistant ? null : (self::blocks((array) $last->content)[0] ?? null);
        if ($form === null || (int) $last->getKey() !== (int) $answers['message_id']) {
            throw AiError::conflict('questions_closed', 'These questions are no longer open: the conversation went on.');
        }
        $given = array_column($answers['items'], null, 'id');
        $locale = $user->locale instanceof \BackedEnum ? $user->locale->value : $user->locale;
        $skipped = $locale === 'en' ? '(skipped)' : '(preskočeno)';
        $lines = [];
        $items = [];
        foreach ($form['items'] as $q) {
            $picked = array_values(array_unique(array_map('intval', $given[$q['id']]['picked'] ?? [])));
            sort($picked);
            foreach ($picked as $at) {
                if (! isset($q['options'][$at])) {
                    throw AiError::field('answers', 'invalid', 'An answer names an option the question does not have.');
                }
            }
            $other = self::line($given[$q['id']]['other'] ?? '');
            if (! $q['multi'] && count($picked) + ($other === '' ? 0 : 1) > 1) {
                throw AiError::field('answers', 'too_big', 'This question takes one answer.');
            }
            $labels = array_map(fn (int $at) => $q['options'][$at]['label'], $picked);
            $items[] = ['id' => $q['id'], 'header' => $q['header'], 'question' => $q['question'], 'labels' => $labels, 'other' => $other === '' ? null : $other];
            $said = array_filter([...$labels, $other], fn (string $s) => $s !== '');
            $lines[] = $q['question']."\n→ ".($said === [] ? $skipped : implode('; ', $said));
        }

        return ['text' => implode("\n\n", $lines), 'block' => ['type' => 'answers', 'message_id' => (int) $last->getKey(), 'items' => $items]];
    }

    /** A form in words, for the prompt of the next run. */
    public static function asText(array $block): string
    {
        $lines = [];
        foreach ($block['items'] ?? [] as $q) {
            $lines[] = '- '.$q['question'].' ['.implode(' | ', array_column($q['options'], 'label')).']';
        }

        return $lines === [] ? '' : "(asked as a form)\n".implode("\n", $lines);
    }

    private static function line(?string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', (string) $text));
    }
}
