<?php

namespace App\Services\Assessment;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Models\AssessmentFormQuestion;
use App\Models\Question;
use Illuminate\Support\Collection;

/**
 * Single source of truth for Assessment Blueprint coverage against the approved
 * Question Bank.
 *
 * Fully assessment-aware, group-aware (enforces group-scoped question reuse
 * exclusion), and joint-constraint-aware (evaluates Topic × Difficulty × Type
 * simultaneous feasibility via bipartite flow matching).
 */
class AssessmentCoverageService
{
    private const DIFFICULTY_KEYS = [
        'easy' => 'easy_count',
        'medium' => 'medium_count',
        'hard' => 'hard_count',
    ];

    /**
     * Compute coverage analysis for the assessment's saved blueprint.
     *
     * @return array{
     *     is_covered: bool,
     *     total_requested: int,
     *     total_eligible: int,
     *     group_filter_applied: bool,
     *     excluded_due_to_group_reuse_count: int,
     *     gaps: list<array{
     *         topic_id: string,
     *         topic_name: string,
     *         difficulty: string,
     *         question_type: string,
     *         requested: int,
     *         available: int,
     *         missing: int,
     *         reason?: string
     *     }>,
     *     conflicts: list<array{
     *         reason: string,
     *         question_type: string,
     *         requested: int,
     *         available: int,
     *         missing: int,
     *         affected_topics?: list<string>,
     *         affected_slots?: list<array{topic_id: string, topic_name: string, difficulty: string, missing: int}>,
     *         message: string
     *     }>,
     *     blueprint_breakdown: array{
     *         topic_difficulty: list<array{
     *             topic_id: string,
     *             topic_name: string,
     *             difficulty: string,
     *             requested: int,
     *             available: int,
     *             allocated: int,
     *             missing: int
     *         }>,
     *         question_types: list<array{
     *             question_type: string,
     *             requested: int,
     *             available: int,
     *             allocated: int,
     *             missing: int
     *         }>,
     *         matrix: list<array{
     *             topic_id: string,
     *             topic_name: string,
     *             difficulty: string,
     *             question_type: string,
     *             requested: int,
     *             available: int,
     *             allocated: int,
     *             missing: int
     *         }>
     *     },
     *     summary: array{
     *         total_missing: int,
     *         definitive_missing: int,
     *         combinatorial_missing: int,
     *         has_conflicts: bool,
     *         has_group_exclusions: bool,
     *         assigned_groups_count: int,
     *         form_count: int
     *     }
     * }
     */
    public function compute(Assessment $assessment): array
    {
        $assessment->loadMissing(['blueprint.rows.topic', 'blueprint.typeCounts', 'groups']);
        $blueprint = $assessment->blueprint;

        $assignedGroupIds = $assessment->groups->pluck('id');
        $groupFilterApplied = $assignedGroupIds->isNotEmpty();
        $assignedGroupCount = $assignedGroupIds->count();
        $formCount = max(1, (int) ($assessment->form_count ?? 1));

        if (! $blueprint || $blueprint->rows->isEmpty()) {
            return [
                'is_covered' => false,
                'total_requested' => 0,
                'total_eligible' => 0,
                'group_filter_applied' => $groupFilterApplied,
                'excluded_due_to_group_reuse_count' => 0,
                'gaps' => [],
                'conflicts' => [],
                'blueprint_breakdown' => [
                    'topic_difficulty' => [],
                    'question_types' => [],
                    'matrix' => [],
                ],
                'summary' => [
                    'total_missing' => 0,
                    'definitive_missing' => 0,
                    'combinatorial_missing' => 0,
                    'has_conflicts' => false,
                    'has_group_exclusions' => false,
                    'assigned_groups_count' => $assignedGroupCount,
                    'form_count' => $formCount,
                ],
            ];
        }

        $topicIds = $blueprint->rows->pluck('topic_id')->unique()->values()->all();

        // 1. Group-scoped question reuse exclusion:
        // When an assessment is assigned to one or more groups, exclude any
        // question that has already been used in ANY previous assessment belonging
        // to the same group(s). Current assessment's own forms are ignored.
        $usedQuestionIds = collect();

        if ($groupFilterApplied) {
            $usedQuestionIds = AssessmentFormQuestion::query()
                ->whereHas('form', function ($formQuery) use ($assessment, $assignedGroupIds) {
                    $formQuery->where('assessment_id', '!=', $assessment->id)
                        ->whereHas('assessment.groups', function ($groupQuery) use ($assignedGroupIds) {
                            $groupQuery->whereIn('groups.id', $assignedGroupIds);
                        });
                })
                ->distinct()
                ->pluck('question_id');
        }

        // 2. Build blueprint slot groups (topic x difficulty) and type quotas scaled by form_count
        $slotGroups = [];
        $totalRequested = 0;
        foreach ($blueprint->rows as $row) {
            foreach (self::DIFFICULTY_KEYS as $difficulty => $countKey) {
                $requestedPerForm = (int) $row->{$countKey};
                $requested = $requestedPerForm * $formCount;
                if ($requested > 0) {
                    $slotGroups[] = [
                        'topic_id' => (string) $row->topic_id,
                        'topic_name' => $row->topic?->name ?? 'Unknown Topic',
                        'difficulty' => $difficulty,
                        'requested_per_form' => $requestedPerForm,
                        'requested' => $requested,
                    ];
                    $totalRequested += $requested;
                }
            }
        }

        $typeQuotas = [];
        foreach ($blueprint->typeCounts as $tc) {
            $typeKey = $tc->question_type instanceof \BackedEnum ? $tc->question_type->value : (string) $tc->question_type;
            $count = (int) $tc->item_count * $formCount;
            if ($count > 0) {
                $typeQuotas[$typeKey] = $count;
            }
        }

        $allowedTypes = array_keys($typeQuotas);

        $excludedCount = 0;
        if ($groupFilterApplied && $usedQuestionIds->isNotEmpty()) {
            $excludedQuery = Question::query()
                ->whereIn('id', $usedQuestionIds)
                ->where('status', QuestionStatus::APPROVED->value)
                ->whereNotNull('type')
                ->whereNotNull('difficulty')
                ->whereNotNull('topic_id')
                ->whereIn('topic_id', $topicIds);

            if (! empty($allowedTypes)) {
                $excludedQuery->whereIn('type', $allowedTypes);
            }

            $excludedCount = $excludedQuery->count();
        }

        // 3. Query eligible approved questions (scoped by topics and requested question types)
        $eligibleQuery = Question::query()
            ->where('status', QuestionStatus::APPROVED->value)
            ->whereNotNull('type')
            ->whereNotNull('difficulty')
            ->whereNotNull('topic_id')
            ->whereIn('topic_id', $topicIds);

        if (! empty($allowedTypes)) {
            $eligibleQuery->whereIn('type', $allowedTypes);
        } else {
            $eligibleQuery->whereRaw('1 = 0');
        }

        if ($groupFilterApplied && $usedQuestionIds->isNotEmpty()) {
            $eligibleQuery->whereNotIn('id', $usedQuestionIds);
        }

        $eligibleQuestions = $eligibleQuery->get(['id', 'topic_id', 'difficulty', 'type']);
        $totalEligible = $eligibleQuestions->count();

        // Aggregate eligible questions into (topic_id, difficulty, type) buckets
        $cellAvailability = [];
        foreach ($eligibleQuestions as $q) {
            $qType = $q->type instanceof \BackedEnum ? $q->type->value : (string) $q->type;
            $qDiff = $q->difficulty instanceof \BackedEnum ? $q->difficulty->value : (string) $q->difficulty;
            $cellKey = "{$q->topic_id}|{$qDiff}|{$qType}";
            $cellAvailability[$cellKey] = ($cellAvailability[$cellKey] ?? 0) + 1;
        }

        // 4. Solve joint assignment using Bipartite Max-Flow (Edmonds-Karp)
        $flowResult = $this->solveMaxFlow($slotGroups, $typeQuotas, $cellAvailability);
        $maxFlow = $flowResult['flow'];
        $routed = $flowResult['routed'];

        // 5. Compute deficits and distinguish definitive joint cell shortages vs global conflicts
        $slotDeficits = [];
        foreach ($slotGroups as $idx => $slot) {
            $sumRouted = array_sum($routed[$idx] ?? []);
            $slotDeficits[$idx] = max(0, $slot['requested'] - $sumRouted);
        }

        $typeDeficits = [];
        foreach ($typeQuotas as $type => $quota) {
            $sumRouted = 0;
            foreach ($slotGroups as $idx => $slot) {
                $sumRouted += ($routed[$idx][$type] ?? 0);
            }
            $typeDeficits[$type] = max(0, $quota - $sumRouted);
        }

        $gaps = [];
        $conflicts = [];

        $activeSlotIndices = array_keys(array_filter($slotDeficits, fn ($d) => $d > 0));
        $activeTypes = array_keys(array_filter($typeDeficits, fn ($d) => $d > 0));

        // Detect arbitrary pairings:
        // A pairing (idx, type) is arbitrary/non-definitive if there is another slot `other` that was allocated
        // another type `otherType`, and slot `idx` ALSO had questions of `otherType` available in the Question Bank.
        // In that case, `otherType` could have been routed to `idx` instead, so `idx` was only left empty
        // because of the solver's arbitrary path-traversal choice.
        $isArbitraryPairing = false;
        if (count($slotGroups) > 1 && count($activeTypes) > 0) {
            foreach ($activeSlotIndices as $idx) {
                foreach ($slotGroups as $otherIdx => $otherSlot) {
                    if ($otherIdx === $idx) {
                        continue;
                    }
                    foreach ($typeQuotas as $otherType => $otherQuota) {
                        $allocatedToOther = $routed[$otherIdx][$otherType] ?? 0;
                        if ($allocatedToOther > 0) {
                            $keyForThis = "{$slotGroups[$idx]['topic_id']}|{$slotGroups[$idx]['difficulty']}|{$otherType}";
                            if (($cellAvailability[$keyForThis] ?? 0) > 0) {
                                $isArbitraryPairing = true;
                                break 3;
                            }
                        }
                    }
                }
            }
        }

        if (count($activeSlotIndices) > 1 && count($activeTypes) > 1) {
            $isArbitraryPairing = true;
        }

        if ($isArbitraryPairing) {
            foreach ($activeTypes as $type) {
                $missing = $typeDeficits[$type];
                if ($missing > 0) {
                    $candidateTopicNames = [];
                    foreach ($slotGroups as $slot) {
                        $candidateTopicNames[] = $slot['topic_name'];
                    }
                    $candidateTopicNames = array_values(array_unique($candidateTopicNames));

                    // Additive only (affected_topics above is untouched, byte
                    // for byte, for backward compatibility): the exact
                    // (topic_id, difficulty) candidate slots that are
                    // actually short, so a downstream generation planner can
                    // still build a well-formed AI request out of an
                    // "ambiguous attribution" conflict instead of only being
                    // able to act on a crisp per-cell gap — see
                    // AssessmentGenerationBatchPlanner::planFromConflicts().
                    $affectedSlots = [];
                    foreach ($activeSlotIndices as $slotIdx) {
                        $slot = $slotGroups[$slotIdx];
                        $affectedSlots[] = [
                            'topic_id' => $slot['topic_id'],
                            'topic_name' => $slot['topic_name'],
                            'difficulty' => $slot['difficulty'],
                            'missing' => $slotDeficits[$slotIdx],
                        ];
                    }

                    $conflicts[] = [
                        'reason' => 'global_type_distribution',
                        'question_type' => $type,
                        'requested' => $typeQuotas[$type],
                        'available' => 0,
                        'missing' => $missing,
                        'affected_topics' => $candidateTopicNames,
                        'affected_slots' => $affectedSlots,
                        'message' => "Question type '{$type}' has an unmet quota of {$missing} item(s) across candidate topics.",
                    ];
                }
            }
        } else {
            foreach ($slotGroups as $idx => $slot) {
                if ($slotDeficits[$idx] <= 0) {
                    continue;
                }
                foreach ($typeQuotas as $type => $quota) {
                    if ($typeDeficits[$type] <= 0) {
                        continue;
                    }
                    $shortage = min($slotDeficits[$idx], $typeDeficits[$type]);
                    if ($shortage > 0) {
                        $cellKey = "{$slot['topic_id']}|{$slot['difficulty']}|{$type}";
                        $allocated = $routed[$idx][$type] ?? 0;
                        $avail = $cellAvailability[$cellKey] ?? 0;

                        $gaps[] = [
                            'topic_id' => $slot['topic_id'],
                            'topic_name' => $slot['topic_name'],
                            'difficulty' => $slot['difficulty'],
                            'question_type' => $type,
                            'requested' => $allocated + $shortage,
                            'available' => $avail,
                            'missing' => $shortage,
                            'reason' => $avail === 0 ? 'zero_availability' : 'missing_combination',
                        ];
                        $slotDeficits[$idx] -= $shortage;
                        $typeDeficits[$type] -= $shortage;
                    }
                }
            }
        }

        // 6. Build structured blueprint breakdown
        $topicDifficultyBreakdown = [];
        foreach ($slotGroups as $idx => $slot) {
            $allocated = array_sum($routed[$idx] ?? []);
            // Available across all types for this topic and difficulty
            $availSum = 0;
            foreach ($allowedTypes as $type) {
                $availSum += ($cellAvailability["{$slot['topic_id']}|{$slot['difficulty']}|{$type}"] ?? 0);
            }
            $topicDifficultyBreakdown[] = [
                'topic_id' => $slot['topic_id'],
                'topic_name' => $slot['topic_name'],
                'difficulty' => $slot['difficulty'],
                'requested' => $slot['requested'],
                'available' => $availSum,
                'allocated' => $allocated,
                'missing' => max(0, $slot['requested'] - $allocated),
            ];
        }

        $typeBreakdown = [];
        foreach ($typeQuotas as $type => $quota) {
            $allocated = 0;
            $availSum = 0;
            foreach ($slotGroups as $idx => $slot) {
                $allocated += ($routed[$idx][$type] ?? 0);
                $availSum += ($cellAvailability["{$slot['topic_id']}|{$slot['difficulty']}|{$type}"] ?? 0);
            }
            $typeBreakdown[] = [
                'question_type' => $type,
                'requested' => $quota,
                'available' => $availSum,
                'allocated' => $allocated,
                'missing' => max(0, $quota - $allocated),
            ];
        }

        $matrixBreakdown = [];
        foreach ($slotGroups as $idx => $slot) {
            foreach ($allowedTypes as $type) {
                $cellKey = "{$slot['topic_id']}|{$slot['difficulty']}|{$type}";
                $allocated = $routed[$idx][$type] ?? 0;
                $avail = $cellAvailability[$cellKey] ?? 0;
                // Check if this cell is part of gaps
                $missing = 0;
                foreach ($gaps as $g) {
                    if ($g['topic_id'] === $slot['topic_id'] && $g['difficulty'] === $slot['difficulty'] && $g['question_type'] === $type) {
                        $missing = $g['missing'];
                        break;
                    }
                }
                $matrixBreakdown[] = [
                    'topic_id' => $slot['topic_id'],
                    'topic_name' => $slot['topic_name'],
                    'difficulty' => $slot['difficulty'],
                    'question_type' => $type,
                    'requested' => $allocated + $missing,
                    'available' => $avail,
                    'allocated' => $allocated,
                    'missing' => $missing,
                ];
            }
        }

        $isCovered = ($totalRequested > 0 && $maxFlow === $totalRequested);
        $totalMissing = max(0, $totalRequested - $maxFlow);
        $definitiveMissing = array_sum(array_column($gaps, 'missing'));
        $combinatorialMissing = array_sum(array_column($conflicts, 'missing'));

        return [
            'is_covered' => $isCovered,
            'total_requested' => $totalRequested,
            'total_eligible' => $totalEligible,
            'group_filter_applied' => $groupFilterApplied,
            'excluded_due_to_group_reuse_count' => $excludedCount,
            'gaps' => $gaps,
            'conflicts' => $conflicts,
            'blueprint_breakdown' => [
                'topic_difficulty' => $topicDifficultyBreakdown,
                'question_types' => $typeBreakdown,
                'matrix' => $matrixBreakdown,
            ],
            'summary' => [
                'total_missing' => $totalMissing,
                'definitive_missing' => $definitiveMissing,
                'combinatorial_missing' => $combinatorialMissing,
                'has_conflicts' => ! empty($conflicts),
                'has_group_exclusions' => $excludedCount > 0,
                'assigned_groups_count' => $assignedGroupCount,
                'form_count' => $formCount,
            ],
        ];
    }

    /**
     * Solves bipartite matching from question types to slot groups via Edmonds-Karp.
     *
     * @param  list<array{topic_id: string, topic_name: string, difficulty: string, requested: int}>  $slotGroups
     * @param  array<string, int>  $typeQuotas
     * @param  array<string, int>  $cellAvailability  keyed by "topic_id|difficulty|type"
     * @return array{flow: int, routed: array<int, array<string, int>>}
     */
    private function solveMaxFlow(array $slotGroups, array $typeQuotas, array $cellAvailability): array
    {
        $src = 'src';
        $snk = 'snk';

        $capacity = [];
        $adj = [];

        $addEdge = function ($u, $v, $cap) use (&$capacity, &$adj) {
            $capacity[$u][$v] = ($capacity[$u][$v] ?? 0) + $cap;
            $capacity[$v][$u] = $capacity[$v][$u] ?? 0;
            $adj[$u][] = $v;
            $adj[$v][] = $u;
        };

        // Source to Type nodes
        foreach ($typeQuotas as $type => $quota) {
            if ($quota > 0) {
                $addEdge($src, "type:{$type}", $quota);
            }
        }

        // Slot group nodes to Sink
        foreach ($slotGroups as $idx => $slot) {
            $req = (int) $slot['requested'];
            if ($req > 0) {
                $addEdge("slot:{$idx}", $snk, $req);
            }
        }

        // Type nodes to Slot group nodes (capacity = available eligible questions)
        foreach ($typeQuotas as $type => $quota) {
            if ($quota <= 0) {
                continue;
            }
            foreach ($slotGroups as $idx => $slot) {
                if ($slot['requested'] <= 0) {
                    continue;
                }
                $key = "{$slot['topic_id']}|{$slot['difficulty']}|{$type}";
                $avail = $cellAvailability[$key] ?? 0;
                if ($avail > 0) {
                    $addEdge("type:{$type}", "slot:{$idx}", $avail);
                }
            }
        }

        // Edmonds-Karp BFS loop
        $flow = 0;
        while (true) {
            $parent = [];
            $queue = [$src];
            $parent[$src] = $src;

            while (! empty($queue)) {
                $curr = array_shift($queue);
                if ($curr === $snk) {
                    break;
                }

                foreach ($adj[$curr] ?? [] as $next) {
                    if (! isset($parent[$next]) && (($capacity[$curr][$next] ?? 0) > 0)) {
                        $parent[$next] = $curr;
                        $queue[] = $next;
                    }
                }
            }

            if (! isset($parent[$snk])) {
                break;
            }

            // Find bottleneck capacity along augmenting path
            $pathFlow = PHP_INT_MAX;
            for ($v = $snk; $v !== $src; $v = $parent[$v]) {
                $u = $parent[$v];
                $pathFlow = min($pathFlow, $capacity[$u][$v]);
            }

            // Update residual network
            for ($v = $snk; $v !== $src; $v = $parent[$v]) {
                $u = $parent[$v];
                $capacity[$u][$v] -= $pathFlow;
                $capacity[$v][$u] += $pathFlow;
            }

            $flow += $pathFlow;
        }

        // Extract routed flow along Type -> Slot edges
        $routed = [];
        foreach ($typeQuotas as $type => $quota) {
            foreach ($slotGroups as $idx => $slot) {
                $used = $capacity["slot:{$idx}"]["type:{$type}"] ?? 0;
                $routed[$idx][$type] = $used;
            }
        }

        return [
            'flow' => $flow,
            'routed' => $routed,
        ];
    }
}
