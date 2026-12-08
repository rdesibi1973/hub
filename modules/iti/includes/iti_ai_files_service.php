<?php
/**
 * iti_ai_files_service.php — Dropbox files for the Program-with-AI worker when it runs in the cloud (5 Dec 2026).
 *
 * On Roberto's PCs the worker reads C:\Dropbox directly; the cloud fallback (GitHub Actions, tools/ai_program_cloud.sh)
 * has no Dropbox, so it goes through the Hub's own Dropbox token, and only to two places:
 *   - contracts  /000_Contracts (read only: list folders / files, get a file);
 *   - calc       the request folder of a job the worker is WORKING on: list the Calcs, get one, put one back
 *                (only an existing *Calc*.xlsx, never a new name; optimistic on its Dropbox rev);
 *   - partner    a partner trip (8 Dec 2026): the partner's program / price (mail or invoice) the seller gave for the
 *                WORKING job (spec.partner program_doc / price_doc only; read only).
 * Agent API action ai_files (agent_api.php stays thin). Bytes travel as base64; the audit log keeps names and sizes only.
 */

require_once __DIR__ . '/iti_ai_job_service.php';

const AIF_CONTRACTS_ROOT = '/000_Contracts';
const AIF_MAX_BYTES      = 20 * 1024 * 1024;   // a contract PDF / Calc larger than this is refused
const AIF_CONTRACT_EXT   = ['pdf', 'xlsx', 'xls', 'docx', 'doc', 'txt', 'csv'];

/** Dropbox token of the Hub (leads/dropbox_helper.php). */
function aif_token(): string {
    require_once __DIR__ . '/../../leads/dropbox_helper.php';
    return dropbox_get_access_token();
}

/** A path inside /000_Contracts from a relative one ("Serengeti/Asilia/2026-27.pdf"); refuses .. and anything outside. */
function aif_contract_path(string $rel): string {
    $rel = trim(str_replace('\\', '/', $rel), '/');
    if (stripos($rel, '000_Contracts/') === 0) $rel = substr($rel, strlen('000_Contracts/'));
    elseif (strcasecmp($rel, '000_Contracts') === 0) $rel = '';
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '..' || $seg === '.') throw new InvalidArgumentException('path: no . or .. segments');
    }
    return AIF_CONTRACTS_ROOT . ($rel !== '' ? '/' . $rel : '');
}

/** The job, which must be working (the worker claimed it), and its request folder (healed by Dropbox id). */
function aif_job_folder(PDO $db, string $token, int $jobId): array {
    $j = aij_get($db, $jobId);
    if (!$j) throw new InvalidArgumentException('Job not found.');
    if ($j['status'] !== 'working') throw new RuntimeException('Job #' . $jobId . ' is "' . $j['status'] . '", not working: claim it first.');
    $st = $db->prepare('SELECT * FROM requests WHERE id = ?');
    $st->execute([$j['request_id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new RuntimeException('The request of job #' . $jobId . ' is gone.');
    if (function_exists('folder_heal')) $r = folder_heal($db, $token, $r);
    $path = function_exists('req_folder_path') ? req_folder_path($r) : '';
    if ($path === '') throw new RuntimeException('The request of job #' . $jobId . ' has no Dropbox folder.');
    return [$j, rtrim($path, '/')];
}

/** Calc names the worker may read / overwrite: an .xlsx with "calc" in the name, directly in the request folder. */
function aif_is_calc_name(string $name): bool {
    return $name !== '' && strpbrk($name, '/\\') === false && preg_match('/calc.*\.xlsx$/i', $name) === 1 && $name[0] !== '~';
}

/** Folder listing with metadata: [folders [name], files [name, size, modified, rev]]. */
function aif_list(string $token, string $path): array {
    $folders = dropbox_list_folder($token, $path);
    $files = dropbox_list_file_entries($token, $path) ?? [];
    sort($folders, SORT_NATURAL | SORT_FLAG_CASE);
    usort($files, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return ['folders' => array_values($folders),
            'files' => array_map(fn($f) => ['name' => $f['name'], 'size' => (int)$f['size'], 'modified' => $f['modified'], 'rev' => $f['rev']], $files)];
}

/** One file as base64 + its rev. */
function aif_get(string $token, string $path): array {
    $meta = aif_file_meta($token, $path);
    if (!$meta) throw new InvalidArgumentException('File not found: ' . $path);
    if ($meta['size'] > AIF_MAX_BYTES) throw new InvalidArgumentException('File too large (' . round($meta['size'] / 1048576, 1) . ' MB).');
    $bytes = dropbox_download_text($token, $path);
    if ($bytes === null) throw new InvalidArgumentException('File not found: ' . $path);
    return ['path' => $meta['path'], 'name' => $meta['name'], 'size' => strlen($bytes), 'rev' => $meta['rev'],
            'modified' => $meta['modified'], 'content_b64' => base64_encode($bytes)];
}

/** File metadata (name, path, size, rev, modified) or null. */
function aif_file_meta(string $token, string $path): ?array {
    $ch = curl_init('https://api.dropboxapi.com/2/files/get_metadata');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['path' => $path])]);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = json_decode($body, true) ?: [];
    if ($code === 409) return null;
    if ($code !== 200) throw new RuntimeException("Dropbox get_metadata failed (HTTP $code): " . substr($body, 0, 300));
    if (($d['.tag'] ?? '') !== 'file') return null;
    return ['name' => (string)$d['name'], 'path' => (string)$d['path_display'], 'size' => (int)$d['size'],
            'rev' => (string)$d['rev'], 'modified' => (string)($d['server_modified'] ?? '')];
}

/** Overwrite a file only if it is still at $rev (Dropbox "update" mode); 409 conflict → RuntimeException "changed in Dropbox". */
function aif_put(string $token, string $path, string $bytes, string $rev): array {
    $ch = curl_init('https://content.dropboxapi.com/2/files/upload');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/octet-stream',
            'Dropbox-API-Arg: ' . json_encode(['path' => $path, 'mode' => ['.tag' => 'update', 'update' => $rev], 'autorename' => false, 'mute' => false])],
        CURLOPT_POSTFIELDS => $bytes]);
    $body = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code === 409) throw new RuntimeException('The Calc changed in Dropbox since you read it (rev ' . $rev . '): get it again, redo the edit, put it back.');
    if ($code !== 200) throw new RuntimeException("Dropbox upload failed (HTTP $code): " . substr($body, 0, 300));
    $d = json_decode($body, true) ?: [];
    return ['path' => (string)($d['path_display'] ?? $path), 'size' => (int)($d['size'] ?? strlen($bytes)), 'rev' => (string)($d['rev'] ?? '')];
}

/**
 * The ai_files action. $in: area (contracts|calc), op (list|get|put), path (contracts: relative to /000_Contracts),
 * job_id + name (calc), content_b64 + rev (put). put is a dry run unless $commit.
 * → array merged into the API answer (folders / files | file | would_put / saved).
 */
function aif_action(PDO $db, array $in, bool $commit): array {
    $area = (string)($in['area'] ?? '');
    $op   = (string)($in['op'] ?? '');
    if (!in_array($area, ['contracts', 'calc', 'partner'], true)) throw new InvalidArgumentException('area: contracts | calc | partner');
    if (!in_array($op, $area === 'calc' ? ['list', 'get', 'put'] : ['list', 'get'], true)) {
        throw new InvalidArgumentException('op: ' . ($area === 'calc' ? 'list | get | put' : 'list | get (' . $area . ' files are read only)'));
    }
    $token = aif_token();

    if ($area === 'contracts') {
        $path = aif_contract_path((string)($in['path'] ?? ''));
        if ($op === 'list') return ['path' => $path] + aif_list($token, $path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($ext, AIF_CONTRACT_EXT, true)) throw new InvalidArgumentException('Only ' . implode(', ', AIF_CONTRACT_EXT) . ' files.');
        return ['file' => aif_get($token, $path)];
    }

    [$j, $folder] = aif_job_folder($db, $token, (int)($in['job_id'] ?? 0));
    $out = ['job_id' => (int)$j['id'], 'request_id' => (int)$j['request_id'], 'folder' => $folder];
    if ($area === 'partner') {   // only the files the seller uploaded with this job
        $p = $j['spec']['partner'] ?? null;
        if (!$p) throw new InvalidArgumentException('Job #' . $j['id'] . ' is not a partner trip.');
        $docs = array_values(array_filter([$p['program_doc'] ?? null, $p['price_doc'] ?? null]));
        if ($op === 'list') return $out + ['files' => array_map(fn($d) => ['name' => $d, 'kind' => $d === ($p['program_doc'] ?? null) ? 'program' : 'price'], $docs)];
        $name = trim(str_replace('\\', '/', (string)($in['name'] ?? '')), '/');
        if (!in_array($name, $docs, true)) throw new InvalidArgumentException('name: one of ' . ($docs ? implode(', ', $docs) : '(no partner file in this job)') . '.');
        return $out + ['file' => aif_get($token, $folder . '/' . $name)];
    }
    if ($op === 'list') {
        $l = aif_list($token, $folder);
        return $out + ['files' => array_values(array_filter($l['files'], fn($f) => aif_is_calc_name($f['name'])))];
    }
    $name = trim((string)($in['name'] ?? ''));
    if (!aif_is_calc_name($name)) throw new InvalidArgumentException('name: a Calc .xlsx directly in the request folder (e.g. "01_ZNZDumaShort_Calc.xlsx").');
    $path = $folder . '/' . $name;
    if ($op === 'get') return $out + ['file' => aif_get($token, $path)];

    // put: only over an existing Calc, at the rev the worker read
    $rev = trim((string)($in['rev'] ?? ''));
    if ($rev === '') throw new InvalidArgumentException('rev is required (the rev you got with op get).');
    $bytes = base64_decode((string)($in['content_b64'] ?? ''), true);
    if ($bytes === false || $bytes === '') throw new InvalidArgumentException('content_b64: the base64 of the .xlsx');
    if (strlen($bytes) > AIF_MAX_BYTES) throw new InvalidArgumentException('File too large.');
    if (substr($bytes, 0, 2) !== 'PK') throw new InvalidArgumentException('content_b64 is not an .xlsx (zip) file.');
    $meta = aif_file_meta($token, $path);
    if (!$meta) throw new InvalidArgumentException('No Calc "' . $name . '" in the folder: put only overwrites an existing Calc (copy_program makes new ones).');
    if ($meta['rev'] !== $rev) throw new RuntimeException('The Calc changed in Dropbox since you read it (rev ' . $rev . ', now ' . $meta['rev'] . '): get it again, redo the edit, put it back.');
    if (!$commit) return $out + ['would_put' => ['path' => $meta['path'], 'size' => strlen($bytes), 'over_rev' => $rev]];
    $saved = aif_put($token, $path, $bytes, $rev);
    return $out + ['saved' => $saved];
}
