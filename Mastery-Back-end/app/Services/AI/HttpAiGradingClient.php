<?php

namespace App\Services\AI;

use App\Contracts\AI\AiGradingClientInterface;
use App\Models\AttemptAnswer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP client for the externally-owned AI grading service (see AI/ — NOT
 * touched by this integration; that team owns the service itself). Mirrors
 * Judge0CodeExecutionProvider's shape: a thin, fail-closed HTTP wrapper that
 * never falls back to doing anything locally.
 *
 * Request contract (approved, exact — do not add fields):
 *   {question_id, student_answer, mark}
 * where `mark` is ALWAYS assessment_form_questions.points for the answer's
 * linked form-question — never GradingService::marks()'s legacy
 * live-Question-first fallback (see AttemptAnswer::authoritativeMaxMark()).
 *
 * Canonical-identity migration: `question_id` is the row's own
 * `question_bank.id` (Question::getKey()) — there is no separate
 * ai_question_id column any more (see the schema/model/mapper/importer
 * migration steps that preceded this one). Confirmed directly against the
 * AI grading endpoint's own source (locally AI/QB/app/api/ai_answering.py,
 * `_fetch_question_data()`): it resolves the question via a plain primary-key
 * lookup against the SAME shared `question_bank` table (`db.get(Question,
 * question_id)` / `.eq("id", question_id)`), with no AI-origin filtering at
 * all — every canonical question_bank row is resolvable this way, whether it
 * was AI-generated, imported, or authored directly in Laravel. This class
 * resolves the canonical Question through
 * AttemptAnswer->assessmentFormQuestion->question and sends ITS id — never
 * the attempt_answer_id/assessment_form_question_id correlation key (those
 * stay internal — see CreateGradeProposal/RequestAiGradeProposal, which key
 * everything by attempt_answer_id, never by question identity).
 *
 * Response contract (approved, exact):
 *   {question_id, grade, max_mark, why}
 * The returned `question_id` is validated against the SAME outbound
 * question_bank.id.
 * `max_mark` is NEVER trusted as authoritative — it is compared against the
 * same assessment_form_questions.points the request was built from, purely
 * to validate the response; assessment_form_questions.points remains the
 * only source of truth throughout. A response failing any validation rule
 * (question_id mismatch, non-numeric/out-of-range grade, max_mark mismatch,
 * missing/blank why, malformed body) is rejected outright — this method
 * returns null, exactly as if the AI had declined, and the caller
 * (App\Actions\Grading\CreateGradeProposal) creates no proposal and leaves
 * the answer REVIEW_REQUIRED. Every rejection is logged for instructor/ops
 * visibility since there is no student-facing failure surface for this path.
 */
class HttpAiGradingClient implements AiGradingClientInterface
{
    private const FLOAT_EPSILON = 0.01;

    public function proposeGrade(AttemptAnswer $answer): ?array
    {
        if (! config('ai_grading.enabled')) {
            return null;
        }

        $localQuestion = $answer->assessmentFormQuestion?->question;
        $maxMark = $answer->authoritativeMaxMark();

        // Fail closed on any missing prerequisite — never guess, never send
        // a request the AI service cannot resolve or that has no bounded
        // mark to validate against. In every case this simply leaves the
        // answer REVIEW_REQUIRED (no exception, no proposal) exactly as if
        // the AI had declined.
        if (! $answer->assessmentFormQuestion || ! $localQuestion) {
            Log::warning('[AiGrading] no linked AssessmentFormQuestion/Question — skipping AI request', [
                'attempt_answer_id' => $answer->id,
            ]);

            return null;
        }

        $questionId = (string) $localQuestion->getKey();
        if (trim($questionId) === '') {
            Log::warning('[AiGrading] question has no resolvable canonical id — skipping AI request', [
                'attempt_answer_id' => $answer->id,
            ]);

            return null;
        }

        if ($maxMark === null || $maxMark <= 0) {
            Log::warning('[AiGrading] no positive authoritative max mark (assessment_form_questions.points) — skipping AI request', [
                'attempt_answer_id' => $answer->id,
                'question_id' => $localQuestion->id,
            ]);

            return null;
        }

        $payload = [
            'question_id' => $questionId,
            'student_answer' => $this->serializeAnswer($answer->answer),
            'mark' => $maxMark,
        ];

        try {
            $response = Http::baseUrl((string) config('ai_grading.base_url'))
                ->timeout((int) config('ai_grading.timeout', 20))
                ->connectTimeout((int) config('ai_grading.connect_timeout', 5))
                ->withHeaders($this->headers())
                ->acceptJson()
                ->asJson()
                ->post((string) config('ai_grading.endpoint', '/grade'), $payload);
        } catch (ConnectionException $e) {
            Log::warning('[AiGrading] connection failure calling the AI grading service', [
                'attempt_answer_id' => $answer->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            Log::warning('[AiGrading] non-2xx from the AI grading service', [
                'attempt_answer_id' => $answer->id,
                'status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->json();
        if (! is_array($body)) {
            Log::warning('[AiGrading] malformed (non-JSON-object) response', [
                'attempt_answer_id' => $answer->id,
            ]);

            return null;
        }

        return $this->validateAndMap($answer, $body, $questionId, $maxMark);
    }

    private function headers(): array
    {
        $headers = ['Accept' => 'application/json'];
        if (filled(config('ai_grading.api_key'))) {
            $headers['Authorization'] = 'Bearer '.config('ai_grading.api_key');
        }

        return $headers;
    }

    /** Student answers are always stored as a JSON array (see AttemptAnswer.answer); the HTTP contract sends the plain logical value, never re-shaped. */
    private function serializeAnswer(mixed $answer): mixed
    {
        if (is_array($answer)) {
            return count($answer) === 1 ? $answer[0] : $answer;
        }

        return $answer;
    }

    /**
     * @param  string  $expectedQuestionId  the SAME question_bank.id (Question::getKey()) the outbound request carried.
     * @return array{proposed_marks: float, confidence: null, justification: string, model_version: string|null}|null
     */
    private function validateAndMap(AttemptAnswer $answer, array $body, string $expectedQuestionId, float $expectedMaxMark): ?array
    {
        if (! array_key_exists('question_id', $body)
            || ! array_key_exists('grade', $body)
            || ! array_key_exists('max_mark', $body)
            || ! array_key_exists('why', $body)) {
            Log::warning('[AiGrading] malformed response: missing required field', [
                'attempt_answer_id' => $answer->id,
                'body' => $body,
            ]);

            return null;
        }

        if ((string) $body['question_id'] !== $expectedQuestionId) {
            Log::warning('[AiGrading] question_id mismatch — response discarded', [
                'attempt_answer_id' => $answer->id,
                'expected_question_id' => $expectedQuestionId,
                'received' => $body['question_id'],
            ]);

            return null;
        }

        if (! is_numeric($body['grade'])) {
            Log::warning('[AiGrading] grade is not numeric', [
                'attempt_answer_id' => $answer->id,
                'grade' => $body['grade'],
            ]);

            return null;
        }

        $grade = (float) $body['grade'];
        if ($grade < 0 || $grade > $expectedMaxMark) {
            Log::warning('[AiGrading] grade out of bounds — response discarded', [
                'attempt_answer_id' => $answer->id,
                'grade' => $grade,
                'mark' => $expectedMaxMark,
            ]);

            return null;
        }

        if (! is_numeric($body['max_mark']) || abs((float) $body['max_mark'] - $expectedMaxMark) > self::FLOAT_EPSILON) {
            Log::warning('[AiGrading] max_mark mismatch against assessment_form_questions.points — response discarded', [
                'attempt_answer_id' => $answer->id,
                'expected' => $expectedMaxMark,
                'received' => $body['max_mark'],
            ]);

            return null;
        }

        $why = is_string($body['why']) ? trim($body['why']) : '';
        if ($why === '') {
            Log::warning('[AiGrading] missing/blank why — response discarded', [
                'attempt_answer_id' => $answer->id,
            ]);

            return null;
        }

        return [
            'proposed_marks' => $grade,
            // The approved contract never returns a confidence score —
            // never fabricated here (see interface docblock).
            'confidence' => null,
            'justification' => $why,
            'model_version' => is_string($body['model_version'] ?? null) ? $body['model_version'] : null,
        ];
    }
}
