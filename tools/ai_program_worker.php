<?php
/**
 * tools/ai_program_worker.php — "Create Program with AI" worker on Roberto's PC (29 Nov 2026).
 * Run by a Windows scheduled task every 5 minutes (tools\ai_program_worker.bat). Each run:
 *   1. asks the Hub how many requests are queued (Agent API ai_program_queued — no AI, no cost);
 *   2. none → exits; one or more → starts Claude Code headless on ONE job with the skill docs/skills/ai-program.md
 *      (Claude claims the job, copies the template, fills the Calc, builds the programme, closes the job);
 *   3. a lock file stops a second run while Claude is still working.
 * Output of each Claude run: <log-dir>\YYYYMMDD_HHMMSS.log (last 60 kept).
 *
 * Options: --key-file=<api.txt>  --url=https://hub.savannahexplorers.com/api/agent/index.php
 *          --claude=<path of claude.exe> (default: "claude" on PATH, else %USERPROFILE%\.local\bin\claude.exe)
 *          --log-dir=C:\Dropbox\Exchange\Savannah-Hub\ai_program_logs  --max-turns=150  --timeout=2400 (s)
 *          --cainfo=<CA bundle>  --check (only print the queue count)  --dry (print the Claude command, do not run it)
 *          --worker=<name> (default: the PC name, e.g. RDESIBI-DESKTOP; shown on program_ai.php?queue=1)
 * Two PCs (office + home) can both run it: the Hub gives each job to one worker only (atomic claim).
 */
date_default_timezone_set('Africa/Dar_es_Salaam');

$repo = realpath(__DIR__ . '/..');
$opt = ['key-file' => $repo . '\\api.txt', 'url' => 'https://hub.savannahexplorers.com/api/agent/index.php',
        'claude' => '', 'log-dir' => 'C:\\Dropbox\\Exchange\\Savannah-Hub\\ai_program_logs', 'max-turns' => '150',
        'timeout' => '2400', 'cainfo' => 'C:\\Utility\\Git\\mingw64\\etc\\ssl\\certs\\ca-bundle.crt', 'check' => false, 'dry' => false,
        'worker' => ''];
foreach (array_slice($argv, 1) as $a) {
    if (!preg_match('/^--([a-z\-]+)(?:=(.*))?$/', $a, $m) || !array_key_exists($m[1], $opt)) { fwrite(STDERR, "Unknown option $a\n"); exit(2); }
    $opt[$m[1]] = isset($m[2]) ? $m[2] : true;
}
$alt = str_ireplace('\\mingw64\\', '\\ucrt64\\', $opt['cainfo']);
if (!is_file($opt['cainfo']) && is_file($alt)) $opt['cainfo'] = $alt;

$key = getenv('HUB_AGENT_KEY') ?: (is_file($opt['key-file']) ? trim((string)file_get_contents($opt['key-file'])) : '');
if (preg_match('/[A-Za-z0-9_\-]{20,}/', $key, $m)) $key = $m[0];
if ($key === '') { fwrite(STDERR, "No agent key: set HUB_AGENT_KEY or --key-file\n"); exit(2); }
if (!function_exists('curl_init')) { fwrite(STDERR, "PHP curl extension missing — run tools\\ai_program_worker.bat\n"); exit(2); }

// Worker name = this PC (seen on program_ai.php?queue=1, and claimed jobs carry it).
$worker = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string)($opt['worker'] !== '' ? $opt['worker'] : (getenv('COMPUTERNAME') ?: php_uname('n')))) ?: 'pc';

// ── 1. Queue ──
$ch = curl_init($opt['url'] . '?action=ai_program_queued&worker=' . rawurlencode($worker) . '&info=' . rawurlencode('PHP ' . PHP_VERSION));
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['X-Agent-Key: ' . $key],
                        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SavannahHubAgent/1.0)']);
if (is_file($opt['cainfo'])) curl_setopt($ch, CURLOPT_CAINFO, $opt['cainfo']);
$res = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$j = json_decode((string)$res, true);
if ($code !== 200 || empty($j['ok'])) { fwrite(STDERR, date('c') . " Hub check failed (HTTP $code): " . substr((string)$res, 0, 300) . ' ' . curl_error($ch) . "\n"); exit(1); }
$queued = (int)$j['queued'];
echo date('Y-m-d H:i') . " queued: $queued\n";
if ($opt['check'] || $queued === 0) exit(0);

// ── 2. One Claude run at a time ──
$lock = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai_program_worker.lock';
$fh = fopen($lock, 'c');
if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) { echo "A worker run is still going: nothing started.\n"; exit(0); }

$claude = $opt['claude'];
if ($claude === '') {
    $home = getenv('USERPROFILE') ?: '';
    foreach ([$home . '\\.local\\bin\\claude.exe', $home . '\\AppData\\Roaming\\npm\\claude.cmd'] as $c) if (is_file($c)) { $claude = $c; break; }
    if ($claude === '') $claude = 'claude';
}

// No double quotes, % or ! in the prompt: escapeshellarg() on Windows turns them into spaces.
$prompt = 'You are the Program-with-AI worker of the Savannah Hub. Read docs/skills/ai-program.md in this folder and follow it '
        . 'exactly: claim ONE job with the Agent API action ai_program_claim (worker: ' . $worker . '), do it, and close it with ai_program_update (done, needs_info or failed; worker: ' . $worker . '). '
        . 'The agent key is in api.txt in this folder. Never send mail to agencies or clients; never touch other requests.';
$tools = 'Bash(curl:*) Bash(python:*) Bash(C:/Utility/PHP/php.exe:*) Read Write Edit Glob Grep';
$cmd = escapeshellarg($claude) . ' -p ' . escapeshellarg($prompt)
     . ' --allowedTools ' . escapeshellarg($tools)
     . ' --permission-mode acceptEdits --max-turns ' . (int)$opt['max-turns'] . ' --output-format text';

if (!is_dir($opt['log-dir'])) @mkdir($opt['log-dir'], 0777, true);
$log = rtrim($opt['log-dir'], '\\/') . DIRECTORY_SEPARATOR . date('Ymd_His') . '.log';
if ($opt['dry']) { echo "Would run (in $repo):\n$cmd\nLog: $log\n"; exit(0); }

echo "Starting Claude on the queue — log $log\n";
file_put_contents($log, date('c') . " queued=$queued\n$cmd\n\n");
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $repo);
if (!is_resource($proc)) { fwrite(STDERR, "Could not start $claude\n"); exit(1); }
fclose($pipes[0]);
$start = time();
while (true) {
    $st = proc_get_status($proc);
    if (!$st['running']) break;
    if (time() - $start > (int)$opt['timeout']) {
        exec('taskkill /F /T /PID ' . (int)$st['pid']);
        file_put_contents($log, "\n" . date('c') . " TIMEOUT after {$opt['timeout']} s — killed. The Hub puts the job back in the queue after 45 min without heartbeat.\n", FILE_APPEND);
        break;
    }
    sleep(5);
}
$exit = proc_close($proc);
file_put_contents($log, "\n" . date('c') . " exit $exit\n", FILE_APPEND);
echo "Claude finished (exit $exit).\n";

// keep the last 60 logs
$logs = glob(rtrim($opt['log-dir'], '\\/') . DIRECTORY_SEPARATOR . '*.log') ?: [];
sort($logs);
foreach (array_slice($logs, 0, max(0, count($logs) - 60)) as $old) @unlink($old);
flock($fh, LOCK_UN);
