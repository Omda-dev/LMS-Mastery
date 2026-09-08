<?php

namespace App\Actions\Groups;

use App\Models\MasteryGroup;
use App\Services\SmartGroupRuleEvaluator;
use Illuminate\Support\Facades\DB;

class EvaluateSmartGroup
{
    public function __construct(
        private readonly SmartGroupRuleEvaluator $evaluator,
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
            $studentIds = $this->evaluator->evaluate($group);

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
}