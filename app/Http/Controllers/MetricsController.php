<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\CloudHeartbeat;
use App\Services\Ops\SystemStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Prometheus text-exposition endpoint for external scraping (Grafana/Prometheus).
 *
 * Disabled unless OPS_METRICS_TOKEN is set; when set, a caller must present it as a
 * Bearer token. Exposes only aggregate operational gauges — no
 * user content, in keeping with the zero-knowledge posture.
 */
class MetricsController extends Controller
{
    public function index(Request $request, SystemStatus $status): Response
    {
        $rawToken = config('ops.metrics_token');
        $token = is_string($rawToken) ? $rawToken : '';
        abort_if($token === '', 404);
        abort_unless(hash_equals($token, $request->bearerToken() ?? ''), 403);

        $s = $status->snapshot();

        $lines = [];
        $declared = [];
        $gauge = function (string $name, string $help, int|float $value, array $labels = []) use (&$lines, &$declared): void {
            if (! isset($declared[$name])) {
                $lines[] = "# HELP {$name} {$help}";
                $lines[] = "# TYPE {$name} gauge";
                $declared[$name] = true;
            }
            $parts = [];
            foreach ($labels as $key => $label) {
                $text = is_scalar($label) ? (string) $label : '';
                $parts[] = $key.'="'.strtr($text, ['\\' => '\\\\', '"' => '\\"', "\n" => '\n']).'"';
            }
            $suffix = $parts === [] ? '' : '{'.implode(',', $parts).'}';
            $lines[] = "{$name}{$suffix} {$value}";
        };

        $ts = fn (?string $iso): int => $iso ? CarbonImmutable::parse($iso)->getTimestamp() : 0;

        $gauge('ledgerline_up', 'Application serving.', 1);
        $gauge('ledgerline_build_info', 'Build version.', 1, ['version' => $s['version']]);
        if (laravel_cloud() && app()->isProduction()) {
            foreach (CloudHeartbeat::status() as $role => $ok) {
                $gauge('ledgerline_heartbeat_ok', 'Heartbeat received within three minutes.', (int) $ok, ['role' => $role]);
            }
        }

        foreach ($s['storage'] as $module => $bytes) {
            if ($module === 'total') {
                continue;
            }
            $gauge('ledgerline_storage_bytes', 'Storage bytes in use per module.', $bytes, ['module' => $module]);
        }

        $gauge('ledgerline_queue_pending_jobs', 'Pending queued jobs.', $s['queue']['pending']);
        $gauge('ledgerline_queue_failed_jobs', 'Failed queued jobs.', $s['queue']['failed']);
        $gauge('ledgerline_errors_unresolved', 'Unresolved recorded errors.', $s['errors']['unresolved']);
        $gauge('ledgerline_errors_total', 'Total recorded error occurrences.', $s['errors']['total']);
        $gauge('ledgerline_backup_last_success_timestamp_seconds', 'Oldest last complete backup across active jobs (unix time, 0 if missing).', $ts($s['backup']['lastSuccessAt']));
        $lastSuccessTs = $ts($s['backup']['lastSuccessAt']);
        $gauge('ledgerline_backup_age_seconds', 'Oldest complete backup age across active jobs (-1 if missing).', $lastSuccessTs > 0 ? max(0, CarbonImmutable::now()->getTimestamp() - $lastSuccessTs) : -1);
        foreach ($s['backup']['jobs'] as $id => $job) {
            $labels = ['backup_id' => $id];
            $gauge('ledgerline_backup_job_last_success_timestamp_seconds', 'Last complete backup (unix time, 0 if missing).', $ts($job['at']), $labels);
            $gauge('ledgerline_backup_job_latest_ok', 'Latest job finished successfully.', (int) $job['latestOk'], $labels);
            $gauge('ledgerline_backup_job_verified', 'Last complete backup verified across all sources.', (int) $job['ok'], $labels);
        }
        $gauge('ledgerline_backup_verify_status', 'Latest backup verification (1 ok, 0 failed/none).', ($s['backup']['lastVerifyStatus'] ?? null) === 'ok' ? 1 : 0);
        $gauge('ledgerline_scheduler_last_run_timestamp_seconds', 'Last scheduler run (unix time).', $ts($s['scheduler']['lastRunAt']));
        $gauge('ledgerline_disk_free_bytes', 'Free bytes on the storage volume.', $s['disk']['free']);
        $gauge('ledgerline_disk_total_bytes', 'Total bytes on the storage volume.', $s['disk']['total']);

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
