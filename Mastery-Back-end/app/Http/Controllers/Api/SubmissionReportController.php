<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\Submission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SubmissionReportController extends Controller
{
    public function download(Request $request, Submission $submission)
    {
        abort_unless($submission->report_path, 404);

        if ($request->user()->hasRole(RoleEnum::STUDENT->value)) {
            $student = $request->user()->resolveStudentProfile();
            abort_unless((string) $submission->student_id === (string) $student->id, 403);
        } else {
            $assignment = $submission->assignment;
            abort_unless(
                $assignment
                && (
                    (string) $assignment->created_by === (string) $request->user()->id
                    || $request->user()->hasAnyRole([
                        RoleEnum::ACADEMIC_ADMINISTRATOR->value,
                        RoleEnum::SYSTEM_ADMINISTRATOR->value,
                    ])
                ),
                403
            );
        }

        abort_unless(Storage::disk($submission->report_disk)->exists($submission->report_path), 404);

        return Storage::disk($submission->report_disk)->download($submission->report_path, $submission->report_original_name);
    }
}
