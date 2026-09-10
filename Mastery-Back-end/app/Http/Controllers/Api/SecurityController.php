<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\SimplePdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SecurityController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $privileged = User::role([
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::ADMINISTRATOR->value,
        ])->get();

        $firstEvent = AuditEvent::query()->min('occurred_at');
        $lastEvent = AuditEvent::query()->max('occurred_at');

        return $this->success([
            'privileged_users' => $privileged->count(),
            'mfa_enrolled' => $privileged->whereNotNull('mfa_confirmed_at')->count(),
            'authentication_events_24h' => AuditEvent::where('event_type', 'authentication')->where('occurred_at', '>=', now()->subDay())->count(),
            'denied_events_24h' => AuditEvent::where('event_type', 'authorization_denied')->where('occurred_at', '>=', now()->subDay())->count(),
            'administrative_actions_24h' => AuditEvent::where('event_type', 'administrative_action')->where('occurred_at', '>=', now()->subDay())->count(),
            'failed_events_24h' => AuditEvent::whereIn('outcome', ['failed', 'blocked', 'expired', 'inactive'])->where('occurred_at', '>=', now()->subDay())->count(),
            'audit_min_date' => $firstEvent ? date('Y-m-d', strtotime((string) $firstEvent)) : null,
            'audit_max_date' => $lastEvent ? date('Y-m-d', strtotime((string) $lastEvent)) : null,
        ], 'Security overview retrieved successfully');
    }

    public function audit(Request $request): JsonResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $this->validatedAuditFilters($request);
        $events = $this->auditQuery($validated)->paginate((int) ($validated['per_page'] ?? 25));

        return $this->success([
            'items' => $events->getCollection()->map(fn (AuditEvent $event) => $this->eventData($event))->values(),
            'meta' => [
                'current_page' => $events->currentPage(),
                'last_page' => $events->lastPage(),
                'per_page' => $events->perPage(),
                'total' => $events->total(),
            ],
        ], 'Audit events retrieved successfully');
    }

    public function export(Request $request): Response|StreamedResponse
    {
        $this->authorizeSystemAdmin($request);
        $validated = $this->validatedAuditFilters($request);
        $stamp = now()->format('Y-m-d-His');

        if (strtolower((string) $request->query('format', 'pdf')) === 'csv') {
            return $this->auditCsv($validated, "mastery-audit-{$stamp}.csv");
        }

        return $this->auditPdf($validated, "mastery-audit-{$stamp}.pdf");
    }

    private function auditCsv(array $filters, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($filters): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['Timestamp', 'User', 'Event type', 'Attempted action', 'Source IP', 'Outcome', 'Details']);

            foreach ($this->auditQuery($filters)->cursor() as $event) {
                $metadata = $event->metadata ?? [];
                fputcsv($output, [
                    $event->occurred_at?->toISOString(),
                    $event->user?->email ?? ($metadata['email'] ?? 'Unknown'),
                    $event->event_type,
                    $event->action,
                    $event->source_ip,
                    $event->outcome,
                    json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            }

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function auditPdf(array $filters, string $filename): Response
    {
        $pdf = (new SimplePdf)
            ->line('MASTERY  -  SECURITY & AUDIT EXPORT')
            ->line('Generated: '.now()->toDayDateTimeString())
            ->line($this->filterSummary($filters))
            ->rule();

        $count = 0;

        foreach ($this->auditQuery($filters)->cursor() as $event) {
            $count++;
            $metadata = $event->metadata ?? [];

            $pdf->line()
                ->line("#{$count}   ".($event->occurred_at?->toDateTimeString() ?? '-'))
                ->line('   User      : '.($event->user?->email ?? ($metadata['email'] ?? 'Unknown')))
                ->line('   Event     : '.$event->event_type.'   ('.$event->outcome.')')
                ->line('   Action    : '.$event->action)
                ->line('   Source IP : '.($event->source_ip ?? '-'));

            if ($metadata !== []) {
                $pdf->line('   Details   : '.json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }

        $pdf->line()->rule()->line(
            $count === 0
                ? 'No audit events match the selected filters.'
                : "Total: {$count} event(s)."
        );

        return response($pdf->render(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function filterSummary(array $filters): string
    {
        $parts = [];

        foreach (['date', 'from', 'to', 'email', 'search', 'action', 'event_type', 'outcome'] as $key) {
            if (filled($filters[$key] ?? null)) {
                $parts[] = "{$key}={$filters[$key]}";
            }
        }

        return 'Filters: '.($parts === [] ? 'none' : implode('   ', $parts));
    }

    private function validatedAuditFilters(Request $request): array
    {
        return $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'email' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:120'],
            'action' => ['nullable', 'string', 'max:80'],
            'event_type' => ['nullable', 'string', 'max:80'],
            'outcome' => ['nullable', 'string', 'max:80'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    private function auditQuery(array $filters)
    {
        return AuditEvent::query()->with('user:id,name,email')
            ->when(filled($filters['date'] ?? null), fn ($query) => $query->whereDate('occurred_at', $filters['date']))
            ->when(filled($filters['from'] ?? null), fn ($query) => $query->whereDate('occurred_at', '>=', $filters['from']))
            ->when(filled($filters['to'] ?? null), fn ($query) => $query->whereDate('occurred_at', '<=', $filters['to']))
            ->when(filled($filters['email'] ?? null), function ($query) use ($filters) {
                $email = '%'.$filters['email'].'%';
                $query->where(function ($auditQuery) use ($email) {
                    $auditQuery->whereHas('user', fn ($userQuery) => $userQuery->where('email', 'like', $email))
                        ->orWhere('metadata->email', 'like', $email);
                });
            })
            ->when(filled($filters['search'] ?? null), function ($query) use ($filters) {
                $term = '%'.$filters['search'].'%';
                $query->where(function ($auditQuery) use ($term) {
                    $auditQuery->whereHas('user', function ($userQuery) use ($term) {
                        $userQuery->where('name', 'like', $term)->orWhere('email', 'like', $term);
                    })->orWhere('metadata->email', 'like', $term);
                });
            })
            ->when(filled($filters['action'] ?? null), fn ($query) => $query->where('action', $filters['action']))
            ->when(filled($filters['event_type'] ?? null), fn ($query) => $query->where('event_type', $filters['event_type']))
            ->when(filled($filters['outcome'] ?? null), fn ($query) => $query->where('outcome', $filters['outcome']))
            ->latest('occurred_at');
    }

    private function eventData(AuditEvent $event): array
    {
        return [
            'id' => $event->id,
            'timestamp' => $event->occurred_at?->toISOString(),
            'user' => $event->user ? ['id' => $event->user->id, 'name' => $event->user->name, 'email' => $event->user->email] : null,
            'event_type' => $event->event_type,
            'action' => $event->action,
            'source_address' => $event->source_ip,
            'outcome' => $event->outcome,
            'metadata' => $event->metadata,
        ];
    }

    private function authorizeSystemAdmin(Request $request): void
    {
        abort_unless($request->user()->hasRole(RoleEnum::ADMINISTRATOR->value), 403);
    }
}
