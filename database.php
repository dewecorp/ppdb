<?php
if (!defined('PPDB_APP')) {
    http_response_code(403);
    exit('Akses langsung tidak diizinkan.');
}

# Konfigurasi database: pakai environment variable (PPDB_DB_*) atau
# file database.local.php yang tidak ikut repository.
$localConfigFile = __DIR__ . '/database.local.php';
if (is_file($localConfigFile)) {
    require $localConfigFile;
}

// Fallback khusus pengembangan lokal (Laragon). Di server produksi, set
// PPDB_DB_HOST / PPDB_DB_USER / PPDB_DB_PASS / PPDB_DB_NAME.
$db_host = $db_host ?? 'localhost';
$db_user = $db_user ?? 'root';
$db_pass = $db_pass ?? '';
$db_name = $db_name ?? 'ppdb_2026';

// Opsional: environment variable menimpa nilai di atas.
$envHost = getenv('PPDB_DB_HOST');
$envUser = getenv('PPDB_DB_USER');
$envPass = getenv('PPDB_DB_PASS');
$envName = getenv('PPDB_DB_NAME');
if ($envHost !== false && $envHost !== '') {
    $db_host = $envHost;
}
if ($envUser !== false && $envUser !== '') {
    $db_user = $envUser;
}
if ($envPass !== false) {
    $db_pass = $envPass;
}
if ($envName !== false && $envName !== '') {
    $db_name = $envName;
}

try {
    $mysqli = new mysqli($db_host, $db_user, $db_pass, $db_name);
} catch (mysqli_sql_exception $e) {
    error_log('PPDB database connection failed: ' . $e->getMessage());
    http_response_code(500);
    die('Koneksi database gagal. Hubungi pengelola sistem.');
}

if ($mysqli->connect_errno) {
    error_log('PPDB database connection failed: ' . $mysqli->connect_error);
    http_response_code(500);
    die('Koneksi database gagal. Hubungi pengelola sistem.');
}

$mysqli->set_charset('utf8mb4');
$mysqli->query("SET time_zone = '+07:00'");
