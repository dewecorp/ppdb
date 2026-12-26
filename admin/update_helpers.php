<?php

if (!defined('UPDATER_MAX_FILE_BYTES')) {
    define('UPDATER_MAX_FILE_BYTES', 10 * 1024 * 1024);
    define('UPDATER_MAX_UPDATE_BYTES', 50 * 1024 * 1024);
    define('UPDATER_MAX_UPDATE_FILES', 150);
    define('UPDATER_MAX_TREE_ENTRIES', 5000);
    define('UPDATER_BACKUP_KEEP', 3);
}

class UpdaterException extends RuntimeException
{
}

function updater_log(string $stateDir, string $message): void
{
    if ($stateDir === '' || !is_dir($stateDir) || !is_writable($stateDir)) {
        return;
    }

    $logFile = $stateDir . DIRECTORY_SEPARATOR . 'updater.log';
    if (is_file($logFile) && (int)@filesize($logFile) > 1024 * 1024) {
        @unlink($logFile);
    }

    $line = '[' . date('Y-m-d H:i:s') . '] ' . str_replace(["\r", "\n"], ' ', $message) . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

function updater_http_get(string $url, int $maxBytes): string
{
    $parts = @parse_url($url);
    $scheme = isset($parts['scheme']) ? strtolower((string)$parts['scheme']) : '';
    $host = isset($parts['host']) ? strtolower((string)$parts['host']) : '';
    $allowedHosts = ['api.github.com', 'raw.githubusercontent.com'];

    if (
        !$parts
        || $scheme !== 'https'
        || !in_array($host, $allowedHosts, true)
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

    $body = '';
    $tooLarge = false;
    $ch = curl_init($url);
    if ($ch === false) {
        throw new UpdaterException('Gagal menghubungi server pembaruan.');
    }

    $curlOptions = [
        CURLOPT_HTTPGET => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'PPDB-Updater/1.0',
        CURLOPT_HTTPHEADER => [
            'Accept: application/json, application/octet-stream;q=0.9, */*;q=0.5',
            'Cache-Control: no-cache',
        ],
        CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$body, &$tooLarge, $maxBytes) {
            $chunkLength = strlen($chunk);
            if (strlen($body) + $chunkLength > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $body .= $chunk;
            return $chunkLength;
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
    $detail = curl_error($ch);
    curl_close($ch);

    if ($tooLarge) {
        throw new UpdaterException('Ukuran data pembaruan melebihi batas yang diizinkan.');
    }
    if ($ok === false) {
        throw new UpdaterException('Gagal menghubungi server pembaruan.');
    }
    if ($status !== 200) {
        throw new UpdaterException('Server pembaruan mengembalikan respon yang tidak valid.');
    }

    return $body;
}

function updater_api_json(string $url, int $maxBytes): array
{
    $body = updater_http_get($url, $maxBytes);
    try {
        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        throw new UpdaterException('Respon server pembaruan tidak valid.');
    }
    if (!is_array($data)) {
        throw new UpdaterException('Respon server pembaruan tidak valid.');
    }

    return $data;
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
    if ($path === 'config.php') {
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

    $extension = strtolower((string)pathinfo($basename, PATHINFO_EXTENSION));
    $allowedExtensions = [
        'php', 'css', 'js', 'json', 'txt', 'html', 'htm', 'xml', 'svg',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
    ];

    return in_array($extension, $allowedExtensions, true);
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

function updater_read_state(string $stateDir): array
{
    $stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';
    if (!is_file($stateFile)) {
        return ['manifest' => [], 'version' => ''];
    }
    $raw = @file_get_contents($stateFile);
    if ($raw === false) {
        return ['manifest' => [], 'version' => ''];
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['manifest']) || !is_array($data['manifest'])) {
        return ['manifest' => [], 'version' => ''];
    }

    $manifest = [];
    foreach ($data['manifest'] as $path => $sha) {
        $normalized = updater_normalize_relative_path($path);
        if ($normalized === null || !updater_is_allowed_path($normalized)) {
            continue;
        }
        if (!is_string($sha) || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            continue;
        }
        $manifest[$normalized] = $sha;
    }

    return [
        'manifest' => $manifest,
        'version' => isset($data['version']) && is_string($data['version']) ? $data['version'] : '',
    ];
}

function updater_write_state(string $stateDir, string $version, array $manifest, array $meta = []): void
{
    $stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';
    $payload = array_merge($meta, [
        'version' => $version,
        'updated_at' => date('c'),
        'manifest' => $manifest,
    ]);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new UpdaterException('Gagal menyimpan status pembaruan.');
    }

    $tmp = $stateDir . DIRECTORY_SEPARATOR . '.state-' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        throw new UpdaterException('Gagal menyimpan status pembaruan.');
    }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $stateFile)) {
        @unlink($stateFile);
        if (!@rename($tmp, $stateFile)) {
            @unlink($tmp);
            throw new UpdaterException('Gagal menyimpan status pembaruan.');
        }
    }
}

function updater_prune_backups(string $backupsDir, string $currentBackupDir): void
{
    if (!is_dir($backupsDir)) {
        return;
    }
    $items = @scandir($backupsDir);
    if (!is_array($items)) {
        return;
    }

    $currentName = basename($currentBackupDir);
    $others = [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === $currentName) {
            continue;
        }
        $fullPath = $backupsDir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($fullPath) && !is_link($fullPath)) {
            $others[] = $item;
        }
    }
    rsort($others, SORT_STRING);
    $keepOthers = max(0, UPDATER_BACKUP_KEEP - 1);
    foreach ($others as $index => $item) {
        if ($index < $keepOthers) {
            continue;
        }
        updater_remove_tree($backupsDir . DIRECTORY_SEPARATOR . $item);
    }
}

function updater_run(string $appRoot, string $stateDir): array
{
    if (!is_dir($stateDir)) {
        updater_ensure_dir($stateDir);
    }
    if (!is_writable($stateDir)) {
        throw new UpdaterException('Folder penyimpanan pembaruan tidak dapat ditulis.');
    }

    $lockHandle = @fopen($stateDir . DIRECTORY_SEPARATOR . 'update.lock', 'c');
    if ($lockHandle === false) {
        throw new UpdaterException('Pembaruan tidak dapat dimulai.');
    }
    if (!@flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fclose($lockHandle);
        throw new UpdaterException('Pembaruan lain sedang berjalan. Coba lagi beberapa saat lagi.');
    }

    $workDir = '';
    try {
        $commitData = updater_api_json(
            'https://api.github.com/repos/dewecorp/ppdb/commits/master',
            4 * 1024 * 1024
        );
        $commitSha = isset($commitData['sha']) && is_string($commitData['sha']) ? strtolower($commitData['sha']) : '';
        if (preg_match('/^[0-9a-f]{40}$/', $commitSha) !== 1) {
            throw new UpdaterException('Data pembaruan tidak valid.');
        }

        $treeData = updater_api_json(
            'https://api.github.com/repos/dewecorp/ppdb/git/trees/' . $commitSha . '?recursive=1',
            4 * 1024 * 1024
        );
        if (!isset($treeData['tree']) || !is_array($treeData['tree']) || !empty($treeData['truncated'])) {
            throw new UpdaterException('Data pembaruan tidak valid.');
        }
        if (count($treeData['tree']) > UPDATER_MAX_TREE_ENTRIES) {
            throw new UpdaterException('Data pembaruan terlalu besar untuk diproses.');
        }

        $remoteFiles = [];
        foreach ($treeData['tree'] as $entry) {
            if (!is_array($entry) || ($entry['type'] ?? '') !== 'blob') {
                continue;
            }
            if (($entry['mode'] ?? '') !== '100644') {
                continue;
            }
            $path = updater_normalize_relative_path($entry['path'] ?? null);
            if ($path === null || !updater_is_allowed_path($path)) {
                continue;
            }
            $sha = isset($entry['sha']) && is_string($entry['sha']) ? strtolower($entry['sha']) : '';
            $size = isset($entry['size']) ? (int)$entry['size'] : -1;
            if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1 || $size < 0) {
                throw new UpdaterException('Data pembaruan tidak valid.');
            }
            if ($size > UPDATER_MAX_FILE_BYTES) {
                throw new UpdaterException('Ukuran berkas pembaruan terlalu besar.');
            }
            $remoteFiles[$path] = ['sha' => $sha, 'size' => $size];
        }
        if (count($remoteFiles) === 0) {
            throw new UpdaterException('Data pembaruan tidak valid.');
        }
        ksort($remoteFiles, SORT_STRING);

        $oldState = updater_read_state($stateDir);
        $oldStateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';
        $oldStateRaw = is_file($oldStateFile) ? @file_get_contents($oldStateFile) : null;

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

        foreach ($oldState['manifest'] as $path => $sha) {
            if (isset($remoteFiles[$path])) {
                continue;
            }
            $normalized = updater_normalize_relative_path($path);
            if ($normalized === null || !updater_is_allowed_path($normalized)) {
                continue;
            }
            $target = updater_target_path($appRoot, $normalized);
            if (!is_file($target) || is_link($target)) {
                continue;
            }
            if (!updater_local_matches($target, $sha, $normalized)) {
                continue;
            }
            $deleted++;
            if ($deleted > UPDATER_MAX_UPDATE_FILES) {
                throw new UpdaterException('Perubahan pembaruan terlalu besar untuk diterapkan sekaligus.');
            }
            $ops[] = [
                'type' => 'delete',
                'path' => $normalized,
                'target' => $target,
                'sha' => $sha,
            ];
        }

        $stageRoot = $stateDir . DIRECTORY_SEPARATOR . 'work';
        updater_remove_tree($stageRoot);
        updater_ensure_dir($stageRoot);
        $workDir = $stageRoot . DIRECTORY_SEPARATOR . 'run-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        updater_ensure_dir($workDir);

        foreach ($ops as $index => $op) {
            if ($op['type'] !== 'write') {
                continue;
            }
            $url = 'https://raw.githubusercontent.com/dewecorp/ppdb/' . $commitSha . '/' . implode(
                '/',
                array_map('rawurlencode', explode('/', $op['path']))
            );
            $body = updater_http_get($url, UPDATER_MAX_FILE_BYTES);
            if (strlen($body) !== (int)$op['size'] || !hash_equals($op['sha'], updater_git_blob_sha($body))) {
                throw new UpdaterException('Berkas pembaruan tidak lolos verifikasi.');
            }
            $stageFile = $workDir . DIRECTORY_SEPARATOR . $index . '.blob';
            if (@file_put_contents($stageFile, $body) === false) {
                throw new UpdaterException('Gagal menyimpan berkas pembaruan sementara.');
            }
            $ops[$index]['stage'] = $stageFile;
        }

        if (count($ops) === 0) {
            $version = date('YmdHi');
            updater_write_state($stateDir, $version, array_map(function ($fileInfo) {
                return $fileInfo['sha'];
            }, $remoteFiles), ['commit' => $commitSha]);
            return [
                'version' => $version,
                'commit' => $commitSha,
                'written' => 0,
                'deleted' => 0,
                'total_files' => count($remoteFiles),
            ];
        }

        $backupsDir = $stateDir . DIRECTORY_SEPARATOR . 'backups';
        updater_ensure_dir($backupsDir);
        $backupDir = $backupsDir . DIRECTORY_SEPARATOR . 'backup-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        updater_ensure_dir($backupDir . DIRECTORY_SEPARATOR . 'files');

        $backupMeta = [
            'created_at' => date('c'),
            'version' => $commitSha,
            'operations' => [],
        ];
        foreach ($ops as $index => $op) {
            $backupFile = $backupDir . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $op['path']);
            $hadFile = is_file($op['target']) && !is_link($op['target']);
            if ($hadFile) {
                updater_ensure_dir(dirname($backupFile));
                if (!@copy($op['target'], $backupFile)) {
                    throw new UpdaterException('Gagal mencadangkan berkas sebelum pembaruan.');
                }
                $ops[$index]['had_file'] = true;
                $ops[$index]['backup_file'] = $backupFile;
            } else {
                $ops[$index]['had_file'] = false;
            }
            $backupMeta['operations'][] = [
                'path' => $op['path'],
                'type' => $op['type'],
                'had_file' => $hadFile,
            ];
        }
        @file_put_contents(
            $backupDir . DIRECTORY_SEPARATOR . 'meta.json',
            json_encode($backupMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );

        $applied = [];
        try {
            foreach ($ops as $index => $op) {
                if ($op['type'] === 'write') {
                    $target = $op['target'];
                    updater_ensure_dir(dirname($target));
                    $tmpTarget = dirname($target) . DIRECTORY_SEPARATOR
                        . '.ppdb-upd-' . bin2hex(random_bytes(8)) . '.tmp';
                    if (!@copy($op['stage'], $tmpTarget)) {
                        throw new UpdaterException('Gagal menerapkan berkas pembaruan.');
                    }
                    @chmod($tmpTarget, 0644);
                    if (!@rename($tmpTarget, $target)) {
                        if (is_file($target) && @unlink($target) && @rename($tmpTarget, $target)) {
                            // Berhasil setelah mengganti berkas lama.
                        } else {
                            @unlink($tmpTarget);
                            throw new UpdaterException('Gagal menerapkan berkas pembaruan.');
                        }
                    }
                    $applied[$index] = true;
                } else {
                    if (is_file($op['target']) && !@unlink($op['target'])) {
                        throw new UpdaterException('Gagal menghapus berkas lama pembaruan.');
                    }
                    $applied[$index] = true;
                }
            }

            $version = date('YmdHi');
            updater_write_state($stateDir, $version, array_map(function ($fileInfo) {
                return $fileInfo['sha'];
            }, $remoteFiles), ['commit' => $commitSha]);
        } catch (Throwable $applyError) {
            $rollbackFailed = false;
            foreach ($ops as $index => $op) {
                try {
                    if (!empty($op['had_file'])) {
                        updater_ensure_dir(dirname($op['target']));
                        if (!@copy($op['backup_file'], $op['target'])) {
                            $rollbackFailed = true;
                        }
                    } elseif (isset($applied[$index]) && is_file($op['target'])) {
                        if (!@unlink($op['target'])) {
                            $rollbackFailed = true;
                        }
                    }
                } catch (Throwable $rollbackError) {
                    $rollbackFailed = true;
                }
            }

            if ($oldStateRaw !== null) {
                @file_put_contents($oldStateFile, $oldStateRaw, LOCK_EX);
            } else {
                @unlink($oldStateFile);
            }

            updater_log($stateDir, 'Apply failed: ' . $applyError->getMessage());
            if ($rollbackFailed) {
                throw new UpdaterException('Pembaruan gagal dan pemulihan otomatis tidak lengkap. Hubungi pengelola server.');
            }
            throw new UpdaterException('Gagal menerapkan pembaruan. Perubahan telah dikembalikan ke kondisi sebelumnya.');
        }

        updater_prune_backups($backupsDir, $backupDir);

        return [
            'version' => $version,
            'commit' => $commitSha,
            'written' => $written,
            'deleted' => $deleted,
            'total_files' => count($remoteFiles),
        ];
    } catch (UpdaterException $e) {
        updater_log($stateDir, 'Update failed: ' . $e->getMessage());
        throw $e;
    } catch (Throwable $e) {
        updater_log($stateDir, 'Unexpected error: ' . $e->getMessage());
        throw new UpdaterException('Terjadi kesalahan saat memproses pembaruan.');
    } finally {
        if ($workDir !== '') {
            updater_remove_tree($workDir);
        }
        if (is_dir($stateDir . DIRECTORY_SEPARATOR . 'work')) {
            @rmdir($stateDir . DIRECTORY_SEPARATOR . 'work');
        }
        @flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
