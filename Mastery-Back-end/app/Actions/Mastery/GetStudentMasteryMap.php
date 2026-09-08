<?php

namespace App\Actions\Mastery;

use App\Models\MasteryScore;
use Illuminate\Support\Collection;

class GetStudentMasteryMap
{
    public function handle(
        string $studentId
    ): Collection {
        return MasteryScore::query()
            ->with([
                'topic',
                'snapshots' => fn ($query) => $query
                    ->where('captured_at', '>=', now()->subDays(60)->toDateString())
                    ->orderBy('captured_at'),
            ])
            ->where('student_id', $studentId)
            ->orderBy('topic_id')
            ->get();
    }
}