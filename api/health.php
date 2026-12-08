<?php
/**
 * GET /api/health — public health check (Table 2.8: "the monitoring page reports a failed health check").
 * Reports whether the database and the storage folders are reachable. Reveals no data.
 */
declare(strict_types=1);

function health_check(array $args): Response
{
    $checks = ['database' => false, 'uploads_writable' => false, 'logs_writable' => false];

    try {
        $checks['database'] = (int) db()->query('SELECT 1')->fetchColumn() === 1;
    } catch (Throwable $e) {
        log_error('Health check: database unreachable', $e);
    }
    try {
        $checks['uploads_writable'] = is_writable(upload_dir());
    } catch (Throwable) {
    }
    $logs = (string) config('paths.logs', APP_ROOT . '/storage/logs');
    $checks['logs_writable'] = is_dir($logs) && is_writable($logs);

    $ok = !in_array(false, $checks, true);
    return new Response($ok ? 200 : 503, [
        'status' => $ok ? 'ok' : 'degraded',
        'checks' => $checks,
        'time'   => date('c'),
    ]);
}
