<?php

namespace App\Services\Security;

use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AuditService
{
    public function record(Request $request, string $eventType, string $action, string $outcome, ?User $user = null, array $metadata = []): AuditEvent
    {
        return AuditEvent::create([
            'user_id' => $user?->id,
            'event_type' => Str::limit($eventType, 40, ''),
            'action' => Str::limit($action, 80, ''),
            'source_ip' => $request->ip(),
            'outcome' => $outcome,
            'metadata' => $metadata ?: null,
            'occurred_at' => now(),
        ]);
    }
}
