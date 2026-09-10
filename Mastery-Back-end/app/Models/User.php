<?php

namespace App\Models;

use App\Enums\RoleEnum;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'country_code', 'phone_number', 'location', 'bio', 'avatar_url', 'status', 'mfa_secret', 'mfa_confirmed_at'])]
#[Hidden(['password', 'remember_token', 'mfa_secret'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasApiTokens, HasRoles, Notifiable;

    protected $guard_name = 'api';

    protected $fillable = [
        'name',
        'email',
        'password',
        'country_code',
        'phone_number',
        'location',
        'bio',
        'avatar_url',
        'status',
        'last_login_at',
        'mfa_secret',
        'mfa_confirmed_at',
        'notification_preferences',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret',
        // Non-authoritative compatibility columns read only by the external AI
        // Question Bank service (see migration 2026_09_10_000003). Hidden so they
        // can never leak into an API payload or be mistaken for the source of
        // truth — Spatie roles and academic scope assignments remain canonical.
        'full_name',
        'role',
        'diploma_id',
        'group_id',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'mfa_confirmed_at' => 'datetime',
        'mfa_secret' => 'encrypted',
        'password' => 'hashed',
        'notification_preferences' => 'array',
    ];

    public function getPrimaryRoleName(): ?string
    {
        $roles = $this->getRoleNames();

        if ($roles->isEmpty()) {
            return null;
        }

        return $roles->first();
    }

    public function assignDefaultRole(): void
    {
        foreach (RoleEnum::cases() as $role) {
            Role::findOrCreate($role->value, 'api');
        }

        if (! $this->hasAnyRole(RoleEnum::values())) {
            $this->assignRole(RoleEnum::defaultRole()->value);
        }

        if ($this->hasRole(RoleEnum::STUDENT->value)) {
            $this->ensureStudentProfile();
        }
    }

    public function ensureStudentProfile(): Student
    {
        $existing = $this->student()->first();
        if ($existing) {
            return $existing;
        }

        return $this->student()->create([
            'external_id' => 'user-'.$this->id,
            'full_name' => $this->name,
            'status' => 'active',
        ]);
    }

    public function resolveStudentProfile(): Student
    {
        return $this->student()->first() ?? $this->ensureStudentProfile();
    }

    public function isActive(): bool
    {
        return ($this->status ?? 'active') === 'active';
    }

    public function student(): HasOne
    {
        return $this->hasOne(Student::class);
    }

    public function instructorScopes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(InstructorScope::class, 'instructor_id');
    }

    public function academicScopeAssignment(): HasOne
    {
        return $this->hasOne(AcademicScopeAssignment::class);
    }

    public function academicScopeAssignments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(AcademicScopeAssignment::class);
    }

    public function scopeLatestFirst($query)
    {
        return $query->orderByDesc('created_at');
    }
}
