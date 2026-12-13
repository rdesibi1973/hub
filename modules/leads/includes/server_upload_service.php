<?php
/**
 * server_upload_service.php — large files of the BlueHost account (mailbox backups) copied straight to Dropbox.
 * Agent API server_file_to_dropbox / server_file_to_dropbox_status / server_file_delete; worker: cron_booking_gate.php
 * (cron-job.org, every minute), after its reply.
 *
 * One job per file in dropbox_upload_jobs. The worker sends SFU_CHUNK pieces through a Dropbox upload session for about
 * SFU_TICK_SECONDS per run and saves session + offset after each piece, so a multi-GB file goes on over many runs:
 *   queued → uploading → verifying → done | failed
 * verifying = size and content_hash in Dropbox against the bytes read here (SHA-256 of each 4 MB block, then of the
 * digests; computed while sending, kept in block_hashes). A source that changes during the job fails it.
 *
 * Only files below SERVER_FILE_BASES (no "..", no symlinks) and only to SERVER_FILE_DBX_ROOTS; both can be defined in
 * includes/config.php as arrays. Nothing is run in a shell. The server copy is deleted only by sfu_delete_source().
 */

require_once __DIR__ . '/../dropbox_helper.php';
require_once __DIR__ . '/../../memo/memo_lib.php';

const SFU_BLOCK        = 4 * 1024 * 1024;    // Dropbox content_hash block
const SFU_CHUNK        = 8 * SFU_BLOCK;      // 32 MB per request (multiple of 4 MB, Dropbox limit 150 MB)
const SFU_TICK_SECONDS = 40;                 // a run starts no new piece after this
const SFU_HTTP_TIMEOUT = 100;                // below BlueHost's ~2 min MySQL idle limit
const SFU_MAX_ERRORS   = 20;                 // temporary errors in a row before the job fails
const SFU_MAX_RESTARTS = 3;                  // upload session lost: from 0 again
const SFU_MAX_FILES    = 50;                 // per call
const SFU_ACTIVE       = "('queued','uploading','verifying')";

function sfu_bases(): array {
    return defined('SERVER_FILE_BASES') ? (array)SERVER_FILE_BASES : ['/home4/savannp5/mail-backup-*'];
}

function sfu_dbx_roots(): array {
    return defined('SERVER_FILE_DBX_ROOTS') ? (array)SERVER_FILE_DBX_ROOTS : ['/Archive/'];
}

function sfu_now(int $plus = 0): string { return date('Y-m-d H:i:s', time() + $plus); }

function sfu_schema(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS dropbox_upload_jobs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        batch VARCHAR(16) NOT NULL,
        src_path VARCHAR(500) NOT NULL,
        src_size BIGINT NOT NULL,
        src_mtime BIGINT NOT NULL,
        dest_path VARCHAR(500) NOT NULL,
        overwrite TINYINT NOT NULL DEFAULT 0,
        delete_source TINYINT NOT NULL DEFAULT 0,
        status VARCHAR(12) NOT NULL DEFAULT 'queued',
        session_id VARCHAR(255) NULL,
        sent BIGINT NOT NULL DEFAULT 0,
        block_hashes MEDIUMTEXT NULL,
        content_hash VARCHAR(64) NULL,
        dropbox_hash VARCHAR(64) NULL,
        dropbox_size BIGINT NULL,
        errors INT NOT NULL DEFAULT 0,
        restarts INT NOT NULL DEFAULT 0,
        retry_at DATETIME NULL,
        error VARCHAR(1000) NULL,
        created_by VARCHAR(60) NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        finished_at DATETIME NULL,
        source_deleted_at DATETIME NULL,
        memo_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

// ── Paths ────────────────────────────────────────────────────────────────────

/** Segments of a relative path, or an exception: no absolute path, "..", backslash, control character. */
function sfu_segments(string $rel): array {
    if ($rel === '' || $rel[0] === '/' || preg_match('/[\x00-\x1f\x7f\\\\]/', $rel)) throw new InvalidArgumentException('not a relative path', 400);
    $seg = explode('/', $rel);
    foreach ($seg as $s) if ($s === '' || $s === '.' || $s === '..') throw new InvalidArgumentException('not a relative path', 400);
    return $seg;
}

/**
 * A path relative to the account's home ("mail-backup-2026-12/micky.zip") → its real path, if it is below an allowed
 * base. The resolved path must be the one asked for, so any symlink on the way is refused.
 */
function sfu_real(string $rel): string {
    $seg = sfu_segments($rel);
    foreach (sfu_bases() as $pattern) {
        if (!fnmatch(basename($pattern), $seg[0], FNM_PERIOD)) continue;
        $home = realpath(dirname($pattern));
        if ($home === false) continue;
        $real = realpath($home . '/' . $rel);
        if ($real === false) throw new InvalidArgumentException('not found on the server', 404);
        $norm = fn(string $p): string => rtrim(str_replace('\\', '/', $p), '/');
        if ($norm($real) !== $norm($home) . '/' . $rel) throw new InvalidArgumentException('outside the allowed server folders', 403);
        return $real;
    }
    throw new InvalidArgumentException('outside the allowed server folders', 403);
}

/** [real path, size, mtime] of an allowed source file. */
function sfu_source(string $rel): array {
    if (count(sfu_segments($rel)) < 2) throw new InvalidArgumentException('give a file inside an allowed folder', 400);
    clearstatcache();
    $real = sfu_real($rel);
    if (!is_file($real) || !is_readable($real)) throw new InvalidArgumentException('not a readable file', 400);
    return [$real, (int)filesize($real), (int)filemtime($real)];
}

/** files[] or dir + pattern → relative paths. */
function sfu_files(array $in): array {
    if (!empty($in['files'])) {
        $files = [];
        foreach ((array)$in['files'] as $f) {
            if (!is_string($f)) throw new InvalidArgumentException('files[] must be a list of paths', 400);
            $files[] = trim($f);
        }
    } else {
        $dir = trim((string)($in['dir'] ?? ''), " /");
        $pattern = trim((string)($in['pattern'] ?? ''));
        if ($dir === '' || $pattern === '') throw new InvalidArgumentException('files[] (or dir + pattern) is required', 400);
        if (strpbrk($pattern, '/\\') !== false) throw new InvalidArgumentException('pattern is a file name pattern, e.g. *.zip', 400);
        try { $real = sfu_real($dir); }
        catch (InvalidArgumentException $e) { throw new InvalidArgumentException("dir: " . $e->getMessage(), $e->getCode()); }
        if (!is_dir($real)) throw new InvalidArgumentException('dir: not a folder', 400);
        $files = [];
        foreach (scandir($real) ?: [] as $n) {
            if (fnmatch($pattern, $n, FNM_PERIOD) && is_file($real . '/' . $n)) $files[] = $dir . '/' . $n;
        }
        if (!$files) throw new InvalidArgumentException('no file matches ' . $pattern . ' in ' . $dir, 404);
    }
    $files = array_values(array_unique($files));
    if (count($files) > SFU_MAX_FILES) throw new InvalidArgumentException('at most ' . SFU_MAX_FILES . ' files per call', 400);
    return $files;
}

function sfu_dest_folder(string $dest): string {
    $dest = rtrim(trim($dest), '/');
    if ($dest === '') throw new InvalidArgumentException('dest_folder is required', 400);
    $ok = false;
    foreach (sfu_dbx_roots() as $root) if (strpos($dest . '/', rtrim($root, '/') . '/') === 0) $ok = true;
    if (!$ok) throw new InvalidArgumentException('dest_folder must be in ' . implode(' or ', sfu_dbx_roots()), 403);
    try { sfu_segments(substr($dest, 1)); } catch (InvalidArgumentException $e) { throw new InvalidArgumentException('dest_folder is not a valid path', 400); }
    if (preg_match('/[<>:"|?*]/', $dest)) throw new InvalidArgumentException('dest_folder is not a valid path', 400);
    return $dest;
}

// ── Dropbox ──────────────────────────────────────────────────────────────────

if (!function_exists('sfu_http')) {   // replaced in tools/tests/server_upload_test.php
    /** POST to Dropbox → [HTTP code (0 = network), raw body, Retry-After seconds]. */
    function sfu_http(string $url, array $headers, string $body): array {
        $retry = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => SFU_HTTP_TIMEOUT,
            CURLOPT_HTTPHEADER     => array_merge($headers, ['Expect:']),
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retry) {
                if (stripos($line, 'retry-after:') === 0) $retry = (int)trim(substr($line, 12));
                return strlen($line);
            },
        ]);
        $raw  = curl_exec($ch);
        $code = $raw === false ? 0 : (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false) $raw = curl_error($ch);
        curl_close($ch);
        return [$code, (string)$raw, $retry];
    }
}

/** A Dropbox error worth trying again later (network, token, rate limit, 5xx). */
class SfuTemporary extends RuntimeException {
    public int $retryAfter = 0;
}

/**
 * upload_session/* (bytes in the body) or an RPC endpoint → ['ok' => bool, 'data' => decoded body, 'error' => error_summary].
 * Only endpoint errors (409) come back as ok = false; temporary ones and any other code are exceptions.
 */
function sfu_dbx(string $token, string $endpoint, array $arg, ?string $bytes = null): array {
    $h = ['Authorization: Bearer ' . $token];
    if ($bytes === null) {
        [$code, $raw, $retry] = sfu_http('https://api.dropboxapi.com/2/' . $endpoint, array_merge($h, ['Content-Type: application/json']), json_encode($arg));
    } else {
        $h[] = 'Content-Type: application/octet-stream';
        $h[] = 'Dropbox-API-Arg: ' . json_encode($arg);
        [$code, $raw, $retry] = sfu_http('https://content.dropboxapi.com/2/' . $endpoint, $h, $bytes);
    }
    $data = json_decode($raw, true);
    $data = is_array($data) ? $data : [];
    if ($code === 200) return ['ok' => true, 'data' => $data, 'error' => ''];
    $msg = "Dropbox $endpoint HTTP $code: " . mb_substr((string)($data['error_summary'] ?? $raw), 0, 300);
    if ($code === 0 || $code === 401 || $code === 429 || $code >= 500) {
        $e = new SfuTemporary($msg);
        $e->retryAfter = max($retry, (int)($data['error']['retry_after'] ?? 0));
        throw $e;
    }
    if ($code !== 409) throw new RuntimeException($msg);
    return ['ok' => false, 'data' => $data, 'error' => (string)($data['error_summary'] ?? $raw)];
}

/** ['tag', 'size', 'hash'] of a Dropbox path, null if nothing is there. */
function sfu_dbx_meta(string $token, string $path): ?array {
    $r = sfu_dbx($token, 'files/get_metadata', ['path' => $path]);
    if ($r['ok']) {
        return ['tag' => (string)($r['data']['.tag'] ?? ''), 'size' => (int)($r['data']['size'] ?? 0), 'hash' => (string)($r['data']['content_hash'] ?? '')];
    }
    if (stripos($r['error'], 'not_found') !== false) return null;
    throw new RuntimeException('Dropbox files/get_metadata: ' . $r['error']);
}

// ── Jobs ─────────────────────────────────────────────────────────────────────

function sfu_chunks(int $size): int { return max(1, (int)ceil($size / SFU_CHUNK)); }

/**
 * What a call would copy: one row per file {file, ok, code?, error?, size, mtime, dest_path, dest_exists, dest_size, chunks}.
 * A file with a problem does not stop the others.
 */
function sfu_plan(PDO $db, array $in, string $token): array {
    sfu_schema($db);
    $dest = sfu_dest_folder((string)($in['dest_folder'] ?? ''));
    $overwrite = filter_var($in['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $active = $db->prepare("SELECT id FROM dropbox_upload_jobs WHERE status IN " . SFU_ACTIVE . " AND (dest_path = ? OR src_path = ?) LIMIT 1");
    $rows = [];
    $seen = [];
    foreach (sfu_files($in) as $rel) {
        $row = ['file' => $rel, 'ok' => false];
        try {
            [, $size, $mtime] = sfu_source($rel);
            $path = $dest . '/' . basename($rel);
            $row += ['size' => $size, 'mtime' => date('Y-m-d H:i:s', $mtime), 'mtime_ts' => $mtime, 'dest_path' => $path, 'chunks' => sfu_chunks($size)];
            $meta = sfu_dbx_meta($token, $path);
            $row += ['dest_exists' => $meta !== null, 'dest_size' => $meta && $meta['tag'] === 'file' ? $meta['size'] : null];
            $active->execute([$path, $rel]);
            $job = (int)$active->fetchColumn();
            $active->closeCursor();
            if ($job) throw new InvalidArgumentException("job $job is already copying it", 409);
            if (isset($seen[mb_strtolower($path)])) throw new InvalidArgumentException('another file of this call has the same name', 409);
            if ($meta && $meta['tag'] !== 'file') throw new InvalidArgumentException('a folder with that name is in Dropbox', 409);
            if ($meta && !$overwrite) throw new InvalidArgumentException('already in Dropbox (overwrite: true to replace it)', 409);
            $seen[mb_strtolower($path)] = true;
            $row['ok'] = true;
        } catch (InvalidArgumentException $e) {
            $row['code']  = $e->getCode() ?: 400;
            $row['error'] = $e->getMessage();
        }
        $rows[] = $row;
    }
    return $rows;
}

/** Queue the ok rows of sfu_plan() → job ids. */
function sfu_queue(PDO $db, array $rows, array $in, string $user): array {
    $batch = bin2hex(random_bytes(6));
    $now = sfu_now();
    $ins = $db->prepare("INSERT INTO dropbox_upload_jobs (batch, src_path, src_size, src_mtime, dest_path, overwrite, delete_source, created_by, created_at, updated_at)
                         VALUES (?,?,?,?,?,?,?,?,?,?)");
    $ids = [];
    foreach ($rows as $r) {
        if (!$r['ok']) continue;
        $ins->execute([$batch, $r['file'], $r['size'], $r['mtime_ts'], $r['dest_path'],
                       filter_var($in['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                       filter_var($in['delete_source_after_verify'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                       mb_substr($user, 0, 60), $now, $now]);
        $ids[] = (int)$db->lastInsertId();
    }
    return $ids;
}

function sfu_set(PDO $db, array &$job, array $f): void {
    $f['updated_at'] = sfu_now();
    $db->prepare("UPDATE dropbox_upload_jobs SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($f))) . " WHERE id = ?")
       ->execute([...array_values($f), $job['id']]);
    $job = array_merge($job, $f);
}

function sfu_fail(PDO $db, array &$job, string $why): void {
    sfu_set($db, $job, ['status' => 'failed', 'error' => mb_substr($why, 0, 1000), 'finished_at' => sfu_now(), 'retry_at' => null]);
}

/** Session expired (about 7 days) or out of step: from 0 again, at most SFU_MAX_RESTARTS times. */
function sfu_restart(PDO $db, array &$job, string $why): void {
    if ((int)$job['restarts'] >= SFU_MAX_RESTARTS) { sfu_fail($db, $job, 'Upload restarted ' . SFU_MAX_RESTARTS . ' times: ' . $why); return; }
    sfu_set($db, $job, ['status' => 'queued', 'session_id' => null, 'sent' => 0, 'block_hashes' => '', 'restarts' => (int)$job['restarts'] + 1,
                        'error' => mb_substr('Restarted from 0: ' . $why, 0, 1000)]);
}

/** Dropbox content_hash from the hex digests of the 4 MB blocks. */
function sfu_content_hash(string $blockHex): string { return hash('sha256', (string)hex2bin($blockHex)); }

/** One step of a job: open the session, send one piece, finish, or verify. */
function sfu_step(PDO $db, string $token, array &$job): void {
    $size = (int)$job['src_size'];
    $sent = (int)$job['sent'];

    if ($job['status'] === 'verifying') {
        $m = sfu_dbx_meta($token, $job['dest_path']);
        if (!$m) { sfu_fail($db, $job, 'Uploaded, but the file is not in Dropbox any more.'); return; }
        $f = ['dropbox_size' => $m['size'], 'dropbox_hash' => $m['hash']];
        if ($m['size'] !== $size || !hash_equals((string)$job['content_hash'], $m['hash'])) {
            sfu_set($db, $job, $f);
            sfu_fail($db, $job, "Size or hash in Dropbox differs from the server file (Dropbox {$m['size']} bytes, server $size).");
            return;
        }
        sfu_set($db, $job, $f + ['status' => 'done', 'finished_at' => sfu_now(), 'error' => null, 'errors' => 0, 'retry_at' => null]);
        if ((int)$job['delete_source'] === 1) {
            $why = sfu_delete_source($db, $token, $job, true);
            if ($why !== null) sfu_set($db, $job, ['error' => 'Copied, but the server file was not deleted: ' . $why]);
        }
        return;
    }

    try { [$real, $nowSize, $nowMtime] = sfu_source($job['src_path']); }
    catch (InvalidArgumentException $e) { sfu_fail($db, $job, 'Server file: ' . $e->getMessage()); return; }
    if ($nowSize !== $size || $nowMtime !== (int)$job['src_mtime']) {
        sfu_fail($db, $job, "The server file changed during the copy ($size → $nowSize bytes, saved " . date('Y-m-d H:i:s', $nowMtime) . '). Start it again.');
        return;
    }

    if ($job['status'] === 'queued') {
        $r = sfu_dbx($token, 'files/upload_session/start', ['close' => false], '');
        if (!$r['ok'] || empty($r['data']['session_id'])) throw new RuntimeException('Dropbox upload_session/start: ' . $r['error']);
        sfu_set($db, $job, ['status' => 'uploading', 'session_id' => $r['data']['session_id'], 'sent' => 0, 'block_hashes' => '', 'errors' => 0, 'retry_at' => null]);
        return;
    }

    $cursor = ['session_id' => $job['session_id'], 'offset' => $sent];
    if ($sent < $size) {
        $len = min(SFU_CHUNK, $size - $sent);
        $bytes = file_get_contents($real, false, null, $sent, $len);
        if ($bytes === false || strlen($bytes) !== $len) throw new SfuTemporary("Server file: could not read $len bytes at $sent");
        $hex = '';
        for ($i = 0; $i < $len; $i += SFU_BLOCK) $hex .= hash('sha256', substr($bytes, $i, SFU_BLOCK));
        $r = sfu_dbx($token, 'files/upload_session/append_v2', ['cursor' => $cursor, 'close' => false], $bytes);
        unset($bytes);
        if (!$r['ok']) {
            // The piece had arrived but the reply (or our save) was lost: Dropbox is already at the end of it.
            $at = $r['data']['error']['correct_offset'] ?? $r['data']['error']['lookup_failed']['correct_offset'] ?? null;
            if ($at === null || (int)$at !== $sent + $len) {
                if ($at !== null || preg_match('/not_found|closed/', $r['error'])) { sfu_restart($db, $job, $r['error']); return; }
                throw new RuntimeException('Dropbox append_v2: ' . $r['error']);
            }
        }
        sfu_set($db, $job, ['sent' => $sent + $len, 'block_hashes' => $job['block_hashes'] . $hex, 'errors' => 0, 'retry_at' => null, 'error' => null]);
        return;
    }

    $hash = sfu_content_hash((string)$job['block_hashes']);
    $r = sfu_dbx($token, 'files/upload_session/finish', ['cursor' => $cursor, 'commit' => [
        'path' => $job['dest_path'], 'mode' => (int)$job['overwrite'] === 1 ? 'overwrite' : 'add', 'autorename' => false, 'mute' => true,
    ]], '');
    if (!$r['ok']) {
        // A finish whose reply was lost leaves the file there: same content = it is ours, go on to verify.
        $m = sfu_dbx_meta($token, $job['dest_path']);
        if (!$m || $m['tag'] !== 'file' || $m['size'] !== $size || $m['hash'] !== $hash) {
            if (strpos($r['error'], 'lookup_failed') === 0) { sfu_restart($db, $job, $r['error']); return; }
            sfu_fail($db, $job, strpos($r['error'], 'path/conflict') === 0
                ? 'A file with that name appeared in Dropbox during the copy (overwrite: true to replace it).' : 'Dropbox finish: ' . $r['error']);
            return;
        }
    }
    sfu_set($db, $job, ['status' => 'verifying', 'content_hash' => $hash, 'errors' => 0, 'retry_at' => null, 'error' => null]);
}

/**
 * Delete the server copy of a done job. Checked again now: same file on the server (size, mtime), same size and hash in
 * Dropbox. → null when deleted (or deletable, without $go), else the reason.
 */
function sfu_delete_source(PDO $db, string $token, array &$job, bool $go): ?string {
    if ($job['status'] !== 'done' || !$job['content_hash'] || $job['content_hash'] !== $job['dropbox_hash']) return 'the copy is not verified (status ' . $job['status'] . ')';
    if ($job['source_deleted_at']) return 'already deleted on ' . $job['source_deleted_at'];
    try { [$real, $size, $mtime] = sfu_source($job['src_path']); }
    catch (InvalidArgumentException $e) { return $e->getMessage(); }
    if ($size !== (int)$job['src_size'] || $mtime !== (int)$job['src_mtime']) return 'the server file changed after the copy';
    try { $m = sfu_dbx_meta($token, $job['dest_path']); }
    catch (RuntimeException $e) { return $e->getMessage(); }
    if (!$m || $m['size'] !== $size || $m['hash'] !== $job['content_hash']) return 'the copy is not in Dropbox any more, or it changed';
    if (!$go) return null;
    if (!@unlink($real)) return 'the server refused to delete it';
    sfu_set($db, $job, ['source_deleted_at' => sfu_now()]);
    return null;
}

// ── Worker ───────────────────────────────────────────────────────────────────

/** Jobs to work on, or results not in the memo yet. */
function sfu_pending(PDO $db): int {
    sfu_schema($db);
    return (int)$db->query("SELECT COUNT(*) FROM dropbox_upload_jobs WHERE status IN " . SFU_ACTIVE . " OR memo_at IS NULL")->fetchColumn();
}

/** One worker run: the oldest job first, piece by piece, until the budget is over. One run at a time (file lock). $token: tests only. */
function sfu_tick(PDO $db, int $budget = SFU_TICK_SECONDS, ?string $token = null): array {
    sfu_schema($db);
    $out = ['steps' => 0, 'errors' => []];
    $lock = fopen(sys_get_temp_dir() . '/hub_server_upload.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return $out + ['busy' => true];
    try {
        $t0 = microtime(true);
        while (microtime(true) - $t0 < $budget) {
            $st = $db->prepare("SELECT * FROM dropbox_upload_jobs WHERE status IN " . SFU_ACTIVE . " AND (retry_at IS NULL OR retry_at <= ?) ORDER BY id LIMIT 1");
            $st->execute([sfu_now()]);
            $job = $st->fetch(PDO::FETCH_ASSOC);
            $st->closeCursor();
            if (!$job) break;
            try {
                if ($token === null) {
                    try { $token = dropbox_get_access_token(); } catch (RuntimeException $e) { throw new SfuTemporary($e->getMessage()); }
                }
                sfu_step($db, $token, $job);
                $out['steps']++;
            } catch (SfuTemporary $e) {
                $n = (int)$job['errors'] + 1;
                $out['errors'][] = "job {$job['id']}: " . $e->getMessage();
                if ($n >= SFU_MAX_ERRORS) sfu_fail($db, $job, "$n errors in a row, last: " . $e->getMessage());
                else sfu_set($db, $job, ['errors' => $n, 'error' => mb_substr($e->getMessage(), 0, 1000), 'retry_at' => sfu_now(max($e->retryAfter, min(600, 30 * $n)))]);
            } catch (PDOException $e) {
                throw $e;   // database gone: the saved offset is the truth, the next run goes on from there
            } catch (Throwable $e) {
                $out['errors'][] = "job {$job['id']}: " . $e->getMessage();
                sfu_fail($db, $job, $e->getMessage());
            }
        }
        sfu_memos($db);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $out;
}

// ── Memo ─────────────────────────────────────────────────────────────────────

/** When a call's files are all finished, or one failed: the day's memo (ext_key server-to-dropbox-<date>) on Roberto's board. */
function sfu_memos(PDO $db): void {
    $days = [];
    $rows = $db->query("SELECT id, batch, status, created_at FROM dropbox_upload_jobs WHERE memo_at IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    $open = [];
    foreach ($rows as $r) if (!in_array($r['status'], ['done', 'failed'], true)) $open[$r['batch']] = true;
    foreach ($rows as $r) {
        if ($r['status'] === 'failed' || ($r['status'] === 'done' && !isset($open[$r['batch']]))) $days[substr($r['created_at'], 0, 10)][] = (int)$r['id'];
    }
    foreach ($days as $day => $ids) {
        sfu_memo_write($db, $day);
        $db->prepare("UPDATE dropbox_upload_jobs SET memo_at = ? WHERE id IN (" . implode(',', $ids) . ")")->execute([sfu_now()]);
    }
}

function sfu_size(int $bytes): string {
    return $bytes >= 1e9 ? number_format($bytes / 1e9, 2) . ' GB' : number_format($bytes / 1e6, 1) . ' MB';
}

function sfu_memo_write(PDO $db, string $day): void {
    memo_schema($db);
    $owner = memo_owner($db);
    if (!$owner) { error_log('server_upload: no AGENT_MEMO_USER, memo not written'); return; }
    $st = $db->prepare("SELECT * FROM dropbox_upload_jobs WHERE created_at >= ? AND created_at <= ? ORDER BY id");
    $st->execute([$day . ' 00:00:00', $day . ' 23:59:59']);
    $n = ['done' => 0, 'failed' => 0, 'open' => 0];
    $lines = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $n[isset($n[$j['status']]) ? $j['status'] : 'open']++;
        $what = $j['status'] === 'done' ? 'copied, size and hash checked' . ($j['source_deleted_at'] ? ', server copy deleted' : ', server copy still there')
              : ($j['status'] === 'failed' ? 'FAILED' : 'still copying');
        $lines[] = $j['src_path'] . ' (' . sfu_size((int)$j['src_size']) . ') → ' . $j['dest_path'] . ': ' . $what . ($j['error'] ? '. ' . $j['error'] : '');
    }
    $title = "Server files to Dropbox: {$n['done']} copied" . ($n['failed'] ? ", {$n['failed']} FAILED" : '') . ($n['open'] ? ", {$n['open']} still copying" : '');
    $body = memo_text_to_html(implode("\n", $lines));
    $key = 'server-to-dropbox-' . $day;
    $now = sfu_now();
    $cur = $db->prepare("SELECT id FROM memos WHERE user_id = ? AND ext_key = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
    $cur->execute([$owner['id'], $key]);
    $id = (int)$cur->fetchColumn();
    $cur->closeCursor();
    $prio = $n['failed'] ? 'high' : 'normal';
    if ($id) {
        $db->prepare("UPDATE memos SET title = ?, body = ?, priority = ?, status = 'open', updated_at = ? WHERE id = ?")->execute([$title, $body, $prio, $now, $id]);
    } else {
        $db->prepare("INSERT INTO memos (user_id, title, body, type, status, priority, pinned, color, due_date, reminder_at, reminder_emails,
                          reminder_sent, recur_rule, sort_order, source, ext_key, created_at, updated_at)
                      VALUES (?, ?, ?, 'todo', 'open', ?, 0, NULL, ?, NULL, NULL, 0, 'none', 0, 'hub', ?, ?, ?)")
           ->execute([$owner['id'], $title, $body, $prio, date('Y-m-d'), $key, $now, $now]);
    }
}

// ── Status ───────────────────────────────────────────────────────────────────

function sfu_job_out(array $j): array {
    $size = (int)$j['src_size'];
    $sent = in_array($j['status'], ['verifying', 'done'], true) ? $size : (int)$j['sent'];
    return [
        'job_id' => (int)$j['id'], 'status' => $j['status'], 'file' => $j['src_path'], 'dropbox_path' => $j['dest_path'],
        'bytes_sent' => $sent, 'bytes_total' => $size, 'percent' => $size > 0 ? round(100 * $sent / $size, 1) : ($j['status'] === 'done' ? 100.0 : 0.0),
        'dropbox_size' => $j['dropbox_size'] !== null ? (int)$j['dropbox_size'] : null,
        'content_hash' => $j['content_hash'], 'content_hash_match' => $j['dropbox_hash'] !== null ? $j['content_hash'] === $j['dropbox_hash'] : null,
        'error' => $j['error'], 'errors_in_a_row' => (int)$j['errors'], 'retry_at' => $j['retry_at'], 'restarts' => (int)$j['restarts'],
        'overwrite' => (bool)$j['overwrite'], 'delete_source_after_verify' => (bool)$j['delete_source'], 'source_deleted_at' => $j['source_deleted_at'],
        'created_by' => $j['created_by'], 'created_at' => $j['created_at'], 'updated_at' => $j['updated_at'], 'finished_at' => $j['finished_at'],
    ];
}

/** Jobs by id (in that order missing ones left out), or the most recent ones. */
function sfu_jobs(PDO $db, array $ids = [], int $limit = 30): array {
    sfu_schema($db);
    $ids = array_values(array_filter(array_map('intval', $ids)));
    return $db->query("SELECT * FROM dropbox_upload_jobs" . ($ids ? " WHERE id IN (" . implode(',', $ids) . ")" : '') . " ORDER BY id DESC LIMIT " . max(1, min(200, $limit)))
              ->fetchAll(PDO::FETCH_ASSOC);
}
