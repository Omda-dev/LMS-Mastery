<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SystemHealthController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $checkedAt = now();
        $database = $this->check(fn () => DB::selectOne('select 1'), 'PostgreSQL connection is responding.');
        $storage = $this->check(fn () => $this->storageIsReachable(), 'Application storage is reachable.');
        $queue = $this->queueStatus();
        $ai = $this->aiStatus();
        $vector = $this->vectorStatus();
        $crm = (bool) (PlatformSetting::find('crm_connected')?->value ?? false);

        return $this->success(['items' => [
            $this->item('database', 'Mastery Database', $database['status'], $database['detail'], $checkedAt),
            $this->item('storage', 'Object Storage', $storage['status'], $storage['detail'], $checkedAt),
            $this->item('vector', 'Vector Index', $vector['status'], $vector['detail'], $checkedAt),
            $this->item('ai', 'AI Provider', $ai['status'], $ai['detail'], $checkedAt),
            $this->item('worker', 'Background Worker', $queue['status'], $queue['detail'], $checkedAt),
            $this->item('crm', 'Production CRM', $crm ? 'online' : 'disconnected', $crm ? 'Connected' : 'Intentionally isolated', $checkedAt),
        ], 'checked_at' => $checkedAt->toISOString()], 'System health retrieved successfully');
    }

    private function check(callable $callback, string $detail): array
    {
        try { $callback(); return ['status' => 'online', 'detail' => $detail]; }
        catch (Throwable $e) {
            report($e);
            return ['status' => 'unavailable', 'detail' => 'Service is unavailable. Check the server logs for details.'];
        }
    }

    private function storageIsReachable(): bool
    {
        $disk = Storage::disk(config('filesystems.default'));

        return method_exists($disk, 'directoryExists')
            ? $disk->directoryExists('')
            : $disk->exists('.');
    }

    private function vectorStatus(): array
    {
        if (! Schema::hasTable('material_chunks') || ! Schema::hasColumn('material_chunks', 'embedding')) {
            return ['status' => 'not_configured', 'detail' => 'Vector retrieval is not configured yet: no embedding column exists.'];
        }

        try {
            $extension = (bool) (DB::selectOne("select exists(select 1 from pg_extension where extname = 'vector') as installed")?->installed ?? false);
            if (! $extension) {
                return ['status' => 'unavailable', 'detail' => 'The PostgreSQL vector extension is not installed.'];
            }

            $indexed = (bool) (DB::selectOne("select exists(select 1 from pg_indexes where schemaname = current_schema() and tablename = 'material_chunks' and indexdef ilike '%embedding%') as indexed")?->indexed ?? false);

            return $indexed
                ? ['status' => 'online', 'detail' => 'Embedding column and vector index are available.']
                : ['status' => 'degraded', 'detail' => 'Embedding data exists, but no vector index was found.'];
        } catch (Throwable $e) {
            report($e);
            return ['status' => 'unavailable', 'detail' => 'Vector retrieval health check failed. Check the server logs for details.'];
        }
    }

    private function queueStatus(): array
    {
        $connection = (string) config('queue.default');
        if ($connection === 'sync') {
            return ['status' => 'online', 'detail' => 'Sync queue is configured; jobs run inside the web process.'];
        }

        $queued = $this->tableCount((string) config("queue.connections.{$connection}.table", 'jobs'));
        $failed = $this->tableCount((string) config('queue.failed.table', 'failed_jobs'));
        $heartbeat = Cache::get('system-health:worker-heartbeat');

        if (! $heartbeat) {
            return ['status' => 'unavailable', 'detail' => "No worker heartbeat received. {$queued} queued / {$failed} failed job(s)."];
        }

        $age = CarbonImmutable::parse($heartbeat)->diffInSeconds(now());
        if ($age > 120) {
            return ['status' => 'stale', 'detail' => "Worker heartbeat is {$age}s old. {$queued} queued / {$failed} failed job(s)."];
        }

        return ['status' => $queued > 0 ? 'busy' : 'online', 'detail' => "Worker heartbeat {$age}s ago. {$queued} queued / {$failed} failed job(s)."];
    }

    private function tableCount(string $table): int
    {
        try { return (int) DB::table($table)->count(); }
        catch (Throwable $e) { report($e); return 0; }
    }

    private function aiStatus(): array
    {
        return Cache::remember('system-health:ai-status', now()->addSeconds(20), fn () => $this->probeAiStatus());
    }

    private function probeAiStatus(): array
    {
        $base = rtrim((string) config('services.chatbot.base_url'), '/');
        if ($base === '' || str_starts_with($base, rtrim((string) config('app.url'), '/'))) {
            return ['status' => 'unavailable', 'detail' => 'Configure a separate AI service URL.'];
        }
        try {
            $response = Http::connectTimeout(1)->timeout(1)->acceptJson()->get($base.'/health');
            return $response->successful()
                ? ['status' => 'online', 'detail' => 'AI health endpoint is responding.']
                : ['status' => 'unavailable', 'detail' => 'AI returned HTTP '.$response->status()];
        } catch (Throwable) {
            return ['status' => 'unavailable', 'detail' => 'AI service is not reachable.'];
        }
    }

    private function item(string $id, string $name, string $status, string $detail, CarbonImmutable|\DateTimeInterface $checkedAt): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'status' => $status,
            'detail' => $detail,
            'checked_at' => $checkedAt->format(DATE_ATOM),
        ];
    }
}
