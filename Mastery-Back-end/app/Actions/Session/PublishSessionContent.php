<?php

namespace App\Actions\Session;

use App\Models\CourseSession;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PublishSessionContent
{
    public function handle(
        CourseSession $session
    ): CourseSession {
        return DB::transaction(function () use ($session) {
            $session->loadMissing('topics');

            if ($session->topics->isEmpty()) {
                throw new RuntimeException(
                    'Session content cannot be published without topics.'
                );
            }

            $session->update([
                'content_status' => 'published',
                'published_at' => now(),
                'published_by' => auth()->id(),
            ]);

            return $session->refresh();
        });
    }
}
