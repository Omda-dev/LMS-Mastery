<?php

namespace App\Http\Controllers\Api\Student;

use App\Models\Student;
use Illuminate\Http\Request;

trait ResolvesStudentProfile
{
    protected function studentFor(Request $request): Student
    {
        return $request->user()->resolveStudentProfile();
    }
}
