<?php
if (!defined('PPDB_APP')) {
    http_response_code(403);
    exit('Akses langsung tidak diizinkan.');
}

// Konfigurasi database khusus server/hosting. File ini tidak ikut diperbarui otomatis.
$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'ppdb_2026';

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
