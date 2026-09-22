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
 * POST /api/question-bank/generate response into an attributes array for the
 * canonical `question_bank` table.
 *
 * Canonical-identity migration: the AI service's `/generate` endpoint
 * (AI/QB app/api/question_bank.py, generate_questions_directly_to_bank())
 * creates the row directly in its own `question_bank` table as part of
 * generation and returns that same row's primary key as the response
 * item's `id` — confirmed by reading that handler directly, not assumed.
 * There is therefore no separate "AI Question ID" to track any more: the
 * AI-returned `id` IS `question_bank.id` for that exact row. This mapper
 * now returns it under the `id` key (not `ai_question_id`, which has no
 * column on `question_bank` and is not reintroduced — see the schema/model
 * migration steps that preceded this one).
 *
 * Pure transform — it does NOT persist. QuestionBankImporter calls
 *     Question::updateOrCreate(['id' => $attrs['id']], $attrs)
 * so re-importing the same generated question UPDATES the exact same
 * question_bank row the AI already created (or creates it with that exact
 * id, if the importer runs against a response the AI service did not
 * already persist — e.g. a test double) — idempotent by construction, via
 * the primary key itself, never a separate unique column.
 *
 * V1 mapping rules:
 *   difficulty  easy -> easy | normal -> medium | hard -> hard
 *   type        mcq        -> single_choice / multiple_response (by answer shape)
 *               true_false -> true_false
 *               essay      -> open_response, unless `subtype` says otherwise:
 *                             subtype=numeric      -> numeric
 *                             subtype=short_answer -> short_answer
 *               coding     -> code (grading stays manual/review — no execution added here)
 *   source = ai, id = <the AI response item's own id, i.e. question_bank.id>
 *   status = the caller's $initialStatus (defaults to in_review — see toAttributes()).
 */
class QuestionBankQuestionMapper
{
    private const TRUE_TOKENS = ['true', 't', '1', 'yes', 'y', 'correct'];

    private const FALSE_TOKENS = ['false', 'f', '0', 'no', 'n', 'incorrect'];

    /**
     * @param  array<string, mixed>  $qbQuestion  one item from the generate response `questions[]`
     * @param  QuestionStatus  $initialStatus  the status the created Question row starts at. Defaults
     *   to IN_REVIEW — the long-standing behavior every caller except the direct
     *   Question Bank generation workflow (GenerateWithAiModal) still relies on.
     *   DirectQuestionGenerationController explicitly passes DRAFT so the generating
     *   Instructor/Academic can review/edit/accept in the results modal before the
     *   question ever reaches the governance queue (see QuestionController::acceptGenerated()).
     * @return array<string, mixed>
     *
     * @throws QuestionBankMappingException  when the item cannot be represented (caller skips it)
     */
    public function toAttributes(array $qbQuestion, Topic $topic, ?int $createdBy = null, QuestionStatus $initialStatus = QuestionStatus::IN_REVIEW): array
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
        $rawSubtype = $this->normaliseToken((string) ($qbQuestion['subtype'] ?? ''));
        // Bug fix: AI/QB's /generate response sends `answer` as a genuine
        // JSON array whenever subtype=multiple_response (confirmed by
        // reading AI/QB app/api/question_bank.py's
        // _format_generated_questions() directly) — every other type
        // always sends a plain string. Casting an array to string here
        // unconditionally (the old behaviour) silently corrupted it to the
        // literal text "Array", which could never resolve against any real
        // option. Preserve the array when present; every other value keeps
        // being cast to a string exactly as before.
        $rawAnswer = $qbQuestion['answer'] ?? '';
        if (! is_array($rawAnswer)) {
            $rawAnswer = (string) $rawAnswer;
        }
        $options = $this->cleanOptions($qbQuestion['options'] ?? []);

        [$type, $optionsColumn, $correctAnswer] = $this->mapTypeAndAnswer($rawType, $rawSubtype, $rawAnswer, $options, $qbQuestion);

        $explanation = trim((string) ($qbQuestion['explanation'] ?? ''));
        $mark = max(1, (int) ($qbQuestion['mark'] ?? 1));

        return [
            // The AI response's own id IS this row's question_bank.id — see
            // this class's docblock. Never a separate tracking column.
            'id' => $aiQuestionId,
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
            'status' => $initialStatus->value,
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
            ['mcq', 'single_choice', 'multiple_response', 'true_false', 'essay', 'short_answer', 'open_response', 'coding', 'code'],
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
     * The AI Question Bank tags open-ended items with a coarse `type` (e.g.
     * "essay") plus a more specific `subtype` ("numeric" / "short_answer" /
     * "open_response") — see AI/QB/app/api/question_bank.py's
     * _format_generated_questions() (emits both fields) and
     * AI/QB/tests/test_canonical_types_contract.py's CORE_TYPE_MAP
     * (`"numeric": ("essay", "numeric")`, `"short_answer": ("essay",
     * "short_answer")`). Read `subtype` first for the coarse types where it
     * disambiguates a distinct canonical type; every coarse type/subtype
     * combination not explicitly recognised here falls through to the
     * original, unchanged behaviour.
     *
     * @param  string|array<int, mixed>  $rawAnswer  a plain string for every type except mcq/multiple_response,
     *   which may also be AI/QB's genuine JSON array shape for subtype=multiple_response — see mapChoice().
     * @param  list<string>  $options
     * @param  array<string, mixed>  $qbQuestion  the full raw generated item (only consulted for coding_config/rubric on the coding branch)
     * @return array{0: string, 1: ?array, 2: array}  [laravel type, options column, correct_answer column]
     */
    private function mapTypeAndAnswer(string $rawType, string $rawSubtype, string|array $rawAnswer, array $options, array $qbQuestion): array
    {
        // Every branch below except the mcq/multiple_response one has always
        // received (and still only ever receives, in practice) a plain
        // string. This safely stringifies the one theoretical edge case of
        // an array reaching a non-choice type, instead of a PHP "Array to
        // string conversion" warning — it never affects the normal string
        // case, which passes through unchanged.
        $rawAnswerText = is_array($rawAnswer)
            ? implode('; ', array_map(fn ($part) => is_scalar($part) ? (string) $part : '', $rawAnswer))
            : $rawAnswer;

        if ($rawType === 'essay' && $rawSubtype === 'numeric') {
            return $this->mapNumeric($rawAnswerText);
        }

        if ($rawType === 'essay' && $rawSubtype === 'short_answer') {
            return [
                QuestionType::SHORT_ANSWER->value,
                null,
                ['model_answer' => trim($rawAnswerText)],
            ];
        }

        return match ($rawType) {
            'coding', 'code' => $this->mapCode($rawAnswerText, $qbQuestion),

            'true_false' => [
                QuestionType::TRUE_FALSE->value,
                null,
                ['correct' => $this->parseBoolean($rawAnswerText)],
            ],

            // essay w/ no subtype (or subtype=open_response), plus the literal
            // short_answer/open_response type values — unchanged: all become
            // OPEN_RESPONSE, exactly as before this fix.
            'essay', 'short_answer', 'open_response' => [
                QuestionType::OPEN_RESPONSE->value,
                null,
                ['model_answer' => trim($rawAnswerText)],
            ],

            // The ONLY branch that ever sees the original, un-stringified
            // $rawAnswer — mapChoice() itself decides how to handle a
            // native array vs. the legacy joined-string shape.
            'mcq', 'single_choice', 'multiple_response' => $this->mapChoice($rawAnswer, $options),

            default => throw QuestionBankMappingException::unsupportedType($rawType),
        };
    }

    /**
     * Canonical NUMERIC shape, identical to manual authoring's
     * `{ correct: <numeric string> }` (StoreQuestionRequest's
     * ValidatesQuestionAnswer::validateTypeSpecificAnswer() requires
     * `is_numeric($answer['correct'])`; questionForm.js's
     * createAnswerPayload() sends the raw input string unconverted).
     */
    private function mapNumeric(string $rawAnswer): array
    {
        $answer = trim($rawAnswer);

        if (! is_numeric($answer)) {
            throw QuestionBankMappingException::unresolvableAnswer("numeric answer \"{$rawAnswer}\" is not a number");
        }

        return [
            QuestionType::NUMERIC->value,
            null,
            ['correct' => $answer],
        ];
    }

    /**
     * Integration-audit Step 3: AI-generated code questions (`type=coding`,
     * `subtype=code` from the generic multi-type workflow — see
     * AI/QB/app/workflows/question_generator.py's `coding_config` handling
     * around line ~303 and AI/QB CORE_TYPE_MAP `"code": ("coding", "code")`)
     * were previously rejected outright. This reuses the EXACT canonical
     * shape manual code authoring already writes — `{starter_code, rubric}`,
     * both strings (questionForm.js's createAnswerPayload() default branch;
     * ValidatesQuestionAnswer::validateTypeSpecificAnswer() requires `rubric`
     * to be a non-empty string) — and additively preserves the richer AI
     * data QuestionAnswerKey.jsx already knows how to display
     * (`reference_solution`) or safely ignores (`coding_config`). No
     * execution/grading behaviour is added: CODE answers still always fall
     * to GradingService::markForReview() (manual review), unchanged.
     *
     * @param  array<string, mixed>  $qbQuestion
     * @return array{0: string, 1: null, 2: array<string, mixed>}
     */
    private function mapCode(string $rawAnswer, array $qbQuestion): array
    {
        $codingConfig = is_array($qbQuestion['coding_config'] ?? null) ? $qbQuestion['coding_config'] : null;
        $starterCode = is_string($codingConfig['starter_code'] ?? null) ? $codingConfig['starter_code'] : '';

        $rubric = $this->extractCodeRubric($qbQuestion['rubric'] ?? null, $codingConfig);
        if ($rubric === null) {
            throw QuestionBankMappingException::unresolvableAnswer('a code question needs a grading rubric');
        }

        $correctAnswer = [
            'starter_code' => $starterCode,
            'rubric' => $rubric,
            'coding_config' => $codingConfig,
        ];

        $referenceSolution = trim($rawAnswer);
        if ($referenceSolution !== '') {
            $correctAnswer['reference_solution'] = $referenceSolution;
        }

        return [QuestionType::CODE->value, null, $correctAnswer];
    }

    /**
     * The canonical manual-authoring rubric is a single free-text string.
     * The AI service's top-level `rubric` field is sometimes that same
     * string, sometimes a `{criteria: [...]}` object (see
     * AI/QB/app/workflows/question_generator.py's rubric prompt rules) —
     * flatten either shape into one string rather than storing an object
     * where the rest of the app (QuestionEditor's edit form) expects text.
     * Falls back to `coding_config.requirements` only if no rubric content
     * exists at all; returns null (caller skips the item) if nothing usable
     * is present anywhere.
     *
     * @param  array<string, mixed>|null  $codingConfig
     */
    private function extractCodeRubric(mixed $rawRubric, ?array $codingConfig): ?string
    {
        if (is_string($rawRubric) && trim($rawRubric) !== '') {
            return trim($rawRubric);
        }

        if (is_array($rawRubric)) {
            $fromCriteria = $this->joinTextList($rawRubric['criteria'] ?? []);
            if ($fromCriteria !== null) {
                return $fromCriteria;
            }
        }

        return $this->joinTextList($codingConfig !== null ? ($codingConfig['requirements'] ?? []) : []);
    }

    /** @param  mixed  $items */
    private function joinTextList($items): ?string
    {
        $lines = array_values(array_filter(
            array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', (array) $items),
            fn (string $item) => $item !== '',
        ));

        return $lines === [] ? null : implode("\n", array_map(fn (string $line) => "- {$line}", $lines));
    }

    /**
     * @param  string|array<int, mixed>  $rawAnswer  a "; "-joined string (legacy/every other AI response
     *   shape) OR a genuine JSON array (AI/QB's real /generate output for subtype=multiple_response —
     *   see _format_generated_questions() in AI/QB/app/api/question_bank.py). Both are accepted; an
     *   array is an explicit, unambiguous "these are all correct answers" signal from the AI, so unlike
     *   the string path below it never silently falls back — every element must resolve or the whole
     *   item is rejected via QuestionBankMappingException.
     * @param  list<string>  $options
     * @return array{0: string, 1: array, 2: array}
     */
    private function mapChoice(string|array $rawAnswer, array $options): array
    {
        if (count($options) < 2) {
            throw QuestionBankMappingException::unresolvableAnswer('an MCQ needs at least two options');
        }

        if (is_array($rawAnswer)) {
            return $this->mapChoiceFromArray($rawAnswer, $options);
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
     * Bug fix: AI/QB's real /generate response sends `answer` as a genuine
     * JSON array for subtype=multiple_response (never a "; "-joined
     * string) — confirmed by reading AI/QB app/api/question_bank.py's
     * _format_generated_questions() directly. An array is an explicit,
     * unambiguous signal that every element is a correct answer — unlike
     * the string path's heuristic splitting (which must guess and falls
     * back to a single-choice interpretation on any doubt), every element
     * here MUST resolve against $options or the whole item is rejected;
     * this deliberately does not catch QuestionBankMappingException the
     * way the string path's ambiguous-split branch does, so an invalid
     * option value is never silently accepted.
     *
     * @param  list<mixed>  $rawAnswer
     * @param  list<string>  $options
     * @return array{0: string, 1: array, 2: array}
     */
    private function mapChoiceFromArray(array $rawAnswer, array $options): array
    {
        $parts = array_values(array_filter(
            array_map(fn ($part) => is_scalar($part) ? trim((string) $part) : '', $rawAnswer),
            fn (string $part) => $part !== '',
        ));

        if ($parts === []) {
            throw QuestionBankMappingException::unresolvableAnswer('multiple_response answer array is empty');
        }

        $resolved = array_values(array_unique(
            array_map(fn (string $part) => $this->resolveOption($part, $options), $parts)
        ));

        // Every element resolved to the same option (e.g. AI sent a
        // duplicate) — a single correct answer is a single_choice shape,
        // not multiple_response, mirroring the string path's own
        // degenerate-case handling below.
        if (count($resolved) === 1) {
            return [QuestionType::SINGLE_CHOICE->value, $options, ['correct' => $resolved[0]]];
        }

        return [QuestionType::MULTIPLE_RESPONSE->value, $options, ['correct' => $resolved]];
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
