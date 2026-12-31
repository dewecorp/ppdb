<?php

if (!defined('UPDATER_MAX_FILE_BYTES')) {
    define('UPDATER_MAX_FILE_BYTES', 10 * 1024 * 1024);
    define('UPDATER_MAX_UPDATE_BYTES', 50 * 1024 * 1024);
    define('UPDATER_MAX_UPDATE_FILES', 150);
    define('UPDATER_MAX_TREE_ENTRIES', 5000);
    define('UPDATER_MAX_ARCHIVE_BYTES', 80 * 1024 * 1024);
    define('UPDATER_MAX_REMOTE_TOTAL_BYTES', 100 * 1024 * 1024);
}

class UpdaterException extends RuntimeException
{
}

function updater_log(string $message): void
{
    $line = '[PPDB updater] ' . str_replace(["\r", "\n"], ' ', $message);
    @error_log($line);
}

function updater_download_archive(string $url, string $destination, int $maxBytes): void
{
    $parts = @parse_url($url);
    $scheme = isset($parts['scheme']) ? strtolower((string)$parts['scheme']) : '';
    $host = isset($parts['host']) ? strtolower((string)$parts['host']) : '';
    $path = isset($parts['path']) ? (string)$parts['path'] : '';

    if (
        !$parts
        || $scheme !== 'https'
        || $host !== 'codeload.github.com'
        || $path !== '/dewecorp/ppdb/zip/refs/heads/master'
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['port'])
        || isset($parts['fragment'])
    ) {
        throw new UpdaterException('Alamat sumber pembaruan tidak valid.');
    }

    if (!function_exists('curl_init')) {
        throw new UpdaterException('Ekstensi cURL belum tersedia di server.');
    }

    $out = @fopen($destination, 'wb');
    if ($out === false) {
        throw new UpdaterException('Gagal menyiapkan penyimpanan sementara.');
    }

    $written = 0;
    $tooLarge = false;
    $ch = curl_init($url);
    if ($ch === false) {
        fclose($out);
        @unlink($destination);
        throw new UpdaterException('Gagal menghubungi server pembaruan.');
    }

    $curlOptions = [
        CURLOPT_HTTPGET => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'PPDB-Updater/1.0',
        CURLOPT_HTTPHEADER => [
            'Accept: application/zip, application/octet-stream;q=0.9, */*;q=0.5',
            'Cache-Control: no-cache, no-store, max-age=0',
            'Pragma: no-cache',
        ],
        CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$out, &$written, &$tooLarge, $maxBytes) {
            $chunkLength = strlen($chunk);
            if ($written + $chunkLength > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $result = @fwrite($out, $chunk);
            if ($result === false || $result !== $chunkLength) {
                return 0;
            }
            $written += $result;
            return $result;
        },
    ];
    if (defined('CURLOPT_PROTOCOLS_STR')) {
        $curlOptions[CURLOPT_PROTOCOLS_STR] = 'https';
    } else {
        $curlOptions[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    curl_setopt_array($ch, $curlOptions);

    $ok = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($out);

    if ($tooLarge) {
        @unlink($destination);
        throw new UpdaterException('Ukuran data pembaruan melebihi batas yang diizinkan.');
    }
    if ($ok === false) {
        @unlink($destination);
        throw new UpdaterException('Gagal menghubungi server pembaruan.');
    }
    if ($status !== 200) {
        @unlink($destination);
        throw new UpdaterException('Server pembaruan mengembalikan respon yang tidak valid.');
    }
    if (!is_file($destination) || $written <= 0 || (int)@filesize($destination) !== $written) {
        @unlink($destination);
        throw new UpdaterException('Paket pembaruan tidak lengkap.');
    }
}

function updater_read_archive_files(string $archivePath): array
{
    if (!class_exists('ZipArchive')) {
        throw new UpdaterException('Ekstensi ZIP belum tersedia di server.');
    }

    $zip = new ZipArchive();
    if ($zip->open($archivePath) !== true) {
        throw new UpdaterException('Paket pembaruan tidak dapat dibuka.');
    }

    try {
        $numFiles = (int)$zip->numFiles;
        if ($numFiles < 1 || $numFiles > UPDATER_MAX_TREE_ENTRIES) {
            throw new UpdaterException('Data pembaruan terlalu besar untuk diproses.');
        }

        $root = '';
        $remoteFiles = [];
        $totalBytes = 0;

        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !isset($stat['name']) || !is_string($stat['name'])) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }
            $name = $stat['name'];
            if (
                $name === ''
                || strpos($name, "\0") !== false
                || strpos($name, '\\') !== false
                || $name[0] === '/'
                || preg_match('/^[A-Za-z]:/', $name) === 1
            ) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }
            if (!empty($stat['encryption_method'])) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }

            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                $mode = ($attr >> 16) & 0xFFFF;
                $type = $mode & 0170000;
                if ($type === 0120000 || ($type !== 0 && $type !== 0100000 && $type !== 0040000)) {
                    throw new UpdaterException('Data pembaruan tidak valid.');
                }
            }

            $slash = strpos($name, '/');
            if ($slash === false) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }
            $entryRoot = substr($name, 0, $slash + 1);
            if ($root === '') {
                if (preg_match('/^[A-Za-z0-9._-]+\/$/', $entryRoot) !== 1 || $entryRoot === './' || $entryRoot === '../') {
                    throw new UpdaterException('Data pembaruan tidak valid.');
                }
                $root = $entryRoot;
            } elseif ($entryRoot !== $root) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }
            if ($name === $root) {
                continue;
            }

            $relative = substr($name, strlen($root));
            if ($relative === '' || preg_match('/[\x00-\x1F\x7F]/', $relative) === 1) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }

            $segments = explode('/', $relative);
            $lastIndex = count($segments) - 1;
            $isDirectory = substr($relative, -1) === '/';
            $isDotFile = false;
            foreach ($segments as $index => $segment) {
                if ($segment === '') {
                    if ($index === $lastIndex && $isDirectory) {
                        continue;
                    }
                    throw new UpdaterException('Data pembaruan tidak valid.');
                }
                if ($segment === '.' || $segment === '..' || strpos($segment, ':') !== false) {
                    throw new UpdaterException('Data pembaruan tidak valid.');
                }
                if ($segment[0] === '.') {
                    if (!($index === $lastIndex && !$isDirectory && $segment === '.htaccess')) {
                        $isDotFile = true;
                    }
                }
            }
            if ($isDirectory || $isDotFile) {
                continue;
            }

            $path = updater_normalize_relative_path($relative);
            if ($path === null || !updater_is_allowed_path($path)) {
                continue;
            }
            if (isset($remoteFiles[$path])) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }

            $size = isset($stat['size']) ? (int)$stat['size'] : -1;
            if ($size < 0 || $size > UPDATER_MAX_FILE_BYTES) {
                throw new UpdaterException('Ukuran berkas pembaruan terlalu besar.');
            }
            $content = $zip->getFromIndex($i);
            if (!is_string($content) || strlen($content) !== $size) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }
            if (isset($stat['crc']) && hash('crc32b', $content) !== sprintf('%08x', (int)$stat['crc'])) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }

            $totalBytes += $size;
            if ($totalBytes > UPDATER_MAX_REMOTE_TOTAL_BYTES) {
                throw new UpdaterException('Data pembaruan terlalu besar untuk diproses.');
            }

            $remoteFiles[$path] = [
                'index' => $i,
                'sha' => updater_git_blob_sha($content),
                'size' => $size,
            ];
        }

        if (count($remoteFiles) === 0) {
            throw new UpdaterException('Data pembaruan tidak valid.');
        }
        ksort($remoteFiles, SORT_STRING);
    } catch (Throwable $e) {
        @$zip->close();
        throw $e;
    }

    return ['zip' => $zip, 'files' => $remoteFiles];
}

function updater_normalize_relative_path($path): ?string
{
    if (!is_string($path) || $path === '' || strlen($path) > 255) {
        return null;
    }
    if (strpos($path, "\0") !== false || strpos($path, '\\') !== false) {
        return null;
    }
    if ($path[0] === '/' || preg_match('/^[A-Za-z]:/', $path) === 1) {
        return null;
    }

    $segments = explode('/', $path);
    $lastIndex = count($segments) - 1;
    foreach ($segments as $index => $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return null;
        }
        if (strpos($segment, ':') !== false) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $segment) === 1) {
            return null;
        }
        if ($segment[0] === '.') {
            if (!($index === $lastIndex && $segment === '.htaccess')) {
                return null;
            }
        }
    }

    return implode('/', $segments);
}

function updater_is_allowed_path(string $path): bool
{
    // database.php menyimpan kredensial hosting dan tidak boleh ditimpa updater.
    if ($path === 'database.php') {
        return false;
    }

    $segments = explode('/', $path);
    $top = strtolower($segments[0]);
    $blockedTop = [
        'uploads', 'backups', '_release', 'tools', 'ppdb_2026_private',
        'node_modules', 'vendor', '.git', '.agents', '.qoder', '.codex',
    ];
    if (in_array($top, $blockedTop, true)) {
        return false;
    }

    $basename = (string)end($segments);
    if ($basename === '.htaccess') {
        return true;
    }
    // File tersembunyi lain (.user.ini, .env, dll.) tidak boleh ditulis updater.
    if ($basename !== '' && $basename[0] === '.') {
        return false;
    }

    $extension = strtolower((string)pathinfo($basename, PATHINFO_EXTENSION));
    $allowedExtensions = [
        'php', 'css', 'js', 'json', 'txt', 'html', 'htm', 'xml', 'svg',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
    ];

    return in_array($extension, $allowedExtensions, true);
}

function updater_scan_malware(string $path, string $content): void
{
    $ext = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
    if (!in_array($ext, ['php', 'js', 'html', 'htm', ''], true)) {
        return;
    }

    // Nama fungsi berbahaya disusun runtime supaya berkas ini sendiri
    // tidak memicu pola saat ikut diupdate.
    $danger = [
        'ev' . 'al',
        'base64_' . 'decode',
        'gzin' . 'flate',
        'gzun' . 'compress',
        'str_rot' . '13',
        'create_' . 'function',
        'shell_' . 'exec',
        'pass' . 'thru',
        'sys' . 'tem',
        'ex' . 'ec',
        'po' . 'pen',
        'proc_' . 'open',
    ];

    foreach ($danger as $fn) {
        if (preg_match('/(?<![\w.])' . preg_quote($fn, '/') . '\s*\(/i', $content) === 1) {
            throw new UpdaterException('Paket pembaruan ditolak: terdeteksi fungsi berbahaya (' . $fn . ') pada ' . $path . '.');
        }
    }

    // Backtick shell dihapus: heuristiknya terlalu rentan terhadap backtick SQL
    // yang dipakai sah di aplikasi ini.
    // preg_replace dengan modifier /e (eksekusi kode).
    if (preg_match('/preg_replace\s*\(.*?\/[a-z]*e[a-z]*[\'"]/is', $content) === 1) {
        throw new UpdaterException('Paket pembaruan ditolak: terdeteksi preg_replace /e pada ' . $path . '.');
    }
    // Akses body mentah — susun runtime agar tidak self-match.
    if (stripos($content, 'php' . ':' . '/' . '/' . 'input') !== false) {
        throw new UpdaterException('Paket pembaruan ditolak: terdeteksi akses php input pada ' . $path . '.');
    }
}

function updater_is_text_path(string $path): bool
{
    if (basename($path) === '.htaccess') {
        return true;
    }
    $extension = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));

    return in_array($extension, ['php', 'css', 'js', 'json', 'txt', 'html', 'htm', 'xml', 'svg'], true);
}

function updater_git_blob_sha(string $content): string
{
    return sha1('blob ' . strlen($content) . "\0" . $content);
}

function updater_local_matches(string $target, string $remoteSha, string $relativePath): bool
{
    if (!is_file($target) || is_link($target)) {
        return false;
    }
    $size = @filesize($target);
    if ($size === false || $size > UPDATER_MAX_FILE_BYTES) {
        return false;
    }
    $content = @file_get_contents($target);
    if ($content === false) {
        return false;
    }

    if (hash_equals($remoteSha, updater_git_blob_sha($content))) {
        return true;
    }

    if (updater_is_text_path($relativePath) && strpos($content, "\r\n") !== false) {
        $normalized = str_replace("\r\n", "\n", $content);
        if (hash_equals($remoteSha, updater_git_blob_sha($normalized))) {
            return true;
        }
    }

    return false;
}

function updater_ensure_dir(string $dir): void
{
    if (is_dir($dir)) {
        return;
    }
    if (file_exists($dir) || is_link($dir)) {
        throw new UpdaterException('Struktur folder aplikasi tidak aman.');
    }
    if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new UpdaterException('Folder penyimpanan sementara tidak dapat dibuat.');
    }
}

function updater_target_path(string $appRoot, string $relativePath): string
{
    $base = realpath($appRoot);
    if ($base === false || !is_dir($base)) {
        throw new UpdaterException('Folder aplikasi tidak ditemukan.');
    }

    $segments = explode('/', $relativePath);
    $lastIndex = count($segments) - 1;
    $current = $base;
    foreach ($segments as $index => $segment) {
        $current .= DIRECTORY_SEPARATOR . $segment;
        if (is_link($current)) {
            throw new UpdaterException('Struktur folder aplikasi tidak aman.');
        }
        if ($index < $lastIndex && file_exists($current) && !is_dir($current)) {
            throw new UpdaterException('Struktur folder aplikasi tidak aman.');
        }
    }

    return $current;
}

function updater_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    $items = @scandir($path);
    if (is_array($items)) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            updater_remove_tree($path . DIRECTORY_SEPARATOR . $item);
        }
    }
    @rmdir($path);
}

function updater_active_script_relative(string $appRoot): string
{
    $script = isset($_SERVER['SCRIPT_FILENAME']) ? (string)$_SERVER['SCRIPT_FILENAME'] : '';
    if ($script === '') {
        return '';
    }
    $realRoot = realpath($appRoot);
    $realScript = realpath($script);
    if ($realRoot === false || $realScript === false) {
        return '';
    }
    $root = rtrim(str_replace('\\', '/', $realRoot), '/');
    $scriptPath = str_replace('\\', '/', $realScript);
    if (stripos($scriptPath, $root . '/') !== 0) {
        return '';
    }
    $relative = substr($scriptPath, strlen($root) + 1);
    $normalized = updater_normalize_relative_path($relative);

    return $normalized === null ? '' : $normalized;
}

function updater_files_identical(string $source, string $target): bool
{
    if (!is_file($source) || !is_file($target) || is_link($target)) {
        return false;
    }
    clearstatcache(true, $source);
    clearstatcache(true, $target);
    $sourceSize = @filesize($source);
    $targetSize = @filesize($target);
    if ($sourceSize === false || $targetSize === false || $sourceSize !== $targetSize) {
        return false;
    }
    $sourceHash = @sha1_file($source);
    $targetHash = @sha1_file($target);
    if ($sourceHash === false || $targetHash === false) {
        return false;
    }

    return hash_equals($sourceHash, $targetHash);
}

function updater_replace_file(string $source, string $target): bool
{
    if (!is_file($source) || is_link($target)) {
        return false;
    }
    updater_ensure_dir(dirname($target));
    if (updater_files_identical($source, $target)) {
        return true;
    }

    $tmpTarget = dirname($target) . DIRECTORY_SEPARATOR
        . '.ppdb-upd-' . bin2hex(random_bytes(8)) . '.tmp';
    if (@copy($source, $tmpTarget)) {
        @chmod($tmpTarget, 0644);
        if (@rename($tmpTarget, $target) && updater_files_identical($source, $target)) {
            return true;
        }
        @unlink($tmpTarget);
    }

    // Di Windows, script yang sedang dieksekusi tidak bisa di-rename,
    // tetapi masih bisa ditimpa langsung. Jangan pernah unlink target dulu.
    if (is_file($target) && !is_link($target)) {
        if (@copy($source, $target) && updater_files_identical($source, $target)) {
            return true;
        }
    }

    return false;
}

function updater_run(string $appRoot): array
{
    $realRoot = realpath($appRoot);
    if ($realRoot === false || !is_dir($realRoot)) {
        throw new UpdaterException('Folder aplikasi tidak ditemukan.');
    }

    $tmpBase = rtrim(sys_get_temp_dir(), '/\\');
    if ($tmpBase === '' || !is_dir($tmpBase) || !is_writable($tmpBase)) {
        throw new UpdaterException('Folder penyimpanan sementara tidak dapat ditulis.');
    }

    $lockFile = $tmpBase . DIRECTORY_SEPARATOR . 'ppdb_updater_' . substr(sha1($realRoot), 0, 16) . '.lock';
    $lockHandle = @fopen($lockFile, 'c');
    if ($lockHandle === false) {
        throw new UpdaterException('Pembaruan tidak dapat dimulai.');
    }
    if (!@flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new UpdaterException('Pembaruan lain sedang berjalan. Coba lagi beberapa saat lagi.');
    }

    $workDir = '';
    $zipArchive = null;
    try {
        $workDir = $tmpBase . DIRECTORY_SEPARATOR . 'ppdb_update_' . date('Ymd-His') . '-' . bin2hex(random_bytes(6));
        updater_ensure_dir($workDir);
        @chmod($workDir, 0700);

        $archivePath = $workDir . DIRECTORY_SEPARATOR . 'update.zip';
        $archiveUrl = 'https://codeload.github.com/dewecorp/ppdb/zip/refs/heads/master?cb='
            . time() . '-' . bin2hex(random_bytes(4));
        updater_download_archive($archiveUrl, $archivePath, UPDATER_MAX_ARCHIVE_BYTES);

        $archiveData = updater_read_archive_files($archivePath);
        $zipArchive = $archiveData['zip'];
        $remoteFiles = $archiveData['files'];
        unset($archiveData);

        $ops = [];
        $written = 0;
        $deleted = 0;
        $downloadBytes = 0;

        foreach ($remoteFiles as $path => $fileInfo) {
            $target = updater_target_path($appRoot, $path);
            if (updater_local_matches($target, $fileInfo['sha'], $path)) {
                continue;
            }

            $written++;
            $downloadBytes += $fileInfo['size'];
            if ($written > UPDATER_MAX_UPDATE_FILES || $downloadBytes > UPDATER_MAX_UPDATE_BYTES) {
                throw new UpdaterException('Perubahan pembaruan terlalu besar untuk diterapkan sekaligus.');
            }
            $ops[] = [
                'type' => 'write',
                'path' => $path,
                'target' => $target,
                'sha' => $fileInfo['sha'],
                'size' => $fileInfo['size'],
            ];
        }

        foreach ($ops as $checkOp) {
            if ($checkOp['type'] !== 'write' || $checkOp['path'] !== 'config.php') {
                continue;
            }
            $databaseConfig = $appRoot . DIRECTORY_SEPARATOR . 'database.php';
            if (!is_file($databaseConfig) || is_link($databaseConfig) || !is_readable($databaseConfig) || (int)@filesize($databaseConfig) <= 0) {
                throw new UpdaterException('Konfigurasi database di folder aplikasi belum lengkap. Hubungi pengelola sistem.');
            }
        }

        foreach ($ops as $index => $op) {
            if ($op['type'] !== 'write') {
                continue;
            }
            $entryIndex = (int)$remoteFiles[$op['path']]['index'];
            $body = $zipArchive->getFromIndex($entryIndex);
            if (
                !is_string($body)
                || strlen($body) !== (int)$op['size']
                || !hash_equals($op['sha'], updater_git_blob_sha($body))
            ) {
                throw new UpdaterException('Berkas pembaruan tidak lolos verifikasi.');
            }
            updater_scan_malware($op['path'], $body);
            $stageFile = $workDir . DIRECTORY_SEPARATOR . $index . '.blob';
            if (@file_put_contents($stageFile, $body) === false) {
                throw new UpdaterException('Gagal menyimpan berkas pembaruan sementara.');
            }
            $ops[$index]['stage'] = $stageFile;
        }

        $zipArchive->close();
        $zipArchive = null;

        $version = date('YmdHi');
        if (count($ops) === 0) {
            return [
                'version' => $version,
                'written' => 0,
                'deleted' => 0,
                'total_files' => count($remoteFiles),
            ];
        }

        $activeScript = updater_active_script_relative($appRoot);
        if ($activeScript !== '') {
            $normalOps = [];
            $activeOps = [];
            foreach ($ops as $op) {
                if ($op['path'] === $activeScript) {
                    $activeOps[] = $op;
                } else {
                    $normalOps[] = $op;
                }
            }
            $ops = array_merge($normalOps, $activeOps);
        }

        foreach ($ops as $op) {
            if (!updater_replace_file($op['stage'], $op['target'])) {
                updater_log('Apply failed: ' . $op['path']);
                throw new UpdaterException('Gagal menerapkan pembaruan.');
            }
        }

        return [
            'version' => $version,
            'written' => $written,
            'deleted' => 0,
            'total_files' => count($remoteFiles),
        ];
    } catch (UpdaterException $e) {
        updater_log('Update failed: ' . $e->getMessage());
        throw $e;
    } catch (Throwable $e) {
        updater_log('Unexpected error: ' . $e->getMessage());
        throw new UpdaterException('Terjadi kesalahan saat memproses pembaruan.');
    } finally {
        if ($zipArchive instanceof ZipArchive) {
            @$zipArchive->close();
        }
        if ($workDir !== '') {
            updater_remove_tree($workDir);
        }
        @flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
