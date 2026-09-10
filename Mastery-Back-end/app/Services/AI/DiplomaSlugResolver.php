<?php

namespace App\Services\AI;

use App\Models\AcademicNode;
use App\Models\AiModule;
use Illuminate\Support\Facades\DB;

/**
 * Resolves a canonical Laravel diploma (an academic_nodes row, level = "diploma")
 * to the diploma-slug string that the AI Question Bank / chatbot ecosystem uses
 * in `modules`, `sessions_chatbot` and `documents`.
 *
 * Why this is not a simple Str::slug():
 *   - Laravel's material ingestion sends `strtolower(str_replace(' ', '_', title))`
 *     (LearningMaterialController), e.g. "AI" -> "ai", "Full Stack" -> "full_stack".
 *   - The chatbot then re-normalises that on write
 *     (app/database/student_progress.py::normalize_diploma_id): anything starting
 *     "ai" or containing "test" collapses to "ai". So "Testing" -> "testing" -> "ai".
 *   - Seed data in `student_progress` additionally uses legacy forms
 *     (ai_mastery / fullstack_mastery / testing_diploma) — but those never reach
 *     `modules` / `documents`, which is what generation scoping reads.
 *
 * Strategy (per Phase 1 findings): look up what slug the ingested data actually
 * uses, and only fall back to a small deterministic rule when there is no data.
 *
 * Existing seeders and stored slug values are NOT modified anywhere.
 */
class DiplomaSlugResolver
{
    public function forNode(AcademicNode $diplomaNode): string
    {
        return $this->forTitle((string) $diplomaNode->title);
    }

    public function forTitle(string $title): string
    {
        $laravelSlug = $this->laravelIngestionSlug($title);
        $chatbotSlug = $this->chatbotNormalize($laravelSlug);

        return $this->lookupIngestedSlug($laravelSlug, $chatbotSlug)
            // No ingested chatbot data yet: return the value the chatbot itself
            // would produce on its next ingest of this diploma.
            ?? $chatbotSlug;
    }

    /**
     * Matches LearningMaterialController's ingestion call byte-for-byte:
     * strtolower(str_replace(' ', '_', $diploma->title)).
     */
    private function laravelIngestionSlug(string $title): string
    {
        return strtolower(str_replace(' ', '_', trim($title)));
    }

    /**
     * Port of the chatbot's normalize_diploma_id() (minus its hard-coded legacy
     * UUID, which is chatbot-internal). Kept small and 1:1 with the Python.
     */
    private function chatbotNormalize(string $value): string
    {
        $d = strtolower(trim($value));

        if ($d === '') {
            return 'ai';
        }

        if (str_starts_with($d, 'ai') || str_contains($d, 'test')) {
            return 'ai';
        }

        return $d;
    }

    /**
     * Returns a slug that ingested data actually uses, or null if there is none.
     * Checks, in order of confidence: exact match, chatbot-normalisation
     * equivalence (finds "ai_mastery" for "ai"), then loose de-underscored
     * containment (finds "fullstack_mastery" for "full_stack").
     */
    private function lookupIngestedSlug(string $laravelSlug, string $chatbotSlug): ?string
    {
        $known = AiModule::query()->select('diploma_id')->distinct()->pluck('diploma_id')
            ->merge(DB::table('sessions_chatbot')->select('diploma_id')->distinct()->pluck('diploma_id'))
            ->merge(DB::table('documents')->whereNotNull('diploma_id')->select('diploma_id')->distinct()->pluck('diploma_id'))
            ->map(fn ($value) => strtolower(trim((string) $value)))
            ->filter()
            ->unique()
            ->values();

        if ($known->isEmpty()) {
            return null;
        }

        foreach ([$chatbotSlug, $laravelSlug] as $candidate) {
            if ($known->contains($candidate)) {
                return $candidate;
            }
        }

        $normalisedMatch = $known->first(
            fn (string $value) => $this->chatbotNormalize($value) === $chatbotSlug
        );
        if ($normalisedMatch !== null) {
            return $normalisedMatch;
        }

        $bare = str_replace('_', '', $laravelSlug);
        if ($bare !== '') {
            return $known->first(function (string $value) use ($bare) {
                $candidate = str_replace('_', '', $value);

                return $candidate !== ''
                    && (str_contains($candidate, $bare) || str_contains($bare, $candidate));
            });
        }

        return null;
    }
}
