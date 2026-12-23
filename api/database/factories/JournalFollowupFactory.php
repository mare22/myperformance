<?php

namespace Database\Factories;

use App\Models\JournalEntry;
use App\Models\JournalFollowup;
use Database\Factories\Concerns\OwnedChild;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<JournalFollowup> */
class JournalFollowupFactory extends Factory
{
    use OwnedChild;

    public function definition(): array
    {
        return [
            // rows hang under an injury or an illness, never under a note
            'journal_entry_id' => fn (array $attributes) => $this->parentFor(JournalEntry::class)($attributes)->injury(),
            'user_id' => $this->userOf(JournalEntry::class, 'journal_entry_id'),
            'local_date' => $this->columnOf(JournalEntry::class, 'journal_entry_id', 'local_date'),
            'kind' => 'log',
            'rating' => 3,
            'note' => 'Synthetic row.',
        ];
    }

    /** The record's closing: only a note. */
    public function closed(): static
    {
        return $this->state(fn () => ['kind' => 'closed', 'rating' => null, 'note' => null]);
    }

    public function reopened(): static
    {
        return $this->state(fn () => ['kind' => 'reopened']);
    }
}
