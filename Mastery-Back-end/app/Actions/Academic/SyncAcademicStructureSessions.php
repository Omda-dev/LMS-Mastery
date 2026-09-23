<?php

namespace App\Actions\Academic;

use App\Models\AcademicNode;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Diploma;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyncAcademicStructureSessions
{
    /**
     * Synchronizes an academic diploma node and its child session nodes
     * to the operational Diploma, Course, and CourseSession models.
     */
    public function handle(AcademicNode $diplomaNode): Course
    {
        return DB::transaction(function () use ($diplomaNode) {
            $rootDiploma = $diplomaNode->level === 'diploma'
                ? $diplomaNode
                : $this->findRootDiploma($diplomaNode);

            if (! $rootDiploma) {
                $rootDiploma = $diplomaNode;
            }

            $title = $rootDiploma->title ?: 'Diploma';
            $slug = Str::slug($title, '_');
            if (empty($slug)) {
                $slug = 'node_'.substr(str_replace('-', '', (string) $rootDiploma->id), 0, 8);
            }

            // 1. Ensure operational Diploma exists
            $diploma = Diploma::query()
                ->where('crm_external_id', 'dip-'.$slug)
                ->first();

            if (! $diploma) {
                $diploma = Diploma::query()
                    ->where('name', $title)
                    ->first();
            }

            if (! $diploma) {
                $dipExtId = 'dip-'.$slug;
                if (Diploma::query()->where('crm_external_id', $dipExtId)->exists()) {
                    $dipExtId = 'dip-'.$slug.'-'.substr(str_replace('-', '', (string) $rootDiploma->id), 0, 8);
                }

                $diploma = Diploma::query()->create([
                    'crm_external_id' => $dipExtId,
                    'code' => $slug,
                    'name' => $title,
                    'is_active' => true,
                    'source_system' => 'academic_structure',
                ]);
            }

            // 2. Ensure operational Course exists and is linked
            $course = Course::query()
                ->where('academic_node_id', $rootDiploma->id)
                ->first();

            if (! $course) {
                $course = Course::query()
                    ->where('crm_external_id', 'course-'.$slug)
                    ->first();

                if ($course) {
                    $course->update([
                        'academic_node_id' => $rootDiploma->id,
                        'diploma_id' => $diploma->id,
                        'name' => $title,
                        'is_active' => true,
                    ]);
                } else {
                    $courseExtId = 'course-'.$slug;
                    if (Course::query()->where('crm_external_id', $courseExtId)->exists()) {
                        $courseExtId = 'course-'.$slug.'-'.substr(str_replace('-', '', (string) $rootDiploma->id), 0, 8);
                    }

                    $course = Course::query()->create([
                        'diploma_id' => $diploma->id,
                        'academic_node_id' => $rootDiploma->id,
                        'crm_external_id' => $courseExtId,
                        'name' => $title,
                        'is_active' => true,
                        'source_system' => 'academic_structure',
                    ]);
                }
            } else {
                $updates = [];
                if (! $course->diploma_id) {
                    $updates['diploma_id'] = $diploma->id;
                }
                if ($course->name !== $title) {
                    $updates['name'] = $title;
                }
                if (! $course->is_active) {
                    $updates['is_active'] = true;
                }
                if (! empty($updates)) {
                    $course->update($updates);
                }
            }

            // 3. Sync CourseSession records
            $sessionNodes = $this->extractSessionNodes($rootDiploma);

            if ($sessionNodes->isNotEmpty()) {
                $sequence = 1;
                $moduleCounters = [];

                foreach ($sessionNodes as $sessionNode) {
                    $existingSession = CourseSession::query()
                        ->where('course_id', $course->id)
                        ->where('sequence', $sequence)
                        ->first();

                    $sessionExtId = $existingSession?->crm_external_id ?: 'cs-'.$course->id.'-'.$sequence;

                    if (! $existingSession && CourseSession::query()->where('crm_external_id', $sessionExtId)->exists()) {
                        $sessionExtId = 'cs-'.$course->id.'-'.$sequence.'-'.Str::random(4);
                    }

                    $moduleId = 1;
                    $parentCourseId = $sessionNode->parent_id ?: $course->academic_node_id;
                    if ($parentCourseId) {
                        $parentCourse = AcademicNode::query()->find($parentCourseId);
                        if ($parentCourse && preg_match('/(?:Course|Module)\s*(\d+)/i', $parentCourse->title, $m)) {
                            $moduleId = (int) $m[1];
                        }
                    }

                    // Determine 1-based session index within this module (e.g. Session 1 -> 1, Session 2 -> 2)
                    if (preg_match('/Session\s*(\d+)/i', $sessionNode->title ?? '', $sm)) {
                        $sessionInModule = (int) $sm[1];
                    } else {
                        $moduleCounters[$moduleId] = ($moduleCounters[$moduleId] ?? 0) + 1;
                        $sessionInModule = $moduleCounters[$moduleId];
                    }

                    $chatbotSessionId = "{$moduleId}_{$sessionInModule}";

                    CourseSession::query()->updateOrCreate(
                        [
                            'course_id' => $course->id,
                            'sequence' => $sequence,
                        ],
                        [
                            // Keeping the node id is what lets a session find the
                            // materials filed against it. Matching on position
                            // alone would attach the wrong material the first
                            // time the academic structure is reordered.
                            'academic_node_id' => $sessionNode->id,
                            'crm_external_id' => $sessionExtId,
                            'chatbot_session_id' => $chatbotSessionId,
                            'is_active' => true,
                            'official_start_at' => now(),
                            'official_end_at' => now()->addHour(),
                        ]
                    );

                    $sequence++;
                }

                // Deactivate any extra sessions that exceed current academic structure session count
                CourseSession::query()
                    ->where('course_id', $course->id)
                    ->where('sequence', '>=', $sequence)
                    ->update(['is_active' => false]);
            }

            return $course->fresh('sessions');
        });
    }

    /**
     * Extracts all session nodes under the diploma in consistent hierarchical order:
     * 1. Direct children of level 'session'
     * 2. Grandchildren of level 'session' belonging to children of level 'course'
     */
    public function extractSessionNodes(AcademicNode $diplomaNode): Collection
    {
        $directSessions = $diplomaNode->children()
            ->where('level', 'session')
            ->where('status', 'active')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $courseIds = $diplomaNode->children()
            ->where('level', 'course')
            ->where('status', 'active')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id');

        $courseSessions = collect();
        if ($courseIds->isNotEmpty()) {
            $courseSessions = AcademicNode::query()
                ->whereIn('parent_id', $courseIds)
                ->where('level', 'session')
                ->where('status', 'active')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
        }

        return $directSessions->concat($courseSessions)->values();
    }

    private function findRootDiploma(AcademicNode $node): ?AcademicNode
    {
        $current = $node;
        while ($current && $current->level !== 'diploma') {
            $current = $current->parent;
        }

        return $current;
    }
}
