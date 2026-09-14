<?php

namespace App\Console\Commands;

use App\Models\AcademicNode;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\PlaylistItem;
use App\Models\User;
use App\Services\LearningPathService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Explains why Session release shows nothing on a given machine.
 *
 * The screen depends on a chain — instructor -> group -> academic node ->
 * course -> course sessions — and a break anywhere in it produces the same
 * empty screen. Rather than guessing which link is missing, this walks the
 * chain and names the first one that is broken.
 */
class DiagnoseLearningPath extends Command
{
    protected $signature = 'learning-path:doctor {--email= : Check one staff account instead of all}';

    protected $description = 'Report why Session release or My Learning Path has nothing to show';

    public function handle(LearningPathService $service): int
    {
        $this->line('');
        $this->components->info('Learning path check');

        $problems = 0;

        // Step 1 — is there anything to release at all?
        $sessionCount = CourseSession::query()->count();
        $this->line(sprintf('  course sessions in this database : %d', $sessionCount));
        if ($sessionCount === 0) {
            $this->components->error('No course sessions exist. Run: php artisan db:seed --class=DiplomaSessionContentSeeder');

            return self::FAILURE;
        }

        // Step 2 — courses must point at an academic node, or no group can reach them.
        $orphanCourses = Course::query()->whereNull('academic_node_id')->count();
        if ($orphanCourses > 0) {
            $this->components->warn(sprintf(
                '%d course(s) have no academic_node_id. No group can resolve to them.',
                $orphanCourses,
            ));
            $problems++;
        }

        // Step 3 — walk each staff account the way the screen does.
        $staff = User::query()
            ->when($this->option('email'), fn ($q) => $q->where('email', $this->option('email')))
            ->whereHas('roles', fn ($q) => $q->whereIn('name', [
                'instructor', 'academic_administrator', 'system_administrator',
            ]))
            ->get();

        if ($staff->isEmpty()) {
            $this->components->error('No instructor or academic account found to check.');

            return self::FAILURE;
        }

        foreach ($staff as $user) {
            $this->line('');
            $this->line(sprintf('  <options=bold>%s</> (%s)', $user->email, $user->getRoleNames()->implode(', ')));

            $groupIds = DB::table('academic_scope_assignments')
                ->where('user_id', $user->id)
                ->whereNotNull('group_id')
                ->pluck('group_id');

            if ($groupIds->isEmpty()) {
                $this->line('     <fg=yellow>no group assigned</> — the group list is empty for this account');
                $problems++;

                continue;
            }

            foreach (Group::query()->whereIn('id', $groupIds)->get() as $group) {
                $node = $group->academic_node_id ? AcademicNode::find($group->academic_node_id) : null;
                $course = $service->getGroupCourse($group);
                $sessions = $service->getCourseSessions($group);
                $withVideo = $sessions->filter(
                    fn (CourseSession $s) => PlaylistItem::where('course_session_id', $s->id)->exists()
                )->count();

                if ($sessions->isEmpty()) {
                    $reason = ! $node
                        ? 'group has no academic node'
                        : (! $course ? sprintf('no course points at the "%s" node', $node->title) : 'course has no sessions');
                    $this->line(sprintf('     <fg=yellow>%-16s</> nothing to release — %s', $group->name, $reason));
                    $problems++;

                    continue;
                }

                $this->line(sprintf(
                    '     <fg=green>%-16s</> %d session(s), %d with a video',
                    $group->name,
                    $sessions->count(),
                    $withVideo,
                ));
            }
        }

        $this->line('');

        if ($problems === 0) {
            $this->components->info('Every account has groups with sessions to release.');

            return self::SUCCESS;
        }

        $this->components->warn($problems.' problem(s) above.');
        $this->line('  A group with no sessions is usually one of:');
        $this->line('    - the seeders were never run  -> php artisan db:seed');
        $this->line('    - the group was created without a diploma');
        $this->line('    - the diploma has no course, so it has no sessions of its own');
        $this->line('');

        return self::SUCCESS;
    }
}
