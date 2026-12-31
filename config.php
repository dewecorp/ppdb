<?php
define('PPDB_APP', true);

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

date_default_timezone_set('Asia/Jakarta');

// Security headers
if (!headers_sent()) {
    // HSTS — only over HTTPS
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    // Content-Security-Policy
    $csp = "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' https://code.jquery.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://cdn.datatables.net; "
        . "style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://fonts.googleapis.com https://cdn.datatables.net; "
        . "font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com data:; "
        . "img-src 'self' data:; "
        . "connect-src 'self'; "
        . "form-action 'self'; "
        . "frame-ancestors 'self'; "
        . "base-uri 'self'";
    header('Content-Security-Policy: ' . $csp);

    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=()');
}

// APP_VERSION dibaca dari database, hanya berubah saat update berhasil
function app_version(): string {
    return get_option('app_version', '000000000000');
}

$databaseConfigFile = __DIR__ . '/database.php';
if (!is_file($databaseConfigFile)) {
    error_log('PPDB database config missing: ' . $databaseConfigFile);
    http_response_code(500);
    die('Konfigurasi database belum tersedia. Hubungi pengelola sistem.');
}
require_once $databaseConfigFile;

function base_url(string $path = ''): string
{
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? "https" : "http";
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // str_ireplace (case-insensitive) supaya aman di Windows
    // di mana DOCUMENT_ROOT bisa D:\... sedangkan __DIR__ d:\...
    $doc_root    = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']);
    $project_dir = str_replace('\\', '/', __DIR__);
    $base_path   = str_ireplace($doc_root, '', $project_dir);
    $base_path   = '/' . ltrim($base_path, '/');
    $base_path   = rtrim($base_path, '/');

    $base = $protocol . "://" . $host . $base_path;

    if ($path === '') {
        return $base . '/';
    }
    return $base . '/' . ltrim($path, '/');
}

// Activity logs bootstrap: ensure table and purge entries older than 24 hours
@$mysqli->query('CREATE TABLE IF NOT EXISTS activity_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    action VARCHAR(50) NOT NULL,
    message TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (created_at),
    INDEX (action),
    INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
@$mysqli->query('DELETE FROM activity_logs WHERE created_at < (NOW() - INTERVAL 1 DAY)');
// Login rate limit table: prune entries older than 1 hour
@$mysqli->query('CREATE TABLE IF NOT EXISTS login_attempts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    username VARCHAR(100) NOT NULL,
    attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ip_user_time (ip, username, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
@$mysqli->query('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 HOUR)');
// Ensure schema adjustments: drop obsolete columns if exist
if ($chk = @$mysqli->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pendaftar' AND COLUMN_NAME = 'akte'")) {
    @$chk->execute();
    @$chk->bind_result($cnt);
    @$chk->fetch();
    @$chk->close();
    if ((int)$cnt > 0) {
        @$mysqli->query("ALTER TABLE pendaftar DROP COLUMN akte");
    }
}

// User roles bootstrap. Existing users become admin so older installations keep working.
if ($chk = @$mysqli->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'")) {
    @$chk->execute();
    @$chk->bind_result($cntRole);
    @$chk->fetch();
    @$chk->close();
    if ((int)$cntRole === 0) {
        @$mysqli->query("ALTER TABLE users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'admin' AFTER password");
    }
}

function esc($value): string
{
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_scalar($value)) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
    if (is_object($value) && method_exists($value, '__toString')) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
    return '';
}

function sanitize_landing_html(string $html): string
{
    if (trim($html) === '') {
        return '';
    }

    $doc = new DOMDocument('1.0', 'UTF-8');
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML(
        '<?xml encoding="UTF-8"><div id="__landing_root">' . $html . '</div>',
        LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $root = null;
    foreach ($doc->getElementsByTagName('*') as $el) {
        if ($el->getAttribute('id') === '__landing_root') {
            $root = $el;
            break;
        }
    }
    if ($root === null) {
        return esc($html);
    }

    $allowedTags = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'a',
        'h2', 'h3', 'h4', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'div', 'span',
        'blockquote', 'hr', 'img', 'figure', 'figcaption'];
    $keepAttrs = ['class', 'href', 'src', 'alt', 'title', 'target', 'rel',
        'colspan', 'rowspan', 'width', 'height'];

    $walk = function (DOMNode $node) use (&$walk, $allowedTags, $keepAttrs) {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMComment) {
                $node->removeChild($child);
                continue;
            }
            if (!($child instanceof DOMElement)) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'script' || $tag === 'style') {
                $node->removeChild($child);
                continue;
            }
            if (!in_array($tag, $allowedTags, true)) {
                $walk($child);
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }
            foreach (iterator_to_array($child->attributes) as $attr) {
                $name = strtolower($attr->name);
                if (!in_array($name, $keepAttrs, true)) {
                    $child->removeAttribute($attr->name);
                    continue;
                }
                if ($name === 'href' || $name === 'src') {
                    $url = trim((string)$attr->value);
                    $scheme = '';
                    if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $m)) {
                        $scheme = strtolower($m[1]);
                    }
                    if ($scheme !== '' && !in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
                        $child->removeAttribute($attr->name);
                    }
                }
            }
            $walk($child);
        }
    };
    $walk($root);

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }

    return $out;
}

function user_initials(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return 'U';
    }

    $parts = preg_split('/\s+/', $name);
    $initials = '';
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        if (preg_match('/./u', $part, $match)) {
            $initials .= strtoupper($match[0]);
        }
        if (strlen($initials) >= 2) {
            break;
        }
    }

    return $initials !== '' ? $initials : 'U';
}

function get_option(string $name, string $default = ''): string
{
    global $mysqli;

    $stmt = $mysqli->prepare('SELECT nilai FROM pengaturan WHERE nama = ? LIMIT 1');
    if (!$stmt) {
        return $default;
    }
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $stmt->bind_result($nilai);
    if ($stmt->fetch()) {
        $stmt->close();
        return (string)$nilai;
    }
    $stmt->close();
    return $default;
}

function set_option(string $name, string $value): bool
{
    global $mysqli;

    $stmt = $mysqli->prepare('INSERT INTO pengaturan (nama, nilai) VALUES (?, ?) ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ss', $name, $value);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function flash(string $key, ?string $message = null): ?string
{
    if ($message === null) {
        if (!isset($_SESSION['flash'][$key])) {
            return null;
        }
        $msg = $_SESSION['flash'][$key];
        unset($_SESSION['flash'][$key]);
        return $msg;
    }

    $_SESSION['flash'][$key] = $message;
    return null;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_input(): string
{
    return '<input type="hidden" name="csrf_token" value="' . esc(csrf_token()) . '">';
}

function csrf_verify(): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    $postedToken = $_POST['csrf_token'] ?? '';

    return is_string($sessionToken)
        && is_string($postedToken)
        && $sessionToken !== ''
        && hash_equals($sessionToken, $postedToken);
}

function require_valid_csrf(?string $redirect = null): void
{
    if (csrf_verify()) {
        return;
    }

    flash('error', 'Sesi form tidak valid. Silakan ulangi tindakan Anda.');
    header('Location: ' . ($redirect ?: base_url('admin/dashboard')));
    exit;
}

function app_secret(): string
{
    $secret = get_option('app_secret', '');
    if ($secret === '') {
        $secret = bin2hex(random_bytes(32));
        set_option('app_secret', $secret);
    }

    return $secret;
}

function pendaftar_access_token($id, $noPendaftaran): string
{
    return hash_hmac('sha256', (int)$id . '|' . (string)$noPendaftaran, app_secret());
}

function pendaftar_token_valid($id, $noPendaftaran, $token): bool
{
    $token = (string)$token;
    return $token !== '' && hash_equals(pendaftar_access_token($id, $noPendaftaran), $token);
}

function mask_sensitive($value, int $visibleStart = 3, int $visibleEnd = 2): string
{
    $value = trim((string)$value);
    $length = strlen($value);
    if ($length === 0) {
        return '';
    }
    if ($length <= $visibleStart + $visibleEnd) {
        return str_repeat('*', $length);
    }

    return substr($value, 0, $visibleStart) . str_repeat('*', $length - $visibleStart - $visibleEnd) . substr($value, -$visibleEnd);
}

function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

function log_activity(string $action, string $message = '', ?int $user_id = null): void
{
    global $mysqli;
    $uid = $user_id ?? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
    $stmt = $mysqli->prepare('INSERT INTO activity_logs (user_id, action, message) VALUES (?, ?, ?)');
    if ($stmt) {
        $stmt->bind_param('iss', $uid, $action, $message);
        @$stmt->execute();
        $stmt->close();
    }
}

function require_login(): void
{
    if (!is_logged_in()) {
        header('Location: ' . base_url('admin/login'));
        exit;
    }
}

function current_user_role(): string
{
    $user = current_user();
    $role = isset($user['role']) ? (string)$user['role'] : 'admin';
    return $role === 'panitia' ? 'panitia' : 'admin';
}

function is_admin(): bool
{
    return current_user_role() === 'admin';
}

function require_admin(): void
{
    require_login();
    if (!is_admin()) {
        flash('error', 'Anda tidak memiliki akses ke halaman tersebut.');
        header('Location: ' . base_url('admin/dashboard'));
        exit;
    }
}

function secure_uploaded_image(array $file, string $prefix, string $uploadDir, ?string &$error = null): ?string
{
    $error = null;

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = 'Upload file gagal.';
        return null;
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        $error = 'File upload tidak valid.';
        return null;
    }

    $maxSize = 2 * 1024 * 1024;
    if ((int)($file['size'] ?? 0) > $maxSize) {
        $error = 'Ukuran gambar maksimal 2 MB.';
        return null;
    }

    $imageInfo = @getimagesize($tmp);
    if ($imageInfo === false || empty($imageInfo['mime'])) {
        $error = 'File harus berupa gambar JPG atau PNG yang valid.';
        return null;
    }

    $mime = (string)$imageInfo['mime'];
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];
    if (!isset($allowed[$mime])) {
        $error = 'Format gambar hanya boleh JPG atau PNG.';
        return null;
    }

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detected = $finfo ? finfo_file($finfo, $tmp) : false;
        if ($finfo) {
            finfo_close($finfo);
        }
        if ($detected !== false && $detected !== $mime) {
            $error = 'Isi file gambar tidak sesuai.';
            return null;
        }
    }

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true)) {
        $error = 'Folder upload tidak dapat dibuat.';
        return null;
    }

    $safePrefix = preg_replace('/[^a-z0-9_-]/i', '-', $prefix);
    $random = bin2hex(random_bytes(8));
    $fileName = $safePrefix . '-' . date('YmdHis') . '-' . $random . '.' . $allowed[$mime];
    $dest = rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . $fileName;

    if (!move_uploaded_file($tmp, $dest)) {
        $error = 'Gagal menyimpan file upload.';
        return null;
    }

    @chmod($dest, 0644);
    return $fileName;
}

function current_user(): ?array
{
    global $mysqli;
    if (!is_logged_in()) {
        return null;
    }

    static $cachedUser = null;
    if ($cachedUser !== null) {
        return $cachedUser;
    }

    $stmt = $mysqli->prepare('SELECT id, username, foto, role FROM users WHERE id = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $cachedUser = $result->fetch_assoc() ?: null;
    $stmt->close();

    return $cachedUser;
}

function generate_no_pendaftaran(): string
{
    global $mysqli;

    $ta = get_option('tahun_ajaran', '');
    if (preg_match('/^\s*(\d{4})\s*\/\s*\d{4}\s*$/', $ta, $m)) {
        $year = $m[1];
    } else {
        $year = date('Y');
    }
    $prefix = 'PPDB' . $year;

    $optionKey = 'sequence_ppdb_' . $year;
    $lastSeq = (int)get_option($optionKey, '0');
    if ($lastSeq > 0) {
        $stmt = $mysqli->prepare('SELECT COUNT(*) FROM pendaftar WHERE no_pendaftaran LIKE CONCAT(?, "%")');
        if ($stmt) {
            $stmt->bind_param('s', $prefix);
            $stmt->execute();
            $stmt->bind_result($cntYear);
            $stmt->fetch();
            $stmt->close();
            if ((int)$cntYear === 0) {
                $lastSeq = 0;
                set_option($optionKey, '0');
            }
        }
    }

    $nextNumber = $lastSeq + 1;
    set_option($optionKey, (string)$nextNumber);

    return $prefix . str_pad((string)$nextNumber, 3, '0', STR_PAD_LEFT);
}

function count_pendaftar(?string $status = null): int
{
    global $mysqli;

    if ($status === null) {
        $sql = 'SELECT COUNT(*) FROM pendaftar';
        $stmt = $mysqli->prepare($sql);
    } else {
        $sql = 'SELECT COUNT(*) FROM pendaftar WHERE status_daftar = ?';
        $stmt = $mysqli->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('s', $status);
        }
    }

    if (!$stmt) {
        return 0;
    }

    $stmt->execute();
    $stmt->bind_result($count);
    $stmt->fetch();
    $stmt->close();

    return (int)$count;
}

function reset_no_pendaftaran(): bool
{
    $ta = get_option('tahun_ajaran', '');
    if (preg_match('/^\s*(\d{4})\s*\/\s*\d{4}\s*$/', $ta, $m)) {
        $year = $m[1];
    } else {
        $year = date('Y');
    }
    return set_option('sequence_ppdb_' . $year, '0');
}

function get_ppdb_status(): string
{
    $manual = get_option('status_pendaftaran', 'tutup');
    $start = get_option('pendaftaran_start_at', '');
    $end = get_option('pendaftaran_end_at', '') !== '' ? get_option('pendaftaran_end_at', '') : get_option('pendaftaran_open_until', '');
    if ($start === '' && $end === '') {
        return $manual;
    }
    $now = time();
    $tsStart = $start !== '' ? strtotime($start) : false;
    $tsEnd = $end !== '' ? strtotime($end) : false;
    if ($tsStart !== false && $now < $tsStart) {
        if ($manual !== 'tutup') set_option('status_pendaftaran', 'tutup');
        return 'tutup';
    }
    if ($tsEnd !== false && $now > $tsEnd) {
        if ($manual !== 'tutup') set_option('status_pendaftaran', 'tutup');
        return 'tutup';
    }
    if ($manual !== 'buka') set_option('status_pendaftaran', 'buka');
    return 'buka';
}
function madrasah_info(): array
{
    global $mysqli;
    $info = [
        'nama' => 'Madrasah',
        'email' => '',
        'hp_panitia' => '',
        'hp_kepala' => ''
    ];
    if ($res = $mysqli->query('SELECT nama, email, hp_panitia, hp_kepala FROM madrasah LIMIT 1')) {
        if ($row = $res->fetch_assoc()) {
            $info = $row;
        }
        $res->free();
    }
    return $info;
}

function pendaftar_duplicate_fields(): array
{
    return [
        'nama_lengkap',
        'nik',
        'kk',
        'jenis_kelamin',
        'tempat_lahir',
        'tanggal_lahir',
        'alamat',
        'status_keluarga',
        'anak_ke',
        'jumlah_saudara',
        'asal_tk',
        'nama_ayah',
        'nama_ibu',
        'pekerjaan_ayah',
        'pekerjaan_ibu',
        'nama_wali',
        'pekerjaan_wali',
        'email',
        'hp',
        'kip',
        'pkh',
    ];
}

function normalize_pendaftar_duplicate_value(string $field, $value): string
{
    $value = trim((string)$value);

    if (in_array($field, ['nik', 'kk', 'hp'], true)) {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    if (in_array($field, ['anak_ke', 'jumlah_saudara'], true)) {
        return $value === '' ? '0' : (string)(int)$value;
    }

    if (in_array($field, ['kip', 'pkh'], true)) {
        return strtolower($value) === 'ya' ? 'ya' : 'tidak';
    }

    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function pendaftar_duplicate_sql_expression(string $field): string
{
    if (in_array($field, ['nik', 'kk', 'hp'], true)) {
        $expr = "TRIM(COALESCE(`$field`, ''))";
        foreach ([' ', '-', '.', '+', '/', '(', ')'] as $char) {
            $expr = "REPLACE($expr, '$char', '')";
        }

        return $expr;
    }

    if (in_array($field, ['anak_ke', 'jumlah_saudara'], true)) {
        return "COALESCE(NULLIF(TRIM(CAST(`$field` AS CHAR)), ''), '0')";
    }

    return "LOWER(TRIM(COALESCE(`$field`, '')))";
}

function pendaftar_duplicate_exists(array $data, ?int $excludeId = null, ?array $fields = null): ?array
{
    global $mysqli;

    $fields = $fields ?? pendaftar_duplicate_fields();
    $allowed = array_flip(pendaftar_duplicate_fields());
    $where = [];
    $params = [];

    foreach ($fields as $field) {
        if (!isset($allowed[$field])) {
            continue;
        }
        $where[] = pendaftar_duplicate_sql_expression($field) . ' = ?';
        $params[] = normalize_pendaftar_duplicate_value($field, $data[$field] ?? '');
    }

    if (empty($where)) {
        return null;
    }

    $sql = 'SELECT id, no_pendaftaran, nama_lengkap FROM pendaftar WHERE ' . implode(' AND ', $where);
    if ($excludeId !== null && $excludeId > 0) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeId;
    }
    $sql .= ' LIMIT 1';

    $stmt = $mysqli->prepare($sql);
    if (!$stmt) {
        return null;
    }

    $types = str_repeat('s', count($params));
    if ($excludeId !== null && $excludeId > 0) {
        $types = substr($types, 0, -1) . 'i';
    }

    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? ($result->fetch_assoc() ?: null) : null;
    $stmt->close();

    return $row;
}

function pendaftar_duplicate_message(array $duplicate): string
{
    $no = trim((string)($duplicate['no_pendaftaran'] ?? ''));
    if ($no !== '') {
        return 'Data pendaftar yang sama persis sudah ada dengan nomor pendaftaran ' . $no . '. Mohon periksa kembali agar tidak terjadi data ganda.';
    }

    return 'Data pendaftar yang sama persis sudah ada. Mohon periksa kembali agar tidak terjadi data ganda.';
}

function landing_section_style_options(): array
{
    return [
        'default' => 'Putih (Standar)',
        'abu' => 'Abu-abu',
        'info' => 'Hijau Teal',
        'fasilitas' => 'Hijau Gradasi',
        'kontak' => 'Biru Gradasi',
    ];
}

function landing_section_builtin_style(string $key): string
{
    $map = [
        'alur' => 'abu',
        'informasi' => 'info',
        'syarat' => 'default',
        'fasilitas' => 'fasilitas',
        'kontak' => 'kontak',
    ];

    return $map[$key] ?? 'default';
}

function landing_section_option_map(): array
{
    return [
        'alur' => 'alur_pendaftaran',
        'informasi' => 'info_pendaftaran',
        'syarat' => 'syarat_pendaftaran',
        'fasilitas' => 'fasilitas_siswa',
    ];
}

function landing_sections_ensure_schema(): void
{
    global $mysqli;

    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        return;
    }

    @$mysqli->query("CREATE TABLE IF NOT EXISTS landing_sections (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        section_key VARCHAR(50) DEFAULT NULL,
        title VARCHAR(255) NOT NULL,
        content MEDIUMTEXT NULL,
        style VARCHAR(30) NOT NULL DEFAULT 'default',
        sort_order INT NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_section_key (section_key),
        KEY idx_active_order (is_active, sort_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if (get_option('landing_sections_seeded', '0') === '1') {
        return;
    }

    $existing = [];
    $res = @$mysqli->query('SELECT section_key FROM landing_sections WHERE section_key IS NOT NULL');
    if (!$res) {
        return;
    }
    while ($row = $res->fetch_row()) {
        $existing[(string)$row[0]] = true;
    }
    $res->free();

    $optionMap = landing_section_option_map();
    $defaults = [
        ['alur', 'Alur PPDB Online', 1],
        ['informasi', 'Informasi PPDB Online', 2],
        ['syarat', 'Syarat Pendaftaran', 3],
        ['fasilitas', 'Fasilitas Siswa Baru', 4],
        ['kontak', 'KONTAK KAMI', 5],
    ];

    $ok = true;
    foreach ($defaults as $default) {
        [$key, $title, $order] = $default;
        if (isset($existing[$key])) {
            continue;
        }
        $content = isset($optionMap[$key]) ? get_option($optionMap[$key], '') : '';
        $style = landing_section_builtin_style($key);
        $stmt = $mysqli->prepare('INSERT INTO landing_sections (section_key, title, content, style, sort_order, is_active) VALUES (?, ?, ?, ?, ?, 1)');
        if (!$stmt) {
            $ok = false;
            break;
        }
        $stmt->bind_param('ssssi', $key, $title, $content, $style, $order);
        if (!$stmt->execute()) {
            $ok = false;
        }
        $stmt->close();
        if (!$ok) {
            break;
        }
    }

    if ($ok) {
        set_option('landing_sections_seeded', '1');
    }
}

function get_landing_sections(bool $onlyActive = false): array
{
    global $mysqli;

    $sections = [];
    if (!isset($mysqli) || !($mysqli instanceof mysqli)) {
        return $sections;
    }

    $sql = 'SELECT * FROM landing_sections';
    if ($onlyActive) {
        $sql .= ' WHERE is_active = 1';
    }
    $sql .= ' ORDER BY sort_order ASC, id ASC';

    $res = @$mysqli->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $sections[] = $row;
        }
        $res->free();
    }

    return $sections;
}

function landing_sections_normalize_order(): void
{
    global $mysqli;

    $ids = [];
    if ($res = @$mysqli->query('SELECT id FROM landing_sections ORDER BY sort_order ASC, id ASC')) {
        while ($row = $res->fetch_row()) {
            $ids[] = (int)$row[0];
        }
        $res->free();
    }
    if (empty($ids)) {
        return;
    }

    $stmt = $mysqli->prepare('UPDATE landing_sections SET sort_order = ? WHERE id = ?');
    if (!$stmt) {
        return;
    }
    foreach ($ids as $index => $id) {
        $order = $index + 1;
        $stmt->bind_param('ii', $order, $id);
        $stmt->execute();
    }
    $stmt->close();
}

function landing_section_sync_option(string $key, string $content): void
{
    $map = landing_section_option_map();
    if (isset($map[$key])) {
        set_option($map[$key], $content);
    }
}

landing_sections_ensure_schema();
