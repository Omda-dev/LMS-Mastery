<?php

namespace Database\Seeders;

use App\Models\AcademicNode;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Diploma;
use App\Models\Playlist;
use App\Models\PlaylistItem;
use App\Models\SessionTopic;
use App\Models\Topic;
use Illuminate\Database\Seeder;

/**
 * Gives each diploma its own course, sessions and videos.
 *
 * The learning path resolves a group's sessions through its academic node ->
 * course -> course_sessions. A diploma with no course of its own therefore has
 * no sessions, and before this existed the service papered over that by handing
 * such a group every session in the system — so an AI group and a Full Stack
 * group saw each other's lectures.
 *
 * This seeder makes the link real instead: every diploma below gets its own
 * course, its own sessions, and a different video per session. It is safe to
 * re-run — nothing is duplicated, and existing rows are pointed at the right
 * parents rather than left as they were.
 */
class DiplomaSessionContentSeeder extends Seeder
{
    /**
     * Diploma title => slug + the video for each session, in order.
     *
     * The slug matters beyond being an id: material is ingested for the AI
     * assistant under the slugged diploma title, so these must match what the
     * documents were ingested as.
     */
    private const CONTENT = [
        'Full Stack' => [
            'slug' => 'full_stack',
            'playlist' => 'PL3dHSRMP0Vr4_zrSJ9q7vI24ZBvGKstKE',
            'sessions' => [
                ['video_id' => 'dVgTBEYCseU', 'title' => '#04 - Head And Nested Elements', 'topic' => 'Variables & Data Types'],
                ['video_id' => '3lXuWHtm7PM', 'title' => '#05 - Comments And Use Cases', 'topic' => 'Control Flow'],
                ['video_id' => 'sBFemL2Mfj4', 'title' => '#06 - Doctype And Standard And Quirks Mode', 'topic' => 'Functions & Scope'],
            ],
        ],
        'AI' => [
            'slug' => 'ai',
            'playlist' => 'PL3dHSRMP0Vr4_zrSJ9q7vI24ZBvGKstKE',
            'sessions' => [
                ['video_id' => 'XxkX8wnRq3s', 'title' => '#07 - Headings And Use Cases', 'topic' => 'Arrays & Objects'],
                ['video_id' => 'S58smWj5Yn0', 'title' => '#08 - Syntax And Tests', 'topic' => 'Recursion'],
                ['video_id' => 'Fpibp-291xQ', 'title' => '#09 - Paragraph Element', 'topic' => 'Time Complexity'],
            ],
        ],
    ];

    public function run(): void
    {
        foreach (self::CONTENT as $title => $spec) {
            $this->buildDiploma($title, $spec);
        }
    }

    private function buildDiploma(string $title, array $spec): void
    {
        $slug = $spec['slug'];

        // Created rather than required: a fresh environment has no diplomas yet,
        // and one built through the UI is matched by title so it is reused.
        $node = AcademicNode::query()->firstOrCreate(
            ['title' => $title, 'level' => 'diploma'],
            ['status' => 'active'],
        );

        $diploma = Diploma::query()->updateOrCreate(
            ['crm_external_id' => 'dip-'.$slug],
            ['code' => $slug, 'name' => $title],
        );

        // updateOrCreate throughout: an existing course that was never pointed
        // at its academic node is the exact condition that breaks session
        // resolution, so re-running must repair it rather than skip it.
        $course = Course::query()->updateOrCreate(
            ['crm_external_id' => 'course-'.$slug],
            [
                'diploma_id' => $diploma->id,
                'academic_node_id' => $node->id,
                'name' => $title,
                'is_active' => true,
            ],
        );

        $playlist = Playlist::query()->updateOrCreate(
            ['external_id' => $spec['playlist'].'-'.$slug],
            [
                'title' => $title.' Playlist',
                'provider' => 'youtube',
                'url' => 'https://www.youtube.com/playlist?list='.$spec['playlist'],
                'is_active' => true,
            ],
        );

        foreach ($spec['sessions'] as $index => $video) {
            $sequence = $index + 1;

            $session = CourseSession::query()->updateOrCreate(
                ['crm_external_id' => 'cs-'.$slug.'-'.$sequence],
                [
                    'course_id' => $course->id,
                    'sequence' => $sequence,
                    'is_active' => true,
                    'official_start_at' => now(),
                    'official_end_at' => now()->addHour(),
                ],
            );

            // Keyed on the session, not the playlist: the learning path reads
            // one video per session, so a session must never end up with two.
            PlaylistItem::query()->updateOrCreate(
                ['course_session_id' => $session->id],
                [
                    'playlist_id' => $playlist->id,
                    'title' => $video['title'],
                    'video_id' => $video['video_id'],
                    'provider' => 'youtube',
                    'url' => 'https://www.youtube.com/watch?v='.$video['video_id']
                             .'&list='.$spec['playlist'],
                    'duration_seconds' => $video['duration_seconds'] ?? 0,
                    'sequence' => $sequence,
                ],
            );

            // Attach a topic to the session so daily planning and practice resolution find it
            if (! empty($video['topic'])) {
                $topic = Topic::query()->firstOrCreate(
                    ['name' => $video['topic']],
                    [
                        'kind' => Topic::KIND_TOPIC,
                        'status' => Topic::STATUS_ACTIVE,
                        'display_order' => $sequence,
                    ]
                );

                SessionTopic::query()->updateOrCreate(
                    [
                        'course_session_id' => $session->id,
                        'topic_id' => $topic->id,
                    ],
                    [
                        'weight' => 1.0,
                    ]
                );
            }
        }

        $this->command?->info(sprintf(
            '%s: course + %d sessions, one video each.',
            $title,
            count($spec['sessions']),
        ));
    }
}
