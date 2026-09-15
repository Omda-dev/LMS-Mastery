<?php

namespace App\Services\Mastery;

use App\Enums\Enums\MasteryBandEnum;
use Illuminate\Support\Collection;

class MasteryCalculationService
{
    public function calculate(Collection $evidence): array
    {
        $observationCount = $evidence->count();

        if ($observationCount === 0) {
            return [
                'score' => 0.0,
                'confidence' => 0.0,
                'evidence_count' => 0,
                'band' => MasteryBandEnum::INSUFFICIENT_DATA,
            ];
        }

        $weightedTotal = 0.0;
        $weightTotal = 0.0;
        $halfLifeDays = max(1, (int) config('mastery.recency_half_life_days', 45));

        foreach ($evidence as $item) {
            $weight =
                (float) $item->difficulty_weight
                * (float) $item->recency_weight
                * (float) $item->observation_weight
                * $this->recencyMultiplier($item->observed_at, $halfLifeDays);

            if ($weight <= 0) {
                continue;
            }

            $weightedTotal +=
                $this->fraction($item->raw_score) * $weight;

            $weightTotal += $weight;
        }

        $score = $weightTotal > 0
            ? round(($weightedTotal / $weightTotal) * 100, 2)
            : 0.0;

        return [
            'score' => $score,
            'confidence' => $this->calculateConfidence(
                $observationCount
            ),
            'evidence_count' => $observationCount,
            'band' => $this->resolveBand(
                $score,
                $observationCount
            ),
        ];
    }

    /**
     * Normalise a raw score to a 0..1 fraction, tolerating both the 0..1
     * fractions written by CreateMasteryEvidence and legacy 0..100 values.
     */
    private function fraction(mixed $rawScore): float
    {
        $value = (float) $rawScore;

        return $value > 1 ? min(1.0, $value / 100) : max(0.0, $value);
    }

    /**
     * Exponential recency decay: an answer one half-life old counts for half.
     */
    private function recencyMultiplier(
        ?\DateTimeInterface $observedAt,
        int $halfLifeDays
    ): float {
        if ($observedAt === null) {
            return 1.0;
        }

        $ageDays = abs(now()->diffInDays($observedAt));

        return 2 ** (-$ageDays / $halfLifeDays);
    }

    private function calculateConfidence(
        int $observationCount
    ): float {
        if ($observationCount <= 0) {
            return 0.0;
        }

        return min(
            1.0,
            round($observationCount * 0.2, 4)
        );
    }

    public function resolveBand(
        float $score,
        int $observationCount,
        float $weakThreshold = 60.0,
        float $developingThreshold = 80.0
    ): MasteryBandEnum {
        $minimumObservations = 3;

        if ($observationCount < $minimumObservations) {
            return MasteryBandEnum::INSUFFICIENT_DATA;
        }

        return match (true) {
            $score < $weakThreshold => MasteryBandEnum::WEAK,
            $score < $developingThreshold => MasteryBandEnum::DEVELOPING,
            default => MasteryBandEnum::STRONG,
        };
    }
}
