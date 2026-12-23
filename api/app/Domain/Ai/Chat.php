<?php

declare(strict_types=1);

namespace App\Domain\Ai;

use App\Domain\Ai\Runs\RunViews;
use App\Jobs\Ai\StartAgentRunJob;
use App\Models\AiJob;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\Enums\AiJobKind;
use App\Models\Enums\AiJobStatus;
use App\Models\Enums\ChatMessageStatus;
use App\Models\Enums\ChatRole;
use App\Models\PlanProposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The coach chat (Trener): threads, their messages, and sending one -
 * which stores the athlete's message, an empty assistant message that the run fills, and the
 * run itself, then queues it. One run at a time per thread. The assistant message is written
 * once, when the run ends (RunFinisher), from the run's events: its text and one compact block
 * per tool call. A thread's title is the first words of its first message (no model call).
 *
 * Message content is a list of blocks in the order they happened:
 *   {type: "text", text}
 *   {type: "tool", id, tool, name, allowed, args, ok, ms, error}   (tool: the app tool's name;
 *       name: what the model asked for when it was not an app tool - it was refused)
 *   {type: "questions", items} on an answer that asked with a form, {type: "answers", message_id,
 *       items} on the athlete's message that answered it (Questions)
 */
final class Chat
{
    public const TITLE_WORDS = 7;

    public const TITLE_CHARS = 60;

    /** @return list<array<string, mixed>> */
    public static function threads(bool $archived): array
    {
        $threads = ChatThread::query()
            ->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->orderByRaw('coalesce(last_message_at, created_at) desc')->orderByDesc('id')->limit(200)->get();
        $ids = $threads->modelKeys();
        $active = AiJob::query()->whereIn('chat_thread_id', $ids)
            ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])
            ->pluck('id', 'chat_thread_id');
        $pending = PlanProposal::query()->whereIn('chat_thread_id', $ids)->where('status', 'pending')
            ->selectRaw('chat_thread_id, count(*) as n')->groupBy('chat_thread_id')->pluck('n', 'chat_thread_id');

        return $threads->map(fn (ChatThread $t) => self::threadView($t, $active[$t->getKey()] ?? null, (int) ($pending[$t->getKey()] ?? 0)))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function threadView(ChatThread $t, mixed $activeRunId = false, ?int $pendingProposals = null): array
    {
        if ($activeRunId === false) {
            $activeRunId = AiJob::query()->where('chat_thread_id', $t->getKey())
                ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])->value('id');
        }
        $pendingProposals ??= PlanProposal::query()->where('chat_thread_id', $t->getKey())->where('status', 'pending')->count();

        return [
            'id' => (int) $t->getKey(),
            'title' => $t->title,
            'archived' => $t->archived_at !== null,
            'archived_at' => $t->archived_at?->toIso8601String(),
            'last_message_at' => $t->last_message_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
            'active_run_id' => $activeRunId === null ? null : (int) $activeRunId,
            'pending_proposals' => $pendingProposals,
        ];
    }

    /**
     * POST /api/v1/ai/threads: a new thread, empty or with its first message.
     *
     * @param  array<string, mixed>  $body  {title?, message?, client_id?}
     * @return array<string, mixed>
     */
    public static function create(User $user, array $body): array
    {
        $data = AiError::validate($body, [
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'message' => ['sometimes', 'nullable', 'string', 'max:'.(int) config('ai.chat.max_text_chars', 8000)],
            'client_id' => ['sometimes', 'nullable', 'string', 'uuid'],
        ]);
        $text = trim((string) ($data['message'] ?? ''));
        if ($text !== '' && ($replay = self::replay($data['client_id'] ?? null)) !== null) {
            return $replay;
        }
        $title = trim((string) ($data['title'] ?? ''));
        if ($text === '') {
            $thread = ChatThread::query()->create(['title' => $title !== '' ? mb_substr($title, 0, 120) : null]);

            return ['thread' => self::threadView($thread, null, 0)];
        }

        // one transaction: a send that is refused (AI off, budget, rate) leaves no empty thread
        return DB::transaction(function () use ($user, $title, $text, $data): array {
            $thread = ChatThread::query()->create(['title' => $title !== '' ? mb_substr($title, 0, 120) : null]);

            return self::send($user, $thread, ['text' => $text, 'client_id' => $data['client_id'] ?? null]);
        });
    }

    /**
     * PATCH /api/v1/ai/threads/{thread}: {title?, archived?}
     *
     * @param  array<string, mixed>  $body
     */
    public static function update(ChatThread $thread, array $body): ChatThread
    {
        $data = AiError::validate($body, [
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'archived' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('title', $data)) {
            $title = trim((string) ($data['title'] ?? ''));
            $thread->title = $title === '' ? null : $title;
        }
        if (array_key_exists('archived', $data)) {
            $thread->archived_at = $data['archived'] ? ($thread->archived_at ?? now()) : null;
        }
        $thread->save();

        return $thread;
    }

    /**
     * GET /api/v1/ai/threads/{thread}: the thread and its messages, newest page first in
     * chronological order (?before=<message id> pages back, ?limit= 1-100).
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function show(ChatThread $thread, array $query): array
    {
        $data = AiError::validate($query, [
            'before' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $limit = (int) ($data['limit'] ?? 50);
        $rows = ChatMessage::query()->where('chat_thread_id', $thread->getKey())
            ->whereIn('role', [ChatRole::User->value, ChatRole::Assistant->value])
            ->when(isset($data['before']), fn ($q) => $q->where('id', '<', (int) $data['before']))
            ->orderByDesc('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->reverse()->values();
        $proposals = PlanProposal::query()->whereIn('ai_job_id', $rows->pluck('ai_job_id')->filter()->all())
            ->orderBy('id')->get(['id', 'ai_job_id'])->groupBy('ai_job_id');

        return [
            'thread' => self::threadView($thread),
            'messages' => $rows->map(fn (ChatMessage $m) => self::messageView($m,
                $m->ai_job_id === null ? [] : ($proposals[$m->ai_job_id] ?? collect())->pluck('id')->map(fn ($id) => (int) $id)->all()))->all(),
            'has_more' => $more,
        ];
    }

    /**
     * POST /api/v1/ai/threads/{thread}/messages: {text, client_id?}, or {answers, client_id?} for
     * the form the coach's last answer asked with (Questions). A resent client_id gets the same
     * messages and run back (nothing is stored or run twice).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function send(User $user, ChatThread $thread, array $body): array
    {
        $data = AiError::validate($body, [
            'text' => ['required_without:answers', 'string', 'max:'.(int) config('ai.chat.max_text_chars', 8000)],
            'answers' => ['sometimes', 'array'],
            'answers.message_id' => ['required_with:answers', 'integer', 'min:1'],
            'answers.items' => ['required_with:answers', 'array', 'list', 'max:4'],
            'answers.items.*.id' => ['required', 'string', 'max:8', 'distinct'],
            'answers.items.*.picked' => ['sometimes', 'array', 'list', 'max:6'],
            'answers.items.*.picked.*' => ['integer', 'min:0', 'max:5'],
            'answers.items.*.other' => ['sometimes', 'nullable', 'string', 'max:'.Questions::OTHER_CHARS],
            'client_id' => ['sometimes', 'nullable', 'string', 'uuid'],
        ]);
        $answers = $data['answers'] ?? null;
        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '' && $answers === null) {
            throw AiError::field('text', 'required', 'The message is empty.');
        }
        if (($replay = self::replay($data['client_id'] ?? null)) !== null) {
            return $replay;
        }
        if ($thread->archived_at !== null) {
            throw AiError::conflict('thread_archived', 'This conversation is archived; restore it to write in it.');
        }
        $active = AiJob::query()->where('chat_thread_id', $thread->getKey())
            ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])->first();
        if ($active !== null) {
            throw AiError::conflict('run_in_progress', 'The coach is still answering in this conversation.', ['run' => RunViews::run($active)]);
        }
        $settings = Access::assertCanStart($user, Access::CHAT);

        [$userMessage, $assistant, $job] = DB::transaction(function () use ($user, $thread, $text, $answers, $data, $settings): array {
            $locked = ChatThread::query()->whereKey($thread->getKey())->lockForUpdate()->firstOrFail();
            $busy = AiJob::query()->where('chat_thread_id', $locked->getKey())
                ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])->first();
            if ($busy !== null) {
                throw AiError::conflict('run_in_progress', 'The coach is still answering in this conversation.', ['run' => RunViews::run($busy)]);
            }
            $content = [['type' => 'text', 'text' => $text]];
            if ($answers !== null) {
                // under the lock: of two taps on the form, the second finds it closed
                $said = Questions::answer($user, $locked, $answers);
                $content = [['type' => 'text', 'text' => $said['text']], $said['block']];
            }
            $userMessage = ChatMessage::query()->create([
                'chat_thread_id' => $locked->getKey(),
                'role' => ChatRole::User->value,
                'content' => $content,
                'status' => ChatMessageStatus::Complete->value,
                'client_id' => $data['client_id'] ?? null,
            ]);
            $job = AiJob::query()->create([
                'kind' => AiJobKind::Chat->value,
                'status' => AiJobStatus::Queued->value,
                'chat_thread_id' => $locked->getKey(),
                'input' => ['user_message_id' => (int) $userMessage->getKey()],
                'provider' => $settings->provider?->value,
                'model' => (string) $settings->model,
                'effort' => (string) $settings->effort,
            ]);
            $assistant = ChatMessage::query()->create([
                'chat_thread_id' => $locked->getKey(),
                'ai_job_id' => $job->getKey(),
                'role' => ChatRole::Assistant->value,
                'content' => [],
                'status' => ChatMessageStatus::Streaming->value,
                'model' => (string) $settings->model,
            ]);
            $locked->last_message_at = now();
            if ($locked->title === null) {
                $locked->title = self::title($text);
            }
            if ($locked->model === null) {
                $locked->model = (string) $settings->model;
            }
            $locked->save();
            StartAgentRunJob::dispatch((int) $job->getKey())->afterCommit();

            return [$userMessage, $assistant, $job];
        });

        return [
            'thread' => self::threadView($thread->refresh()),
            'user_message' => self::messageView($userMessage),
            'assistant_message' => self::messageView($assistant->refresh()),
            'run' => RunViews::run($job->refresh(), (int) $assistant->getKey()),
        ];
    }

    /**
     * POST /api/v1/ai/threads/{thread}/regenerate: answer the athlete's last message again. Only
     * the thread's last message, when it is the coach's answer and its run has ended; the old
     * answer is replaced (deleted - its run, tokens and cost stay on ai_jobs), its proposals are
     * withdrawn (Proposals::withdraw), and a new run answers the same message. Refused when a proposal
     * of that answer was accepted already (the plan changed because of it).
     *
     * @return array<string, mixed> as send(): {thread, user_message, assistant_message, run}
     */
    public static function regenerate(User $user, ChatThread $thread): array
    {
        if ($thread->archived_at !== null) {
            throw AiError::conflict('thread_archived', 'This conversation is archived; restore it to write in it.');
        }
        $active = AiJob::query()->where('chat_thread_id', $thread->getKey())
            ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])->first();
        if ($active !== null) {
            throw AiError::conflict('run_in_progress', 'The coach is still answering in this conversation.', ['run' => RunViews::run($active)]);
        }
        [$old, $userMessage] = self::lastAnswer($thread);
        if (PlanProposal::query()->where('ai_job_id', $old->ai_job_id)->where('status', 'accepted')->exists()) {
            throw AiError::conflict('proposal_accepted', 'A change this answer proposed was accepted; ask a new question instead.');
        }
        $settings = Access::assertCanStart($user, Access::CHAT);

        [$assistant, $job] = DB::transaction(function () use ($thread, $settings): array {
            $locked = ChatThread::query()->whereKey($thread->getKey())->lockForUpdate()->firstOrFail();
            $busy = AiJob::query()->where('chat_thread_id', $locked->getKey())
                ->whereIn('status', [AiJobStatus::Queued->value, AiJobStatus::Running->value])->first();
            if ($busy !== null) {
                throw AiError::conflict('run_in_progress', 'The coach is still answering in this conversation.', ['run' => RunViews::run($busy)]);
            }
            // read again under the lock: a second tap finds the new answer streaming and stops here
            [$old, $userMessage] = self::lastAnswer($locked);
            Proposals::withdraw((int) $old->ai_job_id);
            $old->delete();
            $job = AiJob::query()->create([
                'kind' => AiJobKind::Chat->value,
                'status' => AiJobStatus::Queued->value,
                'chat_thread_id' => $locked->getKey(),
                'input' => ['user_message_id' => (int) $userMessage->getKey(), 'regenerated' => true],
                'provider' => $settings->provider?->value,
                'model' => (string) $settings->model,
                'effort' => (string) $settings->effort,
            ]);
            $assistant = ChatMessage::query()->create([
                'chat_thread_id' => $locked->getKey(),
                'ai_job_id' => $job->getKey(),
                'role' => ChatRole::Assistant->value,
                'content' => [],
                'status' => ChatMessageStatus::Streaming->value,
                'model' => (string) $settings->model,
            ]);
            $locked->last_message_at = now();
            $locked->save();
            StartAgentRunJob::dispatch((int) $job->getKey())->afterCommit();

            return [$assistant, $job];
        });

        return [
            'thread' => self::threadView($thread->refresh()),
            'user_message' => self::messageView($userMessage),
            'assistant_message' => self::messageView($assistant->refresh()),
            'run' => RunViews::run($job->refresh(), (int) $assistant->getKey()),
        ];
    }

    /**
     * The thread's last message when it is an answer that can be regenerated, and the athlete's
     * message it answered.
     *
     * @return array{0: ChatMessage, 1: ChatMessage}
     */
    private static function lastAnswer(ChatThread $thread): array
    {
        /** @var ChatMessage|null $last */
        $last = ChatMessage::query()->where('chat_thread_id', $thread->getKey())
            ->whereIn('role', [ChatRole::User->value, ChatRole::Assistant->value])->orderByDesc('id')->first();
        $job = $last?->ai_job_id === null ? null : AiJob::query()->find($last->ai_job_id);
        $userMessageId = $job?->input['user_message_id'] ?? null;
        /** @var ChatMessage|null $userMessage */
        $userMessage = is_int($userMessageId) || is_string($userMessageId)
            ? ChatMessage::query()->where('chat_thread_id', $thread->getKey())->where('role', ChatRole::User->value)->find((int) $userMessageId)
            : null;
        if ($last === null || $last->role !== ChatRole::Assistant || $last->status === ChatMessageStatus::Streaming || $userMessage === null) {
            throw AiError::conflict('nothing_to_regenerate', 'Only the last answer of a conversation can be asked again, once it has ended.');
        }

        return [$last, $userMessage];
    }

    /** @return array<string, mixed>|null the earlier answer to a resent message */
    private static function replay(?string $clientId): ?array
    {
        if ($clientId === null || $clientId === '') {
            return null;
        }
        /** @var ChatMessage|null $userMessage */
        $userMessage = ChatMessage::query()->where('client_id', $clientId)->first();
        if ($userMessage === null) {
            return null;
        }
        // the newest run of that message: an answer may have been regenerated since
        $job = AiJob::query()->where('chat_thread_id', $userMessage->chat_thread_id)
            ->where('input->user_message_id', (string) $userMessage->getKey())->orderByDesc('id')->first();
        $assistant = $job === null ? null : ChatMessage::query()->where('ai_job_id', $job->getKey())->where('role', ChatRole::Assistant->value)->first();
        $thread = ChatThread::query()->findOrFail($userMessage->chat_thread_id);

        return [
            'thread' => self::threadView($thread),
            'user_message' => self::messageView($userMessage),
            'assistant_message' => $assistant === null ? null : self::messageView($assistant),
            'run' => $job === null ? null : RunViews::run($job, $assistant?->getKey()),
            'replayed' => true,
        ];
    }

    /**
     * @param  list<int>|null  $proposalIds
     * @return array<string, mixed>
     */
    public static function messageView(ChatMessage $m, ?array $proposalIds = null): array
    {
        $blocks = array_values(array_filter((array) $m->content, 'is_array'));
        if ($proposalIds === null) {
            $proposalIds = $m->ai_job_id === null ? [] : PlanProposal::query()->where('ai_job_id', $m->ai_job_id)
                ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
        $assistant = $m->role === ChatRole::Assistant;

        return [
            'id' => (int) $m->getKey(),
            'thread_id' => (int) $m->chat_thread_id,
            'role' => $m->role->value,
            'status' => $m->status->value,
            'text' => self::plainText($blocks),
            'blocks' => $blocks,
            'run_id' => $m->ai_job_id === null ? null : (int) $m->ai_job_id,
            'error' => $assistant && $m->error !== null ? ['kind' => (string) $m->error, 'message' => RunViews::ERRORS[$m->error] ?? RunViews::ERRORS['internal']] : null,
            'model' => $assistant ? $m->model : null,
            'usage' => $assistant && $m->status !== ChatMessageStatus::Streaming ? [
                'input_tokens' => $m->input_tokens,
                'output_tokens' => $m->output_tokens,
                'cache_read_tokens' => $m->cache_read_tokens,
                'cache_write_tokens' => $m->cache_write_tokens,
                'cost_usd' => $m->cost_usd === null ? null : (float) $m->cost_usd,
            ] : null,
            'proposal_ids' => $proposalIds,
            'client_id' => $m->client_id,
            'created_at' => $m->created_at?->toIso8601String(),
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The stored blocks of an answer, from the run's events (RunEvents): text in order, one block
     * per tool call, the text of a message the safety filter withheld dropped. $fallback (the
     * worker's final text) is used when no text arrived as deltas.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    public static function blocks(array $events, ?string $fallback = null): array
    {
        $blocks = [];
        $tools = [];
        $refused = [];
        foreach ($events as $e) {
            switch ($e['type'] ?? null) {
                case 'text_delta':
                    $text = (string) ($e['text'] ?? '');
                    $mid = $e['message_id'] ?? null;
                    $last = array_key_last($blocks);
                    if ($last !== null && $blocks[$last]['type'] === 'text' && ($blocks[$last]['message_id'] ?? null) === $mid) {
                        $blocks[$last]['text'] .= $text;
                    } else {
                        $blocks[] = ['type' => 'text', 'text' => $text, 'message_id' => $mid];
                    }
                    break;
                case 'tool_start':
                    $tools[(string) ($e['id'] ?? count($blocks))] = count($blocks);
                    $blocks[] = [
                        'type' => 'tool',
                        'id' => isset($e['id']) ? (string) $e['id'] : null,
                        'tool' => $e['tool'] ?? null,
                        'name' => ($e['allowed'] ?? false) ? null : ($e['name'] ?? null),
                        'allowed' => (bool) ($e['allowed'] ?? false),
                        'args' => isset($e['args']) ? mb_substr((string) $e['args'], 0, 160) : null,
                        'ok' => null,
                        'ms' => null,
                        'error' => null,
                    ];
                    break;
                case 'tool_end':
                    $at = $tools[(string) ($e['id'] ?? '')] ?? null;
                    if ($at !== null) {
                        $blocks[$at]['ok'] = (bool) ($e['ok'] ?? false);
                        $blocks[$at]['ms'] = isset($e['ms']) ? (int) $e['ms'] : null;
                        $blocks[$at]['error'] = isset($e['error']) ? mb_substr((string) $e['error'], 0, 200) : null;
                    }
                    break;
                case 'error':
                    if (($e['kind'] ?? null) === 'refused' && isset($e['message_id'])) {
                        $refused[] = $e['message_id'];
                    }
                    break;
            }
        }
        $out = [];
        $hasText = false;
        foreach ($blocks as $b) {
            if ($b['type'] === 'text') {
                if (in_array($b['message_id'], $refused, true) || trim($b['text']) === '') {
                    continue;
                }
                unset($b['message_id']);
                $hasText = true;
            }
            $out[] = $b;
        }
        if (! $hasText && $fallback !== null && trim($fallback) !== '') {
            $out[] = ['type' => 'text', 'text' => $fallback];
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $blocks */
    public static function plainText(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $b) {
            if (($b['type'] ?? null) === 'text' && is_string($b['text'] ?? null) && trim($b['text']) !== '') {
                $parts[] = trim($b['text']);
            }
        }

        return implode("\n\n", $parts);
    }

    /** A thread's title from its first message: its first words, on one line. */
    public static function title(string $text): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text));
        $words = preg_split('/ /u', $flat) ?: [];
        $title = implode(' ', array_slice($words, 0, self::TITLE_WORDS));
        $cut = count($words) > self::TITLE_WORDS;
        if (mb_strlen($title) > self::TITLE_CHARS) {
            $title = rtrim(mb_substr($title, 0, self::TITLE_CHARS - 1));
            $cut = true;
        }
        $title = rtrim($title, " \t,.;:-");

        return $title === '' ? '…' : $title.($cut ? '…' : '');
    }
}
