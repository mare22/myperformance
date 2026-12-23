<?php

namespace Database\Factories;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ChatMessage> */
class ChatMessageFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            'chat_thread_id' => $this->parentFor(ChatThread::class),
            'user_id' => $this->userOf(ChatThread::class, 'chat_thread_id'),
            'role' => 'user',
            'content' => [['type' => 'text', 'text' => 'A synthetic question.']],
            'status' => 'complete',
        ];
    }
}
