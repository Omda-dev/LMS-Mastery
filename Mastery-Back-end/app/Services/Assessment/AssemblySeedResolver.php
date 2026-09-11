<?php

namespace App\Services\Assessment;

use App\Models\Assessment;
use App\Models\AssessmentDeliveryScope;
use App\Models\AssessmentForm;

/**
 * Phase S-1: resolves the base seed integer DeterministicAssemblyService::
 * assemble() expects in $options['seed'] — WITHOUT changing that protected
 * service at all. It still receives a plain positive int exactly as before;
 * this class only decides *where that int comes from* before the call.
 *
 * - An explicit, already-validated seed (AssembleFormsRequest's `seed` rule
 *   is now nullable, not required) is always honoured — full backward
 *   compatibility for any caller that still sends one.
 * - Otherwise, reuse the base seed of the most recently assembled form for
 *   this exact (assessment, delivery scope). This is what actually lets a
 *   normal repeated "Assemble" action reach DeterministicAssemblyService's
 *   own existing cache short-circuit — assemble() looks up AssessmentForm
 *   rows whose `seed` falls in [baseSeed*1000, baseSeed*1000+formCount-1];
 *   producing a *different* base seed here would always miss that cache and
 *   force an unnecessary live rebuild.
 * - If no prior form exists yet for this (assessment, delivery scope),
 *   generate a fresh one. The generated range stays comfortably inside the
 *   `unsignedBigInteger` seed column after the service's own
 *   `baseSeed * 1000 + formIndex` derivation (formIndex never exceeds 9,
 *   since AssembleFormsRequest caps form_count at 10).
 */
class AssemblySeedResolver
{
    private const MAX_GENERATED_BASE_SEED = 2_000_000_000;

    public function resolve(Assessment $assessment, string $audienceKey, ?int $explicitSeed): int
    {
        if ($explicitSeed !== null) {
            return $explicitSeed;
        }

        $scope = AssessmentDeliveryScope::query()
            ->where('assessment_id', $assessment->id)
            ->where('audience_key', $audienceKey)
            ->first();

        if ($scope) {
            $latestSeed = AssessmentForm::query()
                ->where('assessment_id', $assessment->id)
                ->where('delivery_scope_id', $scope->id)
                ->whereNotNull('seed')
                ->latest('created_at')
                ->value('seed');

            if ($latestSeed !== null) {
                return intdiv((int) $latestSeed, 1000);
            }
        }

        return random_int(1, self::MAX_GENERATED_BASE_SEED);
    }
}
