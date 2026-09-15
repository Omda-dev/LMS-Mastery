<?php

namespace App\Http\Requests\Api\Student;

use Illuminate\Foundation\Http\FormRequest;

class StoreAttemptViolationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Only `type` is ever accepted from the client. `violation_count`,
     * `timestamp`/`occurred_at`, and any student/attempt identifier the
     * client might send are deliberately absent from these rules — they are
     * never read via validated() and therefore can never influence the
     * server-derived count or the server-set occurred_at (AuditService::
     * record() always calls now() itself; see AttemptController::violations()).
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:tab_hidden,fullscreen_exit,window_blur,navigation_attempt'],
        ];
    }
}
