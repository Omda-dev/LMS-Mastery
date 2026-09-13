<?php

namespace App\Http\Requests\Api\Question\Concerns;

use App\Enums\QuestionType;
use Illuminate\Validation\Validator;

trait ValidatesQuestionAnswer
{
    protected function validateTypeSpecificAnswer(Validator $validator): void
    {
        $type = $this->string('type')->value();
        $answer = $this->input('answer', []);

        if (! is_array($answer)) {
            $validator->errors()->add('answer', 'The answer configuration must be an object.');

            return;
        }

        if ($type === QuestionType::SINGLE_CHOICE->value) {
            $options = $this->cleanOptions($answer['options'] ?? []);
            $correct = $answer['correct'] ?? null;
            if (count($options) < 2 || ! is_string($correct) || ! in_array($correct, $options, true)) {
                $validator->errors()->add('answer', 'Single Choice requires at least two options and one valid correct option.');
            }
        }

        if ($type === QuestionType::MULTIPLE_RESPONSE->value) {
            $options = $this->cleanOptions($answer['options'] ?? []);
            $correct = $answer['correct'] ?? [];
            $valid = count($options) >= 2
                && is_array($correct)
                && count($correct) > 0
                && count(array_diff($correct, $options)) === 0;
            if (! $valid) {
                $validator->errors()->add('answer', 'Multiple Response requires at least two options and one or more valid correct options.');
            }
        }

        if ($type === QuestionType::TRUE_FALSE->value && ! is_bool($answer['correct'] ?? null)) {
            $validator->errors()->add('answer', 'True/False requires a boolean correct answer.');
        }

        if ($type === QuestionType::SHORT_ANSWER->value && ! $this->filledString($answer['model_answer'] ?? null)) {
            $validator->errors()->add('answer', 'Short Answer requires a model answer.');
        }

        if ($type === QuestionType::NUMERIC->value) {
            $this->validateNumericAnswer($validator, $answer);
        }

        if ($type === QuestionType::CODE->value) {
            if (! $this->filledString($answer['rubric'] ?? null)) {
                $validator->errors()->add('answer', 'Code questions require a grading rubric.');
            }

            $this->validateCodeAnswer($validator, $answer);
        }
    }

    /**
     * Code V2: `coding_config.language` / `visible_tests` / `hidden_tests`
     * are entirely OPTIONAL additions to the existing `{starter_code, rubric}`
     * shape (same pattern as Step 11's numeric tolerance/unit) — every code
     * question authored before this phase has none of these keys and keeps
     * validating exactly as before. When present, `language` must be one of
     * the execution allowlist in config('code_execution.languages') — never
     * silently accepted and then rejected only at grading time.
     */
    private function validateCodeAnswer(Validator $validator, array $answer): void
    {
        $codingConfig = $answer['coding_config'] ?? null;
        if ($codingConfig === null) {
            return;
        }

        if (! is_array($codingConfig)) {
            $validator->errors()->add('answer', 'Code question configuration must be an object.');

            return;
        }

        if (array_key_exists('language', $codingConfig) && $codingConfig['language'] !== null && $codingConfig['language'] !== '') {
            $language = is_string($codingConfig['language']) ? strtolower(trim($codingConfig['language'])) : null;
            $allowed = array_keys((array) config('code_execution.languages', []));
            if ($language === null || ! in_array($language, $allowed, true)) {
                $validator->errors()->add('answer', 'Code language must be one of: '.implode(', ', $allowed).'.');
            }
        }

        foreach (['visible_tests', 'hidden_tests', 'test_cases'] as $key) {
            if (! array_key_exists($key, $codingConfig)) {
                continue;
            }
            if (! $this->isValidTestCaseList($codingConfig[$key])) {
                $validator->errors()->add('answer', "Code question \"{$key}\" must be a list of {input, expected_output} objects.");
            }
        }
    }

    private function isValidTestCaseList(mixed $tests): bool
    {
        if (! is_array($tests)) {
            return false;
        }

        foreach ($tests as $test) {
            if (! is_array($test) || ! array_key_exists('expected_output', $test) || ! is_scalar($test['expected_output'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Integration-audit Step 11: `tolerance` and `unit` are optional
     * additions to the existing `{ correct }` numeric shape — no new schema,
     * same `correct_answer` JSON column. Both are validated here but never
     * required, so every numeric question authored before this phase (no
     * `tolerance`/`unit` keys at all) keeps validating exactly as before.
     */
    private function validateNumericAnswer(Validator $validator, array $answer): void
    {
        if (! is_numeric($answer['correct'] ?? null)) {
            $validator->errors()->add('answer', 'Numeric questions require a numeric correct answer.');
        }

        if (array_key_exists('tolerance', $answer) && $answer['tolerance'] !== null && $answer['tolerance'] !== '') {
            if (! is_numeric($answer['tolerance']) || (float) $answer['tolerance'] < 0) {
                $validator->errors()->add('answer', 'Numeric tolerance must be zero or greater.');
            }
        }

        if (array_key_exists('unit', $answer) && $answer['unit'] !== null && $answer['unit'] !== '') {
            if (! is_string($answer['unit']) || mb_strlen($answer['unit']) > 32) {
                $validator->errors()->add('answer', 'Numeric unit must be a short label (max 32 characters).');
            }
        }
    }

    private function cleanOptions(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }

        return array_values(array_filter($options, fn ($option) => $this->filledString($option)));
    }

    private function filledString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
