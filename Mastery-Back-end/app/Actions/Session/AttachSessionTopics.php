<?php

namespace App\Actions\Session;

use App\Models\CourseSession;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AttachSessionTopics
{
    public function handle(
        CourseSession $session,
        array $topics,
    ): CourseSession {
        if (empty($topics)) {
            throw new RuntimeException(
                'A session must contain at least one topic.'
            );
        }

        return DB::transaction(function () use (
            $session,
            $topics
        ) {
            $syncData = [];

            foreach ($topics as $topic) {
                $syncData[$topic['topic_id']] = [
                    'weight' => $topic['weight'] ?? 1,
                ];
            }

            $session->topics()->sync($syncData);

            return $session->refresh();
        });
    }
}