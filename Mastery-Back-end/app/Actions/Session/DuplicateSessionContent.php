<?php

namespace App\Actions\Session;

use App\Models\CourseSession;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DuplicateSessionContent
{
    public function handle(
        CourseSession $source,
        CourseSession $target,
    ): CourseSession {
        return DB::transaction(function () use (
            $source,
            $target
        ) {
            if ($source->id === $target->id) {
                throw new RuntimeException(
                    'Source and target sessions must be different.'
                );
            }

            $source->load([
                'topics',
            ]);

            $target->topics()->sync(
                $source->topics
                    ->mapWithKeys(fn ($topic) => [
                        $topic->id => [
                            'weight' => $topic->pivot->weight,
                        ],
                    ])
                    ->all()
            );

            // Copy only Mastery-owned content.
            // Do not copy submissions, attempts, grades,
            // or CRM-owned session fields.

            $target->update([
                'content_status' => 'draft',
                'published_at' => null,
            ]);

            return $target->refresh();
        });
    }
}