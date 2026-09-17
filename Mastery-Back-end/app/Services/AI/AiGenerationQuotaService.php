<?php

namespace App\Services\AI;

use App\Exceptions\AiGenerationQuotaExceededException;
use Illuminate\Support\Facades\Cache;

/**
 * Per-authenticated-user quota bucket for Question Bank -> "Generate with
 * AI" DIRECT generation only (DirectQuestionGenerationController — the
 * assessment-blueprint-driven generation path never calls this service and
 * is unaffected). 5 successfully generated questions per 60-second window
 * that starts on first use and does NOT extend on every subsequent request
 * within it (product spec: "avoid extending the cooldown after every
 * request" — 00:00 generate 2, 00:15 generate 2, 00:30 generate 1 all share
 * one window that still resets at 01:00, not 01:30).
 *
 * State lives entirely in Laravel's cache — never a migration, never
 * localStorage/sessionStorage (the product spec is explicit that the server
 * must stay authoritative) — keyed per user id so quota is never shared
 * across users.
 *
 * reserve()/release() are a reserve-then-commit-or-rollback pair: the full
 * requested count is reserved atomically (Cache::lock, so two concurrent
 * requests for the same user can never together push `used` past the limit)
 * BEFORE the slow, non-idempotent call to the AI service, then release()
 * hands back whatever the AI service did NOT actually generate — including
 * the full amount on an outright failure. The net effect is that `used`
 * always equals exactly the number of questions actually generated
 * successfully, never the requested count and never anything for a
 * failed/validation-rejected call, while still being race-safe.
 */
class AiGenerationQuotaService
{
    /** Defaults, mirrored by config('question_bank.ai_generation_quota.*') — see that config file. */
    public const LIMIT = 5;

    public const WINDOW_SECONDS = 60;

    private function limit(): int
    {
        return (int) config('question_bank.ai_generation_quota.limit', self::LIMIT);
    }

    private function windowSeconds(): int
    {
        return (int) config('question_bank.ai_generation_quota.window_seconds', self::WINDOW_SECONDS);
    }

    /** Read-only snapshot — never mutates state. */
    public function status(int $userId): array
    {
        $now = now()->getTimestamp();

        return $this->present($this->activeOrFreshWindow($userId, $now), $now);
    }

    /**
     * @throws AiGenerationQuotaExceededException  when $count exceeds what remains in the active (or about-to-start) window
     * @return array{limit: int, used: int, remaining: int, reset_in_seconds: int, reset_at: int}
     */
    public function reserve(int $userId, int $count): array
    {
        return Cache::lock($this->lockKey($userId), 10)->block(5, function () use ($userId, $count) {
            $now = now()->getTimestamp();
            $window = $this->activeOrFreshWindow($userId, $now);
            $remaining = $this->limit() - $window['used'];

            if ($count > $remaining) {
                throw new AiGenerationQuotaExceededException(
                    $this->limit(),
                    $window['used'],
                    max(0, $remaining),
                    $window['active'] ? max(0, $window['reset_at'] - $now) : 0,
                );
            }

            $window['used'] += $count;
            $this->store($userId, $window['used'], $window['reset_at'], $now);
            // Just stored with a reset_at in the future — always active now,
            // regardless of whether this reservation started a fresh window.
            $window['active'] = true;

            return $this->present($window, $now);
        });
    }

    /**
     * Rolls back $count previously reserved in the same window (identified by
     * $reservedResetAt, as returned by reserve()). A no-op once that window
     * has rolled over — a fresh window already reads as 0 used, and touching
     * a NEW window here would incorrectly refund an unrelated later request.
     * When the rollback brings `used` all the way back to 0, the window is
     * forgotten entirely rather than left stored at 0/limit, so a request
     * that failed outright never leaves a partially-elapsed window behind for
     * the next (successful) attempt to inherit.
     */
    public function release(int $userId, int $count, int $reservedResetAt): void
    {
        if ($count <= 0) {
            return;
        }

        Cache::lock($this->lockKey($userId), 10)->block(5, function () use ($userId, $count, $reservedResetAt) {
            $now = now()->getTimestamp();
            $raw = Cache::get($this->key($userId));
            if (! is_array($raw)) {
                return;
            }

            $used = max(0, (int) ($raw['used'] ?? 0) - $count);
            if ($used === 0 || $now >= (int) ($raw['reset_at'] ?? 0)) {
                Cache::forget($this->key($userId));

                return;
            }

            $this->store($userId, $used, (int) $raw['reset_at'], $now);
        });
    }

    /**
     * Starts a fresh 60-second cooldown window starting from NOW (the moment
     * generation actually completed and questions are ready for the user),
     * rather than ticking down while the slow AI call was in flight.
     *
     * @return array{limit: int, used: int, remaining: int, reset_in_seconds: int, reset_at: int}
     */
    public function startCooldown(int $userId, int $reservedResetAt): array
    {
        return Cache::lock($this->lockKey($userId), 10)->block(5, function () use ($userId, $reservedResetAt) {
            $now = now()->getTimestamp();
            $raw = Cache::get($this->key($userId));

            if (! is_array($raw)) {
                return $this->present($this->activeOrFreshWindow($userId, $now), $now);
            }

            $used = (int) ($raw['used'] ?? 0);
            if ($used <= 0) {
                Cache::forget($this->key($userId));

                return $this->present(['used' => 0, 'reset_at' => $now + $this->windowSeconds(), 'active' => false], $now);
            }

            $newResetAt = $now + $this->windowSeconds();
            $this->store($userId, $used, $newResetAt, $now);

            return $this->present(['used' => $used, 'reset_at' => $newResetAt, 'active' => true], $now);
        });
    }

    /** @return array{used: int, reset_at: int, active: bool} */
    private function activeOrFreshWindow(int $userId, int $now): array
    {
        $raw = Cache::get($this->key($userId));
        if (is_array($raw) && $now < (int) ($raw['reset_at'] ?? 0)) {
            return ['used' => (int) $raw['used'], 'reset_at' => (int) $raw['reset_at'], 'active' => true];
        }

        return ['used' => 0, 'reset_at' => $now + $this->windowSeconds(), 'active' => false];
    }

    private function store(int $userId, int $used, int $resetAt, int $now): void
    {
        Cache::put($this->key($userId), ['used' => $used, 'reset_at' => $resetAt], max(1, $resetAt - $now));
    }

    /** @param array{used: int, reset_at: int, active?: bool} $window */
    private function present(array $window, int $now): array
    {
        // status()/activeOrFreshWindow() always set 'active' explicitly;
        // default true only covers a caller with no opinion.
        $active = $window['active'] ?? true;

        return [
            'limit' => $this->limit(),
            'used' => $window['used'],
            'remaining' => max(0, $this->limit() - $window['used']),
            'reset_in_seconds' => $active ? max(0, $window['reset_at'] - $now) : 0,
            'reset_at' => $active ? $window['reset_at'] : null,
        ];
    }

    private function key(int $userId): string
    {
        return "ai-question-generation-quota:{$userId}";
    }

    private function lockKey(int $userId): string
    {
        return "ai-question-generation-quota-lock:{$userId}";
    }
}
