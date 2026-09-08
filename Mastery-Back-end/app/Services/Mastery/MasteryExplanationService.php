<?php

namespace App\Services\Mastery;

use Illuminate\Support\Collection;

class MasteryExplanationService
{
    /**
     * Build a short, deterministic sentence describing how a topic score was reached.
     * Pure: derived only from the explanation payload, no database access.
     *
     * @param  array<string, mixed>  $explanation  Output of MasteryRepository::getExplanation()
     */
    public function summarize(array $explanation): string
    {
        $evidence = Collection::make($explanation['evidence'] ?? []);
        $total = $evidence->count();

        if ($total === 0) {
            return 'No released answers have been recorded for this topic yet.';
        }

        $atOrAboveHalf = $evidence
            ->filter(fn ($item) => $this->fraction($item->raw_score ?? 0) >= 0.5)
            ->count();

        $latest = optional($evidence->first())->observed_at;
        $recency = $latest ? $latest->diffForHumans() : 'recently';

        return sprintf(
            '%d of %d released %s scored at or above half marks. Most recent evidence recorded %s.',
            $atOrAboveHalf,
            $total,
            $total === 1 ? 'answer' : 'answers',
            $recency,
        );
    }

    /**
     * Normalise a raw score that may be stored as a 0..1 fraction or a 0..100 percentage.
     */
    private function fraction(mixed $rawScore): float
    {
        $value = (float) $rawScore;

        return $value > 1 ? $value / 100 : $value;
    }
}
