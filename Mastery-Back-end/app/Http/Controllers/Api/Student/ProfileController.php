<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Student\UpdateProfileRequest;
use App\Http\Resources\StudentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    use ResolvesStudentProfile;

    public function show(Request $request): JsonResponse
    {
        $student = $this->studentFor($request);

        return $this->success(
            StudentResource::make($student->load('user')),
            'Profile retrieved successfully'
        );
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $student = $this->studentFor($request);

        $student->update($request->validated());

        return $this->success(
            StudentResource::make($student->fresh()->load('user')),
            'Profile updated successfully'
        );
    }
}
