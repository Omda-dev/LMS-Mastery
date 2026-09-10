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

    private function looksLikeTimeout(string $message): bool
    {
        $message = strtolower($message);

        return str_contains($message, 'timed out')
            || str_contains($message, 'timeout')
            || str_contains($message, 'error 28');
    }
}
