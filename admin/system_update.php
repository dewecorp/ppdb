<?php
require_once dirname(dirname(__FILE__)) . '/config.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/update_helpers.php';

ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

function updater_json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    updater_json_response([
        'success' => false,
        'message' => 'Permintaan pembaruan tidak valid.',
    ], 405);
}

if (!function_exists('is_logged_in') || !is_logged_in() || !function_exists('is_admin') || !is_admin()) {
    updater_json_response([
        'success' => false,
        'message' => 'Anda tidak memiliki akses untuk memperbarui sistem.',
    ], 403);
}

if (!function_exists('csrf_verify') || !csrf_verify()) {
    updater_json_response([
        'success' => false,
        'message' => 'Sesi keamanan tidak valid. Muat ulang halaman lalu coba lagi.',
    ], 403);
}

@set_time_limit(240);
@ignore_user_abort(true);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$appRoot = dirname(__DIR__);
$stateDir = ppdb_private_path('updater');

try {
    $result = updater_run($appRoot, $stateDir);
    $version = isset($result['version']) && preg_match('/^\d{12}$/', (string)$result['version']) === 1
        ? (string)$result['version']
        : date('YmdHi');
    $written = (int)$result['written'];
    $deleted = (int)$result['deleted'];

    if (function_exists('set_option')) {
        @set_option('app_version', $version);
    }
    if (function_exists('log_activity')) {
        @log_activity(
            'system_update',
            'Pembaruan sistem ke versi ' . $version . '. Berkas diperbarui: ' . $written . ', dihapus: ' . $deleted
        );
    }

    $message = ($written === 0 && $deleted === 0)
        ? 'Sistem sudah menggunakan versi terbaru.'
        : 'Pembaruan sistem berhasil diterapkan.';

    updater_json_response([
        'success' => true,
        'message' => $message,
        'version' => $version,
        'written' => $written,
        'deleted' => $deleted,
    ]);
} catch (UpdaterException $e) {
    updater_log($stateDir, 'Update failed: ' . $e->getMessage());
    updater_json_response([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
} catch (Throwable $e) {
    updater_log($stateDir, 'Unexpected error: ' . $e->getMessage());
    updater_json_response([
        'success' => false,
        'message' => 'Terjadi kesalahan saat memproses pembaruan.',
    ]);
}
