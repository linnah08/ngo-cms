<?php
/**
 * Volunteer receipts: reads receipt photos that were not read right after the
 * volunteer sent them (Claude was busy or the request timed out).
 * Schedule + exact command: Admin → Автоматични задачи (includes/scheduled_jobs.php).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
}

require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/admin/includes/db.php';
require_once dirname(__DIR__) . '/includes/scheduled_jobs.php';
require_once dirname(__DIR__) . '/includes/volunteer_receipts.php';
scheduled_job_track('volunteer_receipts');

if (!module_enabled_with_needs('volunteers')) exit(0);

$n = volunteer_receipts_read_pending(get_pdo(), 20);
if ($n > 0) echo "volunteer receipts: tried $n\n";
