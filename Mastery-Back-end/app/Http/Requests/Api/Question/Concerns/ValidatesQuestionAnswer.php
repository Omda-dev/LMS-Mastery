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

        if ($type === QuestionType::NUMERIC->value && ! is_numeric($answer['correct'] ?? null)) {
            $validator->errors()->add('answer', 'Numeric questions require a numeric correct answer.');
        }

        if ($type === QuestionType::CODE->value && ! $this->filledString($answer['rubric'] ?? null)) {
            $validator->errors()->add('answer', 'Code questions require a grading rubric.');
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
