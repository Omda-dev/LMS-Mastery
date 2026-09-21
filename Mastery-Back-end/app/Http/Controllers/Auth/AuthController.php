<?php

namespace App\Http\Controllers\Auth;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\MfaChallenge;
use App\Models\User;
use App\Notifications\AccountLockedNotification;
use App\Services\PlatformSettings;
use App\Services\Security\AuditService;
use App\Services\Security\RefreshTokenService;
use App\Services\Security\TotpService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public const LOGIN_MAX_ATTEMPTS = 5;
    public const DEFAULT_LOCK_MINUTES = 15;

    public function register(RegisterRequest $request, PlatformSettings $settings, RefreshTokenService $refreshTokenService): JsonResponse
    {
        if (! $settings->enabled('self_registration')) {
            return $this->error('Student self-registration is currently disabled.', 403);
        }
        $validated = $request->validated();

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'country_code' => $validated['country_code'] ?? null,
            'phone_number' => $validated['phone_number'] ?? null,
            'password' => $validated['password'],
        ]);

        $user->assignDefaultRole();
        $user->refresh();

        // SPA cookie auth: log user in via web guard instead of issuing a token
        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $payload = $this->authUserPayload($user, $request->ip(), $request->userAgent(), $refreshTokenService);

        return response()->json([
            'message' => 'Registration successful',
            ...$payload,
        ]);
    }

    public function login(
        Request $request,
        AuditService $audit,
        TotpService $totp,
        PlatformSettings $settings,
        RefreshTokenService $refreshTokenService,
    ): JsonResponse {
        $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = $request->string('email')->lower()->value();
        $throttleKey = $this->loginThrottleKey($request, $email);
        $lockSeconds = $settings->integer('login_lock_minutes', self::DEFAULT_LOCK_MINUTES, 1, 60) * 60;
        $user = User::query()->where('email', $email)->first();

        if (RateLimiter::tooManyAttempts($throttleKey, self::LOGIN_MAX_ATTEMPTS)) {
            return $this->lockedLoginResponse($request, $audit, $user, $email, $throttleKey, $lockSeconds, false);
        }

        if (! $user || ! Hash::check($request->string('password')->value(), $user->password)) {
            RateLimiter::hit($throttleKey, $lockSeconds);
            $attempts = RateLimiter::attempts($throttleKey);
            $remainingAttempts = max(0, self::LOGIN_MAX_ATTEMPTS - $attempts);

            $audit->record($request, 'authentication', 'password_login', 'failed', $user, [
                'email' => $email,
                'attempt' => $attempts,
                'remaining_attempts' => $remainingAttempts,
            ]);

            if ($remainingAttempts === 0) {
                return $this->lockedLoginResponse($request, $audit, $user, $email, $throttleKey, $lockSeconds, true);
            }

            return response()->json([
                'message' => 'Invalid credentials.',
                'errors' => ['email' => ['Invalid credentials.']],
                'remaining_attempts' => $remainingAttempts,
            ], 401);
        }

        RateLimiter::clear($throttleKey);

        $this->forgetWebSession($request);

        if (! $user->isActive()) {
            $audit->record($request, 'authentication', 'password_login', 'inactive', $user);

            return response()->json([
                'success' => false,
                'message' => 'This account is inactive.',
                'data' => null,
            ], 403);
        }

        if ($this->requiresMfa($user)) {
            $demoMode = (bool) config('mastery.mfa_demo');
            $setupRequired = ! $demoMode && (! $user->mfa_secret || ! $user->mfa_confirmed_at);
            if (! $demoMode && ! $user->mfa_secret) {
                $user->forceFill(['mfa_secret' => $totp->generateSecret()])->save();
            }

            $challenge = MfaChallenge::create([
                'user_id' => $user->id,
                'expires_at' => now()->addMinutes(5),
            ]);
            $audit->record($request, 'authentication', 'password_login', 'mfa_required', $user);

            return response()->json([
                'message' => 'Multi-factor authentication is required.',
                'mfa_required' => true,
                'challenge_id' => $challenge->id,
                'setup_required' => $setupRequired,
                'secret' => $setupRequired ? $user->mfa_secret : null,
                'otpauth_url' => $setupRequired ? $totp->uri($user->mfa_secret, $user->email) : null,
                'demo_mode' => $demoMode,
                'demo_code' => $demoMode ? config('mastery.mfa_demo_code') : null,
            ], 202);
        }

        // SPA cookie auth: establish web session instead of issuing a bearer token
        Auth::guard('web')->login($user, $request->boolean('remember'));
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $user->forceFill(['last_login_at' => now()])->save();
        $audit->record($request, 'authentication', 'login', 'success', $user);

        return response()->json([
            'message' => 'Login successful',
            ...$this->authUserPayload($user, $request->ip(), $request->userAgent(), $refreshTokenService),
        ]);
    }

    public function refresh(Request $request, RefreshTokenService $refreshTokenService, AuditService $audit): JsonResponse
    {
        $rawToken = $request->input('refresh_token')
            ?? $request->header('X-Refresh-Token')
            ?? $request->cookie('refresh_token');

        if (! is_string($rawToken) || trim($rawToken) === '') {
            return response()->json([
                'message' => 'Refresh token is required.',
            ], 401);
        }

        try {
            $result = $refreshTokenService->refresh(trim($rawToken), $request->ip(), $request->userAgent());
            $user = $result['user'];
            $audit->record($request, 'authentication', 'token_refresh', 'success', $user);

            return response()->json([
                'message' => 'Token refreshed successfully',
                'token' => $result['access_token'],
                'access_token' => $result['access_token'],
                'refresh_token' => $result['refresh_token'],
                'token_type' => 'Bearer',
                'expires_in' => $result['expires_in'],
                'user' => UserResource::make($user)->resolve(),
                'roles' => $user->getRoleNames()->values()->all(),
                'role' => $user->getPrimaryRoleName(),
            ]);
        } catch (AuthenticationException $e) {
            $audit->record($request, 'authentication', 'token_refresh', 'failed', null, [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => $e->getMessage(),
            ], 401);
        }
    }

    public function verifyMfa(Request $request, AuditService $audit, TotpService $totp, RefreshTokenService $refreshTokenService): JsonResponse
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'code' => ['required', 'digits:6'],
        ]);

        $challenge = MfaChallenge::query()->with('user')->find($validated['challenge_id']);
        if (! $challenge || $challenge->consumed_at || $challenge->expires_at->isPast()) {
            $audit->record($request, 'authentication', 'mfa_challenge', 'expired');
            throw ValidationException::withMessages(['code' => ['The MFA challenge is invalid or expired.']]);
        }

        $user = $challenge->user;
        $validCode = config('mastery.mfa_demo')
            ? hash_equals((string) config('mastery.mfa_demo_code'), $validated['code'])
            : $totp->verify((string) $user->mfa_secret, $validated['code']);

        if (! $validCode) {
            $audit->record($request, 'authentication', 'mfa_challenge', 'failed', $user);
            throw ValidationException::withMessages(['code' => ['The time-based code is invalid.']]);
        }

        $challenge->update(['consumed_at' => now()]);
        if (! $user->mfa_confirmed_at) {
            $user->update(['mfa_confirmed_at' => now()]);
        }

        // SPA cookie auth: establish web session after successful MFA
        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $user->forceFill(['last_login_at' => now()])->save();
        $audit->record($request, 'authentication', 'mfa_challenge', 'success', $user);

        return response()->json([
            'message' => 'MFA verification successful',
            ...$this->authUserPayload($user, $request->ip(), $request->userAgent(), $refreshTokenService),
        ]);
    }

    public function logout(Request $request, AuditService $audit, RefreshTokenService $refreshTokenService): JsonResponse
    {
        $audit->record($request, 'authentication', 'logout', 'success', $request->user());

        $user = $request->user();
        if ($user) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }

            $rawRefreshToken = $request->input('refresh_token') ?? $request->header('X-Refresh-Token');
            if (is_string($rawRefreshToken) && trim($rawRefreshToken) !== '') {
                $refreshTokenService->revoke(trim($rawRefreshToken));
            } else {
                $refreshTokenService->revokeAllForUser($user);
            }
        }

        Auth::guard('web')->logout();
        Auth::guard('sanctum')->forgetUser();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'message' => 'Logout successful',
        ]);
    }

    public function me(Request $request, RefreshTokenService $refreshTokenService): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'message' => 'User retrieved successfully',
            ...$this->authUserPayload($user, $request->ip(), $request->userAgent(), $refreshTokenService),
            'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
        ]);
    }

    public function permissions(Request $request): JsonResponse
    {
        return response()->json([
            'permissions' => $request->user()->getAllPermissions()->pluck('name')->values()->all(),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email:rfc,dns'],
        ]);

        $status = Password::sendResetLink(
            $request->only('email')
        );

        if ($status !== Password::RESET_LINK_SENT) {
            return response()->json([
                'message' => __($status),
            ], 400);
        }

        return response()->json([
            'message' => __($status),
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email:rfc,dns'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) use ($request) {
                $user->forceFill([
                    'password' => $request->string('password')->value(),
                    'remember_token' => Str::random(60),
                ])->save();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'Invalid or expired reset token.',
            ], 400);
        }

        return response()->json([
            'message' => __($status),
        ]);
    }

    private function authUserPayload(
        User $user,
        ?string $ip = null,
        ?string $userAgent = null,
        ?RefreshTokenService $refreshTokenService = null,
    ): array {
        $user->loadMissing('roles');

        $refreshTokenService = $refreshTokenService ?? app(RefreshTokenService::class);
        $refreshSession = $refreshTokenService->createSession($user, $ip, $userAgent);
        $token = $user->createToken('auth_token', ['user'], now()->addMinutes(RefreshTokenService::ACCESS_TOKEN_MINUTES))->plainTextToken;

        return [
            'token' => $token,
            'access_token' => $token,
            'refresh_token' => $refreshSession['raw_token'],
            'token_type' => 'Bearer',
            'expires_in' => RefreshTokenService::ACCESS_TOKEN_MINUTES * 60,
            'user' => UserResource::make($user)->resolve(),
            'roles' => $user->getRoleNames()->values()->all(),
            'role' => $user->getPrimaryRoleName(),
        ];
    }

    private function forgetWebSession(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        auth()->guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private function requiresMfa(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::ADMINISTRATOR->value,
        ]);
    }

    private function loginThrottleKey(Request $request, string $email): string
    {
        return 'login:'.hash('sha256', $email);
    }

    private function lockedLoginResponse(
        Request $request,
        AuditService $audit,
        ?User $user,
        string $email,
        string $throttleKey,
        int $lockSeconds,
        bool $shouldNotify = true,
    ): JsonResponse {
        $retryAfter = max(1, RateLimiter::availableIn($throttleKey));

        $audit->record($request, 'authentication', 'password_login', 'blocked', $user, [
            'email' => $email,
            'retry_after' => $retryAfter,
            'remaining_attempts' => 0,
        ]);

        if ($shouldNotify && $user) {
            try {
                $lockedUntil = now()->addSeconds($retryAfter);
                $user->notify(new AccountLockedNotification($user->email, now(), $lockedUntil));
            } catch (\Throwable $e) {
                Log::error('Failed to dispatch account lockout notification: '.$e->getMessage(), [
                    'user_id' => $user->id,
                    'email' => $user->email,
                ]);
            }
        }

        return response()->json([
            'message' => 'Too many failed login attempts. Try again in '.max(1, (int) ceil($lockSeconds / 60)).' minutes.',
            'code' => 'login_locked',
            'retry_after' => $retryAfter,
            'remaining_attempts' => 0,
        ], 429)->header('Retry-After', (string) $retryAfter);
    }
}
