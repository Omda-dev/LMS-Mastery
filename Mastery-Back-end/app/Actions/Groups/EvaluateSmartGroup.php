<?php

namespace App\Actions\Groups;

use App\Enums\RoleEnum;
use App\Models\MasteryGroup;
use App\Services\SmartGroupRuleEvaluator;
use App\Support\InstructorScopeGuard;
use Illuminate\Support\Facades\DB;

class EvaluateSmartGroup
{
    public function __construct(
        private readonly SmartGroupRuleEvaluator $evaluator,
        private readonly InstructorScopeGuard $scopeGuard,
    ) {
    }

    public function handle(
        MasteryGroup $group,
        string $trigger = 'manual',
    ): void {
        $rule = $group->smartGroupRules()
            ->where('is_active', true)
            ->latest('version')
            ->first();

        // A manually-curated group has no automatic rule; nothing to evaluate.
        if (! $rule) {
            return;
        }

        $evaluation = $group->smartGroupEvaluations()->create([
            'rule_version' => $rule->version,
            'trigger' => $trigger,
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            // Resolve matches outside the transaction so a query failure does not
            // poison the connection before we can record the failed status.
            //
            // Scoped the same way preview and creation are. Without this the two
            // disagreed: the instructor previewed the students they teach, then
            // re-evaluating the approved group matched every student in the
            // database and filled the roster with people outside their scope.
            $studentIds = $this->evaluator->evaluate(
                $group,
                $this->scopeStudentIdsFor($group),
            );

            DB::transaction(function () use ($group, $evaluation, $studentIds) {
                // Only rule-driven members are recomputed; manually-added
                // members (source=manual) are left untouched.
                $group->smartGroupMemberships()->where('source', 'ai')->delete();

                $manualStudentIds = $group->smartGroupMemberships()
                    ->where('source', 'manual')
                    ->pluck('student_id');

                foreach ($studentIds as $studentId) {
                    if ($manualStudentIds->contains($studentId)) {
                        continue;
                    }

                    $group->smartGroupMemberships()->create([
                        'student_id' => $studentId,
                        'source' => 'ai',
                        'evaluation_id' => $evaluation->id,
                        'matched_at' => now(),
                    ]);
                }
            });

            $evaluation->update([
                'status' => 'completed',
                'completed_at' => now(),
                'matched_count' => $studentIds->count(),
            ]);
        } catch (\Throwable $exception) {
            $evaluation->update([
                'status' => 'failed',
                'completed_at' => now(),
            ]);

            throw $exception;
        }
    }

    /**
     * The students this group is allowed to draw from, or null for no limit.
     *
     * Read off the group's creator rather than the current user: the daily job
     * and the mastery-changed listener run with nobody authenticated, and a
     * group must select the same students however the run was triggered.
     *
     * Only an instructor's group is narrowed. A group proposed by the AI service
     * or created by an academic administrator is deliberately system-wide — the
     * proposal is reviewed by an academic administrator, who sees every student
     * anyway — so limiting those to the creator's teaching scope would match
     * nobody and empty the roster.
     *
     * @return array<int, string>|null
     */
    private function scopeStudentIdsFor(MasteryGroup $group): ?array
    {
        $creator = $group->creator()->first();

        if (! $creator || $this->scopeGuard->isPrivilegedAdmin($creator)) {
            return null;
        }

        if (! $creator->hasRole(RoleEnum::INSTRUCTOR->value)) {
            return null;
        }

        return $this->scopeGuard->studentIdsInScope($creator);
    }
}