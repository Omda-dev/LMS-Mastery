<?php

namespace App\Services\Security;

use App\Models\AuthSession;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Str;

class RefreshTokenService
{
    public const REFRESH_TOKEN_DAYS = 7;
    public const ACCESS_TOKEN_MINUTES = 15;

    /**
     * @return array{raw_token: string, session: AuthSession}
     */
    public function createSession(
        User $user,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $familyId = null,
    ): array {
        $rawToken = Str::random(64);
        $tokenHash = hash('sha256', $rawToken);
        $family = $familyId ?? (string) Str::uuid();

        $session = AuthSession::query()->create([
            'user_id' => $user->id,
            'token_hash' => $tokenHash,
            'family_id' => $family,
            'expires_at' => now()->addDays(self::REFRESH_TOKEN_DAYS),
            'ip_address' => $ip,
            'user_agent' => $userAgent ? Str::limit($userAgent, 500) : null,
        ]);

        return [
            'raw_token' => $rawToken,
            'session' => $session,
        ];
    }

    /**
     * @return array{user: User, access_token: string, refresh_token: string, expires_in: int}
     *
     * @throws AuthenticationException
     */
    public function refresh(
        string $rawToken,
        ?string $ip = null,
        ?string $userAgent = null,
    ): array {
        if (trim($rawToken) === '') {
            throw new AuthenticationException('Refresh token is required.');
        }

        $tokenHash = hash('sha256', $rawToken);
        $session = AuthSession::query()->where('token_hash', $tokenHash)->first();

        if (! $session) {
            throw new AuthenticationException('Invalid refresh token.');
        }

        // Replay detection: If an already revoked token is used, revoke the entire family
        if ($session->revoked_at !== null) {
            if ($session->family_id) {
                AuthSession::query()
                    ->where('family_id', $session->family_id)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);
            }

            throw new AuthenticationException('Refresh token has already been revoked.');
        }

        if ($session->expires_at->isPast()) {
            $session->update(['revoked_at' => now()]);
            throw new AuthenticationException('Refresh token has expired.');
        }

        $user = $session->user;
        if (! $user || ! $user->isActive()) {
            $session->update(['revoked_at' => now()]);
            throw new AuthenticationException('Account is inactive or does not exist.');
        }

        // Rotate token: revoke old token and issue new pair in same family
        $session->update([
            'revoked_at' => now(),
            'last_used_at' => now(),
        ]);

        $newSession = $this->createSession($user, $ip, $userAgent, $session->family_id);
        $accessToken = $user->createToken('auth_token', ['*'], now()->addMinutes(self::ACCESS_TOKEN_MINUTES))->plainTextToken;

        return [
            'user' => $user,
            'access_token' => $accessToken,
            'refresh_token' => $newSession['raw_token'],
            'expires_in' => self::ACCESS_TOKEN_MINUTES * 60,
        ];
    }

    public function revoke(string $rawToken): void
    {
        if (trim($rawToken) === '') {
            return;
        }

        $tokenHash = hash('sha256', $rawToken);
        AuthSession::query()
            ->where('token_hash', $tokenHash)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    public function revokeAllForUser(User $user): void
    {
        AuthSession::query()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }
}
