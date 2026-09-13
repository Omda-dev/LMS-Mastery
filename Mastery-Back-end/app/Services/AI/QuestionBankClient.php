<?php

namespace App\Services\AI;

use App\Exceptions\QuestionBankServiceException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The only place Laravel talks HTTP to the external AI Question Bank service.
 *
 * - honours config('question_bank.enabled' | 'base_url' | 'timeout')
 * - sends X-User-Id = the requesting Laravel users.id (the service's auth header)
 * - POST /api/question-bank/generate, no automatic retry
 * - every low-level failure becomes a QuestionBankServiceException with a safe
 *   message; the raw upstream body / traceback is logged, never returned.
 *
 * Integration-audit Step 6: also proxies POST /api/question-bank/allocate-marks
 * (AI/QB app/api/question_bank.py's allocate_marks_endpoint() — confirmed via
 * AI/QB tests/test_allocate_marks_api.py). This is a lightweight, stateless,
 * side-effect-free endpoint (no auth header, no DB writes on the AI side), so
 * allocateMarks() below sends no X-User-Id. Laravel never reimplements
 * allocate_integer_marks() — this method is a pure HTTP proxy, identical in
 * spirit to generate() above.
 */
class QuestionBankClient
{
    /**
     * Route contract audit (validation pass, Concern 3): every path below is
     * mounted TWICE by the AI service (AI/QB app/main.py) — once at
     * `settings.API_V1_STR` (default `/api`, confirmed via AI/QB
     * app/config.py and the service's own committed .env, which does not
     * override it) and again, unconditionally whenever that default is in
     * effect, at `/api/v1` ("Support /api/v1 alias prefix for frontend API
     * conventions" — the service's own comment). Both prefixes are genuine,
     * simultaneously-live aliases of the identical router — there is no
     * functional difference. `/api` is used here because it is the
     * un-aliased, primary prefix (it is also what the service's own
     * OpenAPI schema is rooted at — `openapi_url=f"{API_V1_STR}/openapi.json"`)
     * and because it matches this class's own pre-existing generate()/
     * allocate-marks() paths. `/api/v1/question-bank/...` would work
     * identically today, but is not used, to keep all three endpoints on
     * one consistent prefix. DirectQuestionGenerationStreamApiTest asserts
     * this exact URL so a change here is never silent.
     */
    private const GENERATE_PATH = '/api/question-bank/generate';

    private const ALLOCATE_MARKS_PATH = '/api/question-bank/allocate-marks';

    private const GENERATE_STREAM_PATH = '/api/question-bank/generate-stream';

    /**
     * @param  array<string, mixed>  $payload  the exact DirectGenerationRequest body
     * @return array<string, mixed>  the decoded service response (guaranteed to contain a `questions` array)
     *
     * @throws QuestionBankServiceException
     */
    public function generate(array $payload, int $userId): array
    {
        if (! config('question_bank.enabled')) {
            throw QuestionBankServiceException::disabled();
        }

        try {
            $response = Http::baseUrl((string) config('question_bank.base_url'))
                ->timeout((int) config('question_bank.timeout', 300))
                ->connectTimeout(10)
                ->withHeaders(['X-User-Id' => (string) $userId])
                ->acceptJson()
                ->asJson()
                // Deliberately NO ->retry(): generation is a costly, non-idempotent
                // LLM call. A failed POST is surfaced, not silently repeated.
                ->post(self::GENERATE_PATH, $payload);
        } catch (ConnectionException $e) {
            Log::warning('[QuestionBank] connection failure on generate', ['error' => $e->getMessage()]);

            throw $this->looksLikeTimeout($e->getMessage())
                ? QuestionBankServiceException::timeout($e)
                : QuestionBankServiceException::unreachable($e);
        }

        if ($response->failed()) {
            Log::warning('[QuestionBank] non-2xx on generate', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw QuestionBankServiceException::badResponse($response->status());
        }

        $body = $response->json();

        if (! is_array($body) || ! isset($body['questions']) || ! is_array($body['questions'])) {
            Log::warning('[QuestionBank] unreadable generate response', ['body' => $response->body()]);

            throw QuestionBankServiceException::invalidPayload();
        }

        return $body;
    }

    /**
     * @param  int  $totalMarks
     * @param  array{easy: int, normal: int, hard: int}  $difficultyCounts  AI vocabulary (already translated by the caller)
     * @return array<string, mixed>  the decoded service response (guaranteed to contain an `allocations` array)
     *
     * @throws QuestionBankServiceException
     */
    public function allocateMarks(int $totalMarks, array $difficultyCounts): array
    {
        if (! config('question_bank.enabled')) {
            throw QuestionBankServiceException::disabled();
        }

        try {
            $response = Http::baseUrl((string) config('question_bank.base_url'))
                ->timeout((int) config('question_bank.timeout', 300))
                ->connectTimeout(10)
                ->acceptJson()
                ->asJson()
                // Stateless and side-effect-free on the AI side (see class docblock)
                // — a retry here would not risk creating duplicate content, but this
                // still matches generate()'s "surface, don't silently repeat" policy.
                ->post(self::ALLOCATE_MARKS_PATH, [
                    'total_marks' => $totalMarks,
                    'difficulty_counts' => $difficultyCounts,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('[QuestionBank] connection failure on allocate-marks', ['error' => $e->getMessage()]);

            throw $this->looksLikeTimeout($e->getMessage())
                ? QuestionBankServiceException::timeout($e)
                : QuestionBankServiceException::unreachable($e);
        }

        if ($response->status() === 400) {
            $detail = $response->json('detail');
            throw QuestionBankServiceException::invalidRequest(
                is_string($detail) && $detail !== '' ? $detail : 'The marks allocation request was rejected.'
            );
        }

        if ($response->failed()) {
            Log::warning('[QuestionBank] non-2xx on allocate-marks', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw QuestionBankServiceException::badResponse($response->status());
        }

        $body = $response->json();

        if (! is_array($body) || ! isset($body['allocations']) || ! is_array($body['allocations'])) {
            Log::warning('[QuestionBank] unreadable allocate-marks response', ['body' => $response->body()]);

            throw QuestionBankServiceException::invalidPayload();
        }

        return $body;
    }

    /**
     * Integration-audit Step 7: proxies POST /api/question-bank/generate-stream
     * (AI/QB app/api/question_bank.py's generate_questions_stream() —
     * confirmed via direct read of that function and of every
     * progress_callback() call site in AI/QB
     * app/workflows/question_generator.py). Each upstream frame is exactly
     * `data: <json>\n\n` (plain SSE "message" events, no `event:`/`id:`
     * lines). $onEvent is invoked once per decoded JSON object, in arrival
     * order, as soon as each frame is complete — the body is read
     * progressively (Guzzle's `stream` request option) and NEVER buffered in
     * full, so the caller can re-emit every event to its own client in real
     * time. Checks connection_aborted() between reads so an abandoned
     * request stops pulling from the AI service instead of running to
     * completion unattended.
     *
     * @param  array<string, mixed>  $payload  the exact DirectGenerationRequest body
     * @param  callable(array<string, mixed>): void  $onEvent
     *
     * @throws QuestionBankServiceException  before the first byte is read (disabled / unreachable / timeout / non-2xx)
     */
    public function stream(array $payload, int $userId, callable $onEvent): void
    {
        if (! config('question_bank.enabled')) {
            throw QuestionBankServiceException::disabled();
        }

        try {
            $response = Http::baseUrl((string) config('question_bank.base_url'))
                ->timeout((int) config('question_bank.timeout', 300))
                ->connectTimeout(10)
                ->withHeaders(['X-User-Id' => (string) $userId])
                ->acceptJson()
                ->asJson()
                // Guzzle streams the body lazily instead of buffering it —
                // required so events reach $onEvent as they arrive, not all
                // at once after generation finishes.
                ->withOptions(['stream' => true])
                ->post(self::GENERATE_STREAM_PATH, $payload);
        } catch (ConnectionException $e) {
            Log::warning('[QuestionBank] connection failure opening generate-stream', ['error' => $e->getMessage()]);

            throw $this->looksLikeTimeout($e->getMessage())
                ? QuestionBankServiceException::timeout($e)
                : QuestionBankServiceException::unreachable($e);
        }

        if ($response->failed()) {
            Log::warning('[QuestionBank] non-2xx opening generate-stream', ['status' => $response->status()]);

            throw QuestionBankServiceException::badResponse($response->status());
        }

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';

        try {
            while (! $body->eof()) {
                if (function_exists('connection_aborted') && connection_aborted()) {
                    break;
                }

                $chunk = $body->read(8192);
                if ($chunk === '') {
                    continue;
                }

                $buffer .= $chunk;
                while (($boundary = strpos($buffer, "\n\n")) !== false) {
                    $this->dispatchFrame(substr($buffer, 0, $boundary), $onEvent);
                    $buffer = substr($buffer, $boundary + 2);
                }
            }

            // Defensive: the AI service always terminates a frame with a
            // blank line, but a trailing partial frame (e.g. the connection
            // closed exactly at EOF) should still reach the caller.
            if (trim($buffer) !== '') {
                $this->dispatchFrame($buffer, $onEvent);
            }
        } finally {
            try {
                $body->close();
            } catch (\Throwable) {
                // Best-effort cleanup only.
            }
        }
    }

    /** @param  callable(array<string, mixed>): void  $onEvent */
    private function dispatchFrame(string $frame, callable $onEvent): void
    {
        foreach (explode("\n", $frame) as $line) {
            $line = trim($line);
            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $json = trim(substr($line, 5));
            if ($json === '') {
                continue;
            }

            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $onEvent($decoded);
            }
        }
    }

    private function looksLikeTimeout(string $message): bool
    {
        $message = strtolower($message);

        return str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'error 28');
    }
}
