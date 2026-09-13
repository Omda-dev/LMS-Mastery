<?php

namespace App\Services\CodeExecution;

/**
 * Normalizes a CODE question's `correct_answer` JSON
 * (`{starter_code, rubric, coding_config, reference_solution?}` — the exact
 * shape QuestionBankQuestionMapper::mapCode() writes and QuestionEditor's
 * manual-authoring form also writes, per questionForm.js's
 * createAnswerPayload()) into one typed, read-only view used by both
 * AttemptLifecycleService (student delivery) and GradingService (grading).
 * Never persists anything, never calls the AI, never touches
 * DeterministicAssemblyService.
 *
 * Test-case visibility contract (new in Code V2 — the AI service and the
 * pre-Code-V2 manual editor never distinguished visible/hidden at all):
 *   - coding_config.visible_tests[]  -> always visible to the student
 *   - coding_config.hidden_tests[]   -> never visible, grading-only
 *   - coding_config.test_cases[]     -> the AI's own undifferentiated list;
 *       an item is treated as visible ONLY if it explicitly says
 *       `"visible": true` or `"hidden": false` — everything else defaults
 *       to HIDDEN. This is a deliberate fail-safe default: every code
 *       question generated before this phase has no visibility marker at
 *       all, and defaulting those to hidden means no pre-existing question
 *       starts leaking answer-revealing test output to students the moment
 *       this ships.
 * Every test case (visible or hidden) is used for grading; only the visible
 * ones are ever returned by studentSafe().
 */
class CodeQuestionConfig
{
    /**
     * @param  list<array{input: string, expected_output: string}>  $visibleTests
     * @param  list<array{input: string, expected_output: string}>  $hiddenTests
     */
    private function __construct(
        public readonly ?string $language,
        public readonly string $starterCode,
        public readonly mixed $rubric,
        public readonly array $visibleTests,
        public readonly array $hiddenTests,
        public readonly ?string $referenceSolution,
    ) {
    }

    public static function fromCorrectAnswer(mixed $correctAnswer): self
    {
        $correctAnswer = is_array($correctAnswer) ? $correctAnswer : [];
        $codingConfig = is_array($correctAnswer['coding_config'] ?? null) ? $correctAnswer['coding_config'] : [];

        $language = $codingConfig['language'] ?? null;
        $language = is_string($language) && trim($language) !== '' ? strtolower(trim($language)) : null;

        $starterCode = $correctAnswer['starter_code'] ?? $codingConfig['starter_code'] ?? '';
        $starterCode = is_string($starterCode) ? $starterCode : '';

        $referenceSolution = $correctAnswer['reference_solution'] ?? null;
        $referenceSolution = is_string($referenceSolution) && trim($referenceSolution) !== '' ? $referenceSolution : null;

        $visible = self::normalizeTestList($codingConfig['visible_tests'] ?? []);
        $hidden = self::normalizeTestList($codingConfig['hidden_tests'] ?? []);

        foreach ((array) ($codingConfig['test_cases'] ?? []) as $item) {
            $normalized = self::normalizeTestCase($item);
            if ($normalized === null) {
                continue;
            }
            $isExplicitlyVisible = (is_array($item) && (($item['visible'] ?? null) === true || ($item['hidden'] ?? null) === false));
            $isExplicitlyVisible ? $visible[] = $normalized : $hidden[] = $normalized;
        }

        return new self(
            language: $language,
            starterCode: $starterCode,
            rubric: $correctAnswer['rubric'] ?? null,
            visibleTests: $visible,
            hiddenTests: $hidden,
            referenceSolution: $referenceSolution,
        );
    }

    /** @return list<array{input: string, expected_output: string}> */
    private static function normalizeTestList(mixed $items): array
    {
        $out = [];
        foreach ((array) $items as $item) {
            $normalized = self::normalizeTestCase($item);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }

        return $out;
    }

    private static function normalizeTestCase(mixed $item): ?array
    {
        if (! is_array($item)) {
            return null;
        }

        $expected = $item['expected_output'] ?? $item['output'] ?? null;
        if ($expected === null || (! is_scalar($expected))) {
            return null;
        }

        $input = $item['input'] ?? '';

        return [
            'input' => is_scalar($input) ? (string) $input : '',
            'expected_output' => (string) $expected,
        ];
    }

    /** @return list<array{input: string, expected_output: string}> */
    public function allTests(): array
    {
        return [...$this->visibleTests, ...$this->hiddenTests];
    }

    /**
     * A code question can only be automatically graded when it actually has
     * a supported language AND at least one test case (visible or hidden).
     * Every AI-generated question authored before Code V2 that never got
     * test_cases at all (the common case per the AI generator's own
     * fallback — see app/workflows/question_generator.py) correctly reports
     * false here and stays on manual review, exactly as it always has.
     */
    public function isExecutable(): bool
    {
        return $this->language !== null
            && array_key_exists($this->language, (array) config('code_execution.languages', []))
            && $this->allTests() !== [];
    }

    /**
     * The ONLY subset of this config ever allowed to reach a student —
     * used by AttemptLifecycleService when it freezes item_order_snapshot.
     * Never includes rubric, reference_solution, or a single hidden test.
     *
     * @return array{language: ?string, starter_code: string, visible_tests: list<array{input: string, expected_output: string}>}
     */
    public function studentSafe(): array
    {
        return [
            'language' => $this->language,
            'starter_code' => $this->starterCode,
            'visible_tests' => $this->visibleTests,
        ];
    }
}
