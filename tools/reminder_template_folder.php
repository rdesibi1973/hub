<?php
/**
 * reminder_template_folder.php — one-off (1 Dec 2026): the Payments "Outstanding receivables
 * reminder" template gets {{folder}} / {{invoice_*}}, so Doreen no longer pastes the folder
 * (two reminders went out with "%DROPBOX_HOME%\001_Safari\…" paths).
 *
 *   subject → "Outstanding receivables reminder - {{folder}}"
 *   body    → the text after "receivable:" in the paragraph where the folder was pasted becomes
 *             "{{folder}} – invoice {{invoice_number}}, balance USD {{invoice_balance}}.";
 *             no such paragraph → that sentence is added as a new paragraph at the top of the body.
 *             --body-file=<path> uses that HTML instead (after reading the dry run).
 *
 * Dry run by default (prints old / new subject and body); writes only with --confirm.
 *
 *   php tools/reminder_template_folder.php [--id=N] [--body-file=path] [--confirm]
 *
 * CLI only (run over SSH on the server).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Africa/Dar_es_Salaam');

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db.php';

$opt = getopt('', ['id::', 'body-file::', 'confirm']);
$confirm  = isset($opt['confirm']);
$id       = (int)($opt['id'] ?? 0);
$bodyFile = (string)($opt['body-file'] ?? '');

if ($id > 0) {
    $st = $pdo->prepare("SELECT id, name, subject, body_html, active FROM email_templates WHERE id = ?");
    $st->execute([$id]);
} else {
    $st = $pdo->query("SELECT id, name, subject, body_html, active FROM email_templates
                        WHERE name LIKE '%receivable%' OR subject LIKE '%receivable%' ORDER BY id");
}
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
if (!$rows) { echo "No 'Outstanding receivables' template found (use --id=N).\n"; exit(1); }
if (count($rows) > 1) {
    echo "Several templates match — pick one with --id=N:\n";
    foreach ($rows as $r) echo "  #{$r['id']} " . ($r['active'] ? '' : '(inactive) ') . "{$r['name']} | {$r['subject']}\n";
    exit(1);
}
$t = $rows[0];

$sentence   = '{{folder}} – invoice {{invoice_number}}, balance USD {{invoice_balance}}.';
$newSubject = 'Outstanding receivables reminder - {{folder}}';

if ($bodyFile !== '') {
    if (!is_file($bodyFile)) { echo "Body file not found: $bodyFile\n"; exit(1); }
    $newBody = file_get_contents($bodyFile);
} elseif (strpos($t['body_html'], '{{folder}}') !== false) {
    $newBody = $t['body_html'];
} else {
    // "…regarding this outstanding receivable: <pasted folder></p>" → the variables.
    $newBody = preg_replace('~(receivables?\s*:)(?:\s|&nbsp;)*.*?(</p>|<br\s*/?>|$)~isu', '$1 ' . $sentence . '$2', $t['body_html'], 1, $n);
    if (!$n) $newBody = '<p>Kindly share any update or advice regarding this outstanding receivable: ' . $sentence . '</p>' . $t['body_html'];
}

echo "Template #{$t['id']} — {$t['name']}" . ($t['active'] ? '' : ' (inactive)') . "\n\n";
echo "OLD subject: {$t['subject']}\nNEW subject: $newSubject\n\n";
echo "OLD body:\n{$t['body_html']}\n\nNEW body:\n$newBody\n\n";

if ($t['subject'] === $newSubject && $t['body_html'] === $newBody) { echo "Nothing to change.\n"; exit; }
if (!$confirm) { echo "DRY RUN — add --confirm to write.\n"; exit; }

$pdo->prepare("UPDATE email_templates SET subject = ?, body_html = ? WHERE id = ?")
    ->execute([$newSubject, $newBody, (int)$t['id']]);
echo "WRITTEN.\n";
