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
 */
class QuestionBankClient
{
    private const GENERATE_PATH = '/api/question-bank/generate';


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
