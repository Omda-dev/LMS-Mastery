<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->success(
            UserResource::make($request->user()->load(['roles', 'academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group'])),
            'Profile retrieved successfully'
        );
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', 'regex:/^[A-Z][A-Za-z]*(?: [A-Z][A-Za-z]*)*$/'],
            'country_code' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9]\d{0,3}$/'],
            'phone_number' => ['sometimes', 'nullable', 'string', 'regex:/^\d{6,15}$/'],
            'location' => ['sometimes', 'nullable', 'string', 'max:100'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'avatar_url' => ['sometimes', 'nullable', 'string', 'max:3145728'],
        ]);

        $user = $request->user();
        $user->update($validated);

        if (array_key_exists('name', $validated) && $user->hasRole(RoleEnum::STUDENT->value)) {
            $user->resolveStudentProfile()->update(['full_name' => $validated['name']]);
        }

        return $this->success(
            UserResource::make($user->fresh()->load(['roles', 'academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group'])),
            'Profile updated successfully'
        );
    }
}
