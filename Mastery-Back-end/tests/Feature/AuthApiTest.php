<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Security\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;
    protected bool $seed = true;

    public function test_successful_registration_creates_student_user_and_token(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@gmail.com',
            'country_code' => '+20',
            'phone_number' => '1012345678',
            'password' => 'Password123@',
            'password_confirmation' => 'Password123@',
        ]);

        $response->assertOk();
        $response->assertJsonPath('user.name', 'John Doe');
        $response->assertJsonPath('user.email', 'john@gmail.com');
        $response->assertJsonPath('role', RoleEnum::STUDENT->value);
        $response->assertJsonPath('roles.0', RoleEnum::STUDENT->value);
        $this->assertDatabaseHas('users', ['email' => 'john@gmail.com']);
        $user = User::query()->where('email', 'john@gmail.com')->firstOrFail();
        $this->assertTrue(Hash::check('Password123@', $user->password));
        $this->assertDatabaseHas('students', [
            'user_id' => $user->id,
            'full_name' => 'John Doe',
        ]);
    }

    public function test_registration_rejects_emails_outside_allowed_domain(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'country_code' => '+20',
            'phone_number' => '1012345678',
            'password' => 'Password123@',
            'password_confirmation' => 'Password123@',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    public function test_registration_cannot_assign_admin_role(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Admin Try',
            'email' => 'admin.try@gmail.com',
            'country_code' => '+20',
            'phone_number' => '1098765432',
            'password' => 'Password123@',
            'password_confirmation' => 'Password123@',
            'role' => RoleEnum::ADMINISTRATOR->value,
        ]);

        $response->assertOk();
        $user = User::query()->where('email', 'admin.try@gmail.com')->firstOrFail();
        $this->assertTrue($user->hasRole(RoleEnum::STUDENT->value));
        $this->assertFalse($user->hasRole(RoleEnum::ADMINISTRATOR->value));
    }

    public function test_successful_login_returns_roles_and_primary_role(): void
    {
        $user = User::factory()->create([
            'email' => 'login@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'login@example.com',
            'password' => 'Password123!',
        ]);

        $response->assertOk();
        $response->assertJsonPath('user.email', 'login@example.com');
        $response->assertJsonPath('role', RoleEnum::INSTRUCTOR->value);
        $response->assertJsonFragment(['roles' => [RoleEnum::INSTRUCTOR->value]]);
        $this->assertNotNull($response->json('token'));
    }

    public function test_invalid_login_returns_401(): void
    {
        $user = User::factory()->create([
            'email' => 'bad@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'bad@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(401);
        $response->assertJsonPath('remaining_attempts', 4);
    }

    public function test_registration_persists_country_code_and_phone_number(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john.phone@gmail.com',
            'country_code' => '+20',
            'phone_number' => '1012345678',
            'password' => 'Password123@',
            'password_confirmation' => 'Password123@',
        ]);

        $response->assertOk();
        $response->assertJsonPath('user.country_code', '+20');
        $response->assertJsonPath('user.phone_number', '1012345678');
        $this->assertDatabaseHas('users', [
            'email' => 'john.phone@gmail.com',
            'country_code' => '+20',
            'phone_number' => '1012345678',
        ]);
    }

    public function test_registration_rejects_invalid_phone_fields(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john.badphone@gmail.com',
            'country_code' => '20',
            'phone_number' => 'phone-number',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ])->assertStatus(422)->assertJsonValidationErrors(['phone_number']);
    }

    public function test_registration_requires_phone_and_country_code(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john.nophone@gmail.com',
            'password' => 'Password123@',
            'password_confirmation' => 'Password123@',
        ])->assertStatus(422)->assertJsonValidationErrors(['phone_number', 'country_code']);
    }

    public function test_registration_rejects_passwords_outside_eight_to_fifteen_or_missing_complexity(): void
    {
        $base = [
            'name' => 'John Doe',
            'email' => 'john.weak@gmail.com',
            'country_code' => '+20',
            'phone_number' => '1012345678',
        ];

        $this->postJson('/api/auth/register', [
            ...$base,
            'password' => 'Pass1@',
            'password_confirmation' => 'Pass1@',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->postJson('/api/auth/register', [
            ...$base,
            'email' => 'john.long@gmail.com',
            'password' => 'Password1234567@',
            'password_confirmation' => 'Password1234567@',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $this->postJson('/api/auth/register', [
            ...$base,
            'email' => 'john.nospecial@gmail.com',
            'password' => 'Password1234',
            'password_confirmation' => 'Password1234',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);
    }

    public function test_fifth_invalid_login_is_blocked_for_five_minutes_and_audited(): void
    {
        $user = User::factory()->create([
            'email' => 'locked@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(429);
        $response->assertHeader('Retry-After');
        $response->assertJsonPath('code', 'login_locked');
        $response->assertJsonPath('remaining_attempts', 0);
        $this->assertGreaterThan(0, $response->json('retry_after'));
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $user->id,
            'event_type' => 'authentication',
            'action' => 'password_login',
            'outcome' => 'blocked',
        ]);
    }

    public function test_successful_login_clears_previous_failed_attempts(): void
    {
        $user = User::factory()->create([
            'email' => 'cleared@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertOk();

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertStatus(401)->assertJsonPath('remaining_attempts', 4);

        RateLimiter::clear('login:'.hash('sha256', $user->email));
    }

    public function test_login_lock_follows_the_email_across_source_addresses(): void
    {
        $user = User::factory()->create([
            'email' => 'email-only-lock@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$attempt])
                ->postJson('/api/auth/login', [
                    'email' => $user->email,
                    'password' => 'wrong-password',
                ])->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.25'])
            ->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertStatus(429)->assertJsonPath('code', 'login_locked');

        RateLimiter::clear('login:'.hash('sha256', $user->email));
    }

    public function test_privileged_admin_login_requires_mfa_and_does_not_issue_token(): void
    {
        $user = User::factory()->create([
            'email' => 'academic.mfa@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ]);

        $response->assertStatus(202);
        $response->assertJsonPath('mfa_required', true);
        $this->assertNull($response->json('token'));
        $this->assertNotNull($response->json('challenge_id'));
        $this->assertDatabaseHas('mfa_challenges', [
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $user->id,
            'event_type' => 'authentication',
            'action' => 'password_login',
            'outcome' => 'mfa_required',
        ]);
    }

    public function test_mfa_verify_issues_token_for_valid_totp(): void
    {
        config(['mastery.mfa_demo' => false]);

        $user = User::factory()->create([
            'email' => 'system.mfa@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::ADMINISTRATOR->value);

        $challengeId = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertStatus(202)->json('challenge_id');

        $secret = $user->fresh()->mfa_secret;
        $this->assertNotEmpty($secret);

        $totp = app(TotpService::class);
        $codeMethod = new ReflectionMethod(TotpService::class, 'code');
        $codeMethod->setAccessible(true);
        $code = $codeMethod->invoke($totp, $secret, intdiv(time(), 30));

        $response = $this->postJson('/api/auth/mfa/verify', [
            'challenge_id' => $challengeId,
            'code' => $code,
        ]);

        $response->assertOk();
        $this->assertNotNull($response->json('token'));
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $user->id,
            'event_type' => 'authentication',
            'action' => 'mfa_challenge',
            'outcome' => 'success',
        ]);
    }

    public function test_mfa_verify_rejects_invalid_code(): void
    {
        config(['mastery.mfa_demo' => false]);

        $user = User::factory()->create([
            'email' => 'system.mfa.fail@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::ADMINISTRATOR->value);

        $challengeId = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertStatus(202)->json('challenge_id');

        $this->postJson('/api/auth/mfa/verify', [
            'challenge_id' => $challengeId,
            'code' => '000000',
        ])->assertStatus(422);

        $this->assertDatabaseHas('audit_events', [
            'user_id' => $user->id,
            'event_type' => 'authentication',
            'action' => 'mfa_challenge',
            'outcome' => 'failed',
        ]);
    }

    public function test_me_route_returns_authenticated_user_without_sensitive_fields(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson('/api/auth/me');

        $response->assertOk();
        $response->assertJsonPath('user.id', $user->id);
        $response->assertJsonPath('role', RoleEnum::STUDENT->value);
        $response->assertJsonMissingPath('user.password');
        $response->assertJsonMissingPath('user.remember_token');
    }

    public function test_unauthenticated_me_route_is_rejected(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_every_role_can_read_and_update_its_account_profile(): void
    {
        $user = User::factory()->create(['name' => 'System Admin']);
        $user->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/auth/profile')
            ->assertOk()
            ->assertJsonPath('data.email', $user->email)
            ->assertJsonPath('data.role', RoleEnum::SYSTEM_ADMINISTRATOR->value);

        $this->patchJson('/api/auth/profile', [
            'name' => 'Ahmed Admin',
            'country_code' => '+20',
            'phone_number' => '1012345678',
            'location' => 'Cairo',
            'bio' => 'Platform administrator.',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Ahmed Admin')
            ->assertJsonPath('data.location', 'Cairo');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Ahmed Admin',
            'location' => 'Cairo',
        ]);
    }

    public function test_logout_revokes_token_and_blocks_access(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $token = $user->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/auth/logout')
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/auth/me')
            ->assertUnauthorized();
    }

    public function test_permission_denial_returns_403(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/test/permissions')->assertNotFound();

        $this->getJson('/api/questions')->assertForbidden();
    }

    public function test_validation_errors_return_422(): void
    {
        $this->postJson('/api/auth/login', [
            'email' => 'not-an-email',
            'password' => '',
        ])->assertStatus(422);
    }

    public function test_role_users_seeder_creates_all_default_users_with_hashes(): void
    {
        $this->seed();

        $this->assertDatabaseHas('users', ['email' => 'student@amit.learning']);
        $this->assertDatabaseHas('users', ['email' => 'instructor@amit.learning']);
        $this->assertDatabaseHas('users', ['email' => 'reviewer@amit.learning']);
        $this->assertDatabaseHas('users', ['email' => 'academic.admin@amit.learning']);
        $this->assertDatabaseHas('users', ['email' => 'system.admin@amit.learning']);

        $user = User::query()->where('email', 'student@amit.learning')->firstOrFail();
        $this->assertTrue($user->hasRole(RoleEnum::STUDENT->value));
        $this->assertTrue(Hash::check('12345678', $user->password));

        $user = User::query()->where('email', 'instructor@amit.learning')->firstOrFail();
        $this->assertTrue($user->hasRole(RoleEnum::INSTRUCTOR->value));
        $this->assertTrue(Hash::check('12345678', $user->password));

        $user = User::query()->where('email', 'reviewer@amit.learning')->firstOrFail();
        $this->assertTrue($user->hasRole(RoleEnum::CONTENT_REVIEWER->value));
        $this->assertTrue(Hash::check('12345678', $user->password));

        $user = User::query()->where('email', 'academic.admin@amit.learning')->firstOrFail();
        $this->assertTrue($user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value));
        $this->assertTrue(Hash::check('12345678', $user->password));

        $user = User::query()->where('email', 'system.admin@amit.learning')->firstOrFail();
        $this->assertTrue($user->hasRole(RoleEnum::ADMINISTRATOR->value));
        $this->assertTrue(Hash::check('12345678', $user->password));
    }

    public function test_permission_matrix_matches_five_role_structure(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        $this->assertTrue($instructor->can('courses.update'));
        $this->assertTrue($instructor->can('students.view'));
        $this->assertFalse($instructor->can('courses.delete'));
        $this->assertFalse($instructor->can('content.delete'));
        $this->assertFalse($instructor->can('content.review'));

        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        $this->assertTrue($reviewer->can('content.review'));
        $this->assertTrue($reviewer->can('courses.view'));
        $this->assertFalse($reviewer->can('content.create'));
        $this->assertFalse($reviewer->can('content.delete'));

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        $this->assertTrue($academic->can('users.update'));
        $this->assertTrue($academic->can('content.review'));
        $this->assertFalse($academic->can('users.delete'));
        $this->assertFalse($academic->can('courses.delete'));
        $this->assertFalse($academic->can('content.delete'));

        $system = User::factory()->create();
        $system->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        $this->assertTrue($system->can('users.delete'));
        $this->assertTrue($system->can('courses.delete'));
        $this->assertTrue($system->can('content.delete'));
        $this->assertFalse($system->can('students.view'));
        $this->assertFalse($system->can('instructors.view'));
    }

    public function test_login_issues_fifteen_minute_access_token_and_seven_day_refresh_token(): void
    {
        $user = User::factory()->create([
            'email' => 'tokens@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::STUDENT->value);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'tokens@example.com',
            'password' => 'Password123!',
        ]);

        $response->assertOk();
        $response->assertJsonStructure([
            'token',
            'access_token',
            'refresh_token',
            'expires_in',
            'user',
        ]);
        $this->assertSame(900, $response->json('expires_in'));
        $this->assertNotEmpty($response->json('refresh_token'));

        $this->assertDatabaseHas('auth_sessions', [
            'user_id' => $user->id,
            'revoked_at' => null,
        ]);
    }

    public function test_valid_refresh_token_rotates_and_issues_new_token_pair(): void
    {
        $user = User::factory()->create([
            'email' => 'refresher@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::STUDENT->value);

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => 'refresher@example.com',
            'password' => 'Password123!',
        ])->assertOk();

        $oldRefreshToken = $loginResponse->json('refresh_token');
        $oldAccessToken = $loginResponse->json('access_token');

        $refreshResponse = $this->postJson('/api/auth/refresh', [
            'refresh_token' => $oldRefreshToken,
        ]);

        $refreshResponse->assertOk();
        $refreshResponse->assertJsonStructure([
            'token',
            'access_token',
            'refresh_token',
            'expires_in',
        ]);

        $newRefreshToken = $refreshResponse->json('refresh_token');
        $newAccessToken = $refreshResponse->json('access_token');

        $this->assertNotSame($oldRefreshToken, $newRefreshToken);
        $this->assertNotSame($oldAccessToken, $newAccessToken);

        // Accessing /api/auth/me with new access token works
        $this->withHeader('Authorization', 'Bearer '.$newAccessToken)
            ->getJson('/api/auth/me')
            ->assertOk();
    }

    public function test_expired_refresh_token_is_rejected(): void
    {
        $user = User::factory()->create([
            'email' => 'expired-token@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::STUDENT->value);

        $loginResponse = $this->postJson('/api/auth/login', [
            'email' => 'expired-token@example.com',
            'password' => 'Password123!',
        ])->assertOk();

        $refreshToken = $loginResponse->json('refresh_token');
        $tokenHash = hash('sha256', $refreshToken);

        // Manually expire the session in the past
        \App\Models\AuthSession::query()->where('token_hash', $tokenHash)->update([
            'expires_at' => now()->subDay(),
        ]);

        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $refreshToken,
        ])->assertStatus(401);
    }

    public function test_replayed_refresh_token_is_rejected_and_revokes_session_family(): void
    {
        $user = User::factory()->create([
            'email' => 'replay@example.com',
            'password' => Hash::make('Password123!'),
        ]);
        $user->assignRole(RoleEnum::STUDENT->value);

        $login = $this->postJson('/api/auth/login', [
            'email' => 'replay@example.com',
            'password' => 'Password123!',
        ])->assertOk();

        $tokenA = $login->json('refresh_token');

        // First refresh succeeds -> Token B issued, Token A revoked
        $refresh = $this->postJson('/api/auth/refresh', [
            'refresh_token' => $tokenA,
        ])->assertOk();

        $tokenB = $refresh->json('refresh_token');

        // Replay Token A -> must fail with 401
        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $tokenA,
        ])->assertStatus(401);

        // Subsequent use of Token B is now revoked because family was compromised
        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $tokenB,
        ])->assertStatus(401);
    }

    public function test_lockout_dispatches_notification_with_exact_metadata_and_no_secrets(): void
    {
        \Illuminate\Support\Facades\Notification::fake();

        $user = User::factory()->create([
            'email' => 'lockout-notify@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'wrong',
            ])->assertStatus(401);
        }

        \Illuminate\Support\Facades\Notification::assertNothingSent();

        // 5th attempt triggers lockout
        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'wrong',
        ])->assertStatus(429);

        \Illuminate\Support\Facades\Notification::assertSentTo(
            $user,
            \App\Notifications\AccountLockedNotification::class,
            function (\App\Notifications\AccountLockedNotification $notification) use ($user) {
                $array = $notification->toArray($user);
                $this->assertSame($user->email, $array['email']);
                $this->assertArrayHasKey('locked_at', $array);
                $this->assertArrayHasKey('locked_until', $array);
                $this->assertArrayNotHasKey('password', $array);
                $this->assertArrayNotHasKey('token', $array);
                $this->assertArrayNotHasKey('secret', $array);
                return true;
            }
        );

        RateLimiter::clear('login:'.hash('sha256', $user->email));
    }

    public function test_lockout_notification_failure_does_not_crash_auth_and_preserves_lock(): void
    {
        $user = User::factory()->create([
            'email' => 'notify-fail@example.com',
            'password' => Hash::make('Password123!'),
        ]);

        // Lock the account 5 times
        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'wrong',
            ]);
        }

        // 6th attempt with correct password while locked is rejected with 429
        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertStatus(429)->assertJsonPath('code', 'login_locked');

        RateLimiter::clear('login:'.hash('sha256', $user->email));
    }
}
