<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Services\Security\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PlatformSettingController extends Controller
{
    private const BOOLEAN_SETTINGS = [
        'self_registration',
        'notifications_enabled',
        'crm_connected',
        'ai_enabled',
    ];

    public function index(): JsonResponse
    {
        return $this->success(['items' => PlatformSetting::query()->orderBy('key')->get()]);
    }

    public function update(Request $request, AuditService $audit): JsonResponse
    {
        $validated = $request->validate([
            'settings' => ['required', 'array'],
            'settings.*.key' => ['required', 'string'],
            'settings.*.value' => ['required'],
        ]);

        $changes = [];
        foreach ($validated['settings'] as $setting) {
            $record = PlatformSetting::query()->findOrFail($setting['key']);
            $nextValue = $this->validatedValue($record->key, $setting['value']);

            if ($record->value === $nextValue) {
                continue;
            }

            $changes[] = [
                'key' => $record->key,
                'previous' => $record->value,
                'next' => $nextValue,
            ];
            $record->update(['value' => $nextValue]);
        }

        if ($changes !== []) {
            $audit->record($request, 'administrative_action', 'platform_settings_updated', 'success', $request->user(), [
                'changes' => $changes,
            ]);
        }

        return $this->index();
    }

    private function validatedValue(string $key, mixed $value): bool|int
    {
        if (in_array($key, self::BOOLEAN_SETTINGS, true)) {
            if (! is_bool($value) && ! in_array($value, [0, 1, '0', '1'], true)) {
                throw ValidationException::withMessages(['settings' => ["{$key} must be enabled or disabled."]]);
            }

            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        if ($key === 'login_lock_minutes') {
            $minutes = filter_var($value, FILTER_VALIDATE_INT);
            if ($minutes === false || $minutes < 1 || $minutes > 60) {
                throw ValidationException::withMessages(['settings' => ['Login lock duration must be between 1 and 60 minutes.']]);
            }

            return $minutes;
        }

        throw ValidationException::withMessages(['settings' => ["{$key} is not a configurable platform setting."]]);
    }
}
