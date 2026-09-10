<?php

namespace App\Services\AI;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Exceptions\QuestionBankMappingException;
use App\Models\Topic;

/**
 * Converts one generated question from the AI Question Bank
 * POST /api/question-bank/generate response into an attributes array for our
 * canonical `questions` table.
 *
 * Pure transform — it does NOT persist. The Phase 3 importer will call
 *     Question::updateOrCreate(['ai_question_id' => $attrs['ai_question_id']], $attrs)
 * so re-importing the same generated question updates rather than duplicates
 * (idempotency via the unique questions.ai_question_id column).
 *
 * V1 mapping rules:
 *   difficulty  easy -> easy | normal -> medium | hard -> hard
 *   type        mcq        -> single_choice / multiple_response (by answer shape)
 *               true_false -> true_false
 *               essay      -> open_response
 *               coding     -> rejected (throws; caller skips)
 *   source = ai, status = in_review, ai_question_id = <question_bank.id>
 */
class QuestionBankQuestionMapper
{
    private const TRUE_TOKENS = ['true', 't', '1', 'yes', 'y', 'correct'];

    private const FALSE_TOKENS = ['false', 'f', '0', 'no', 'n', 'incorrect'];

    /**
     * @param  array<string, mixed>  $qbQuestion  one item from the generate response `questions[]`
     * @return array<string, mixed>
     *
     * @throws QuestionBankMappingException  when the item cannot be represented (caller skips it)
     */
    public function toAttributes(array $qbQuestion, Topic $topic, ?int $createdBy = null): array
    {
        $aiQuestionId = trim((string) ($qbQuestion['id'] ?? ''));
        if ($aiQuestionId === '') {
            throw new QuestionBankMappingException('Generated question is missing its id.', 'missing_id');
        }

        $content = trim((string) ($qbQuestion['question_text'] ?? ''));
        if ($content === '') {
            throw QuestionBankMappingException::emptyQuestion();
        }

        $difficulty = $this->mapDifficulty((string) ($qbQuestion['difficulty'] ?? ''));

        $rawType = $this->normaliseToken((string) ($qbQuestion['type'] ?? ''));
        $rawAnswer = (string) ($qbQuestion['answer'] ?? '');
        $options = $this->cleanOptions($qbQuestion['options'] ?? []);

        [$type, $optionsColumn, $correctAnswer] = $this->mapTypeAndAnswer($rawType, $rawAnswer, $options);

        $explanation = trim((string) ($qbQuestion['explanation'] ?? ''));
        $mark = max(1, (int) ($qbQuestion['mark'] ?? 1));

        return [
            'ai_question_id' => $aiQuestionId,
            'topic_id' => $topic->id,
            'created_by' => $createdBy,
            'type' => $type,
            'difficulty' => $difficulty,
            'content' => $content,
            'options' => $optionsColumn,
            'correct_answer' => $correctAnswer,
            'explanation' => $explanation !== '' ? $explanation : null,
            'mark' => $mark,
            'default_points' => $mark,
            'language' => 'en',
            'source' => QuestionSource::AI->value,
            'status' => QuestionStatus::IN_REVIEW->value,
            'generation_brief' => $this->generationBrief($qbQuestion),
        ];
    }

    /**
     * A cheap "would toAttributes() succeed on the type alone" check, so the
     * Phase 3 importer can skip coding / unknown types without try/catch.
     */
    public function supports(array $qbQuestion): bool
    {
        return in_array(
            $this->normaliseToken((string) ($qbQuestion['type'] ?? '')),
            ['mcq', 'single_choice', 'multiple_response', 'true_false', 'essay', 'short_answer', 'open_response'],
            true,
        );
    }

    private function mapDifficulty(string $raw): string
    {
        return match ($this->normaliseToken($raw)) {
            'easy' => QuestionDifficulty::EASY->value,
            'normal', 'medium' => QuestionDifficulty::MEDIUM->value,
            'hard' => QuestionDifficulty::HARD->value,
            default => throw QuestionBankMappingException::unknownDifficulty($raw),
        };
    }

    /**
     * @param  list<string>  $options
     * @return array{0: string, 1: ?array, 2: array}  [laravel type, options column, correct_answer column]
     */
    private function mapTypeAndAnswer(string $rawType, string $rawAnswer, array $options): array
    {
        return match ($rawType) {
            'coding', 'code' => throw QuestionBankMappingException::unsupportedType('coding'),

            'true_false' => [
                QuestionType::TRUE_FALSE->value,
                null,
                ['correct' => $this->parseBoolean($rawAnswer)],
            ],

            'essay', 'short_answer', 'open_response' => [
                QuestionType::OPEN_RESPONSE->value,
                null,
                ['model_answer' => trim($rawAnswer)],
            ],

            'mcq', 'single_choice', 'multiple_response' => $this->mapChoice($rawAnswer, $options),

            default => throw QuestionBankMappingException::unsupportedType($rawType),
        };
    }

    /**
     * @param  list<string>  $options
     * @return array{0: string, 1: array, 2: array}
     */
    private function mapChoice(string $rawAnswer, array $options): array
    {
        if (count($options) < 2) {
            throw QuestionBankMappingException::unresolvableAnswer('an MCQ needs at least two options');
        }

        $answer = trim($rawAnswer);

        // An exact single-option match always wins — this also protects options
        // that themselves contain the "; " / "," separators used for multi-answers.
        if ($answer !== '' && in_array($answer, $options, true)) {
            return [QuestionType::SINGLE_CHOICE->value, $options, ['correct' => $answer]];
        }

        $parts = $this->splitMultiAnswer($answer);

        if (count($parts) >= 2) {
            try {
                $resolved = array_values(array_unique(
                    array_map(fn (string $part) => $this->resolveOption($part, $options), $parts)
                ));
            } catch (QuestionBankMappingException) {
                $resolved = [];
            }

            if (count($resolved) >= 2) {
                return [QuestionType::MULTIPLE_RESPONSE->value, $options, ['correct' => $resolved]];
            }
        }

        return [
            QuestionType::SINGLE_CHOICE->value,
            $options,
            ['correct' => $this->resolveOption($answer, $options)],
        ];
    }

    /**
     * @param  list<string>  $options
     */
    private function resolveOption(string $answer, array $options): string
    {
        $answer = trim($answer);

        if ($answer !== '' && in_array($answer, $options, true)) {
            return $answer;
        }

        // "A" / "b" / "A)" / "B." / "C:" letter references
        if (preg_match('/^([A-Za-z])\s*[).:-]?$/', $answer, $m)) {
            $index = ord(strtoupper($m[1])) - 65;
            if ($index >= 0 && $index < count($options)) {
                return $options[$index];
            }
        }

        // "A) full option text" — strip the letter prefix, then match
        if (preg_match('/^[A-Za-z]\s*[).:-]\s*(.+)$/', $answer, $m)) {
            $stripped = trim($m[1]);
            $match = $this->caseInsensitiveMatch($stripped, $options);
            if ($match !== null) {
                return $match;
            }
        }

        $match = $this->caseInsensitiveMatch($answer, $options);
        if ($match !== null) {
            return $match;
        }

        throw QuestionBankMappingException::unresolvableAnswer(
            "\"{$answer}\" is not one of [".implode(' | ', $options).']'
        );
    }

    /**
     * @param  list<string>  $options
     */
    private function caseInsensitiveMatch(string $needle, array $options): ?string
    {
        $needle = mb_strtolower(trim($needle));
        foreach ($options as $option) {
            if (mb_strtolower($option) === $needle) {
                return $option;
            }
        }

        return null;
    }

    /**
     * The service joins a multiple-answer with "; " (see its question workflow),
     * so ";" is the primary separator; "," / " and " are only tried as a
     * fallback and the exact-option guard in mapChoice() protects options that
     * legitimately contain those characters.
     *
     * @return list<string>
     */
    private function splitMultiAnswer(string $answer): array
    {
        $answer = trim($answer);
        $pattern = str_contains($answer, ';')
            ? '/\s*;\s*/'
            : '/\s*,\s*|\s+(?:and|&)\s+/i';

        $parts = preg_split($pattern, $answer) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
    }

    private function parseBoolean(string $raw): bool
    {
        $token = $this->normaliseToken($raw);

        if (in_array($token, self::TRUE_TOKENS, true)) {
            return true;
        }

        if (in_array($token, self::FALSE_TOKENS, true)) {
            return false;
        }

        throw QuestionBankMappingException::unresolvableAnswer("true/false answer \"{$raw}\"");
    }

    /**
     * @param  mixed  $options
     * @return list<string>
     */
    private function cleanOptions($options): array
    {
        if (! is_array($options)) {
            return [];
        }

        return array_values(array_filter(
            array_map(fn ($o) => is_scalar($o) ? trim((string) $o) : '', $options),
            fn ($o) => $o !== '',
        ));
    }

    private function normaliseToken(string $value): string
    {
        $value = strtolower(trim($value));

        if (str_contains($value, '.')) {
            $value = substr($value, strrpos($value, '.') + 1);
        }

        return $value;
    }

    /** @param  array<string, mixed>  $qbQuestion */
    private function generationBrief(array $qbQuestion): string
    {
        return sprintf(
            'AI Question Bank · module %s · session %s',
            $qbQuestion['module_id'] ?? '?',
            $qbQuestion['session_id'] ?? 'all',
        );
    }
}
