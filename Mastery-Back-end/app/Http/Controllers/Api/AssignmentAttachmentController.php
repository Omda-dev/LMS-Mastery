<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoleEnum;
use App\Models\AssignmentAttachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AssignmentAttachmentController extends Controller
{
    public function download(Request $request, AssignmentAttachment $attachment)
    {
        $assignment = $attachment->assignment;
        abort_unless($assignment, 404);

        if ($request->user()->hasRole(RoleEnum::STUDENT->value)) {
            $student = $request->user()->resolveStudentProfile();
            abort_unless($student->canAccessAssignment($assignment), 403);
        } else {
            abort_unless(
                (string) $assignment->created_by === (string) $request->user()->id
                || $request->user()->hasAnyRole([
                    RoleEnum::ACADEMIC_ADMINISTRATOR->value,
                    RoleEnum::SYSTEM_ADMINISTRATOR->value,
                ]),
                403
            );
        }

        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404);

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name);
    }
}
