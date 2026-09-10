<?php

namespace App\Services\AI;

use Illuminate\Support\Collection;

/**
 * Outcome of importing an AI Question Bank generate response into canonical
 * `questions`. Drives the partial-success reporting in the controller response.
 */
final class QuestionBankImportResult
{
    /**
     * @param  Collection<int, \App\Models\Question>  $imported
     * @param  list<array<string, mixed>>  $skipped  each: {ai_question_id?, reason, detail?}
     */
    public function __construct(
        public readonly int $requested,
        public readonly int $generated,
        public readonly Collection $imported,
        public readonly array $skipped,
    ) {
    }

    public function importedCount(): int
    {
        return $this->imported->count();
    }

    public function skippedCount(): int
    {
        return count($this->skipped);
    }

    public function isEmpty(): bool
    {
        return $this->imported->isEmpty();
    }

    /**
     * True when nothing was imported and every skipped item was skipped only
     * because it already exists (already_imported / duplicate_in_response) —
     * i.e. a harmless no-op, not a generation failure.
     */
    public function isBenignNoop(): bool
    {
        if (! $this->isEmpty() || $this->skipped === []) {
            return false;
        }

        foreach ($this->skipped as $skip) {
            if (! in_array($skip['reason'] ?? '', ['already_imported', 'duplicate_in_response'], true)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        return [
            'total_requested' => $this->requested,
            'total_generated' => $this->generated,
            'total_imported' => $this->importedCount(),
            'total_skipped' => $this->skippedCount(),
        ];
    }
}
