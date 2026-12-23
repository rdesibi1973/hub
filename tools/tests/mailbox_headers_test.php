<?php
/**
 * Pure-logic checks for the mail header parser and reply threading (mail_get / mail_send / mail_draft).
 * No IMAP, no server: php tools/tests/mailbox_headers_test.php   (exit code 1 on a failure)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../includes/mailbox_service.php';

$fail = 0;
$t = function (string $name, bool $ok) use (&$fail) { echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; };

// Outlook message with empty In-Reply-To / References lines (uid 206525, 21 Oct 2026).
$raw = "From: Raffaella <raffaella@etniaviaggi.it>\r\n"
     . "To: info@savannahexplorers.com\r\n"
     . "Message-ID: <AM9PR01MB1234@eurprd01.prod.outlook.com>\r\n"
     . "In-Reply-To:\r\n"
     . "Subject: I: Safari Amedeo x 3\r\n"
     . "References: \r\n"
     . "In-Reply-To-Ignored: x\r\n"
     . "Thread-Topic: Safari Amedeo x 3\r\n\r\n";
$t('empty In-Reply-To stays empty',  mbx_raw_header($raw, 'In-Reply-To') === '');
$t('empty References stays empty',   mbx_raw_header($raw, 'References') === '');
$t('Subject read',                   mbx_raw_header($raw, 'Subject') === 'I: Safari Amedeo x 3');
$t('missing header empty',           mbx_raw_header($raw, 'X-Nope') === '');
$t('no prefix match',                mbx_raw_header($raw, 'Thread') === '');

// Folded References (continuation lines), LF-only line ends.
$raw2 = "References: <a@x.com>\n <b@y.com>\n\t<c@z.com>\nIn-Reply-To: <c@z.com>\nSubject: Re: test\n";
$t('folded References unfolded',     mbx_raw_header($raw2, 'References') === '<a@x.com> <b@y.com> <c@z.com>');
$t('In-Reply-To read',               mbx_raw_header($raw2, 'in-reply-to') === '<c@z.com>');

// Message-ID tokens only.
$t('msgids filter junk',             mbx_msgids('In-Reply-To: <a@b> junk <c@d> <nope> <a@b>') === ['<a@b>', '<c@d>']);
$t('msgids empty',                   mbx_msgids('Subject: I: Safari Amedeo x 3') === []);

// Reply to uid: References = original References + Message-ID, junk dropped.
$orig = ['message_id' => '<m1@outlook.com>', 'references' => 'In-Reply-To:'];
$t('reply: junk refs dropped',       mbx_thread_headers($orig, []) === ['<m1@outlook.com>', '<m1@outlook.com>']);
$orig = ['message_id' => '<m2@outlook.com>', 'references' => '<r1@a.it> <r2@b.it>'];
$t('reply: refs + msgid',            mbx_thread_headers($orig, []) === ['<m2@outlook.com>', '<r1@a.it> <r2@b.it> <m2@outlook.com>']);
$orig = ['message_id' => '<m3@a.it>', 'references' => '<r1@a.it> <m3@a.it>'];
$t('reply: msgid not doubled',       mbx_thread_headers($orig, []) === ['<m3@a.it>', '<r1@a.it> <m3@a.it>']);
$t('reply: no msgid → no threading', mbx_thread_headers(['message_id' => '', 'references' => ''], []) === ['', '']);
$t('not a reply',                    mbx_thread_headers(null, []) === ['', '']);

// Explicit values win over reply_to_uid.
$orig = ['message_id' => '<m4@a.it>', 'references' => '<r1@a.it>'];
$t('explicit in_reply_to wins',      mbx_thread_headers($orig, ['in_reply_to' => 'x9@gmail.com']) === ['<x9@gmail.com>', '<r1@a.it> <x9@gmail.com>']);
$t('explicit both win',              mbx_thread_headers($orig, ['in_reply_to' => '<x9@gmail.com>', 'references' => ['<p@q.com>', '<x9@gmail.com>']])
                                         === ['<x9@gmail.com>', '<p@q.com> <x9@gmail.com>']);
$t('explicit references only',       mbx_thread_headers($orig, ['references' => '<p@q.com>']) === ['<m4@a.it>', '<p@q.com> <m4@a.it>']);
$bad = false;
try { mbx_thread_headers(null, ['in_reply_to' => '<x9@gmail.com>', 'references' => 'In-Reply-To: <a@b>']); } catch (InvalidArgumentException $e) { $bad = true; }
$t('explicit bad references refused', $bad);

// Whole message as mbx_compose() builds it (preSend only: no IMAP, nothing sent), with mail() and over SMTP.
if (!function_exists('imap_open')) { function imap_open() { throw new RuntimeException('no IMAP in tests'); } }
foreach (['MAILBOX_USER' => 'info@example.com', 'MAILBOX_PASS' => 'x', 'GMAIL_USER' => 'box@example.com', 'GMAIL_APP_PASSWORD' => 'x'] as $k => $v) define($k, $v);
$long = '<c2ebba67-4a8f-4686-a75e-60e99dc22a19@omnestur.it>';   // the real case of 23 Dec 2026
$ids  = function (int $n): array { return array_map(function ($i) { return '<message-number-' . $i . '-of-the-thread@mail.example.com>'; }, range(1, $n)); };
foreach (['info' => 'mail', 'gmail' => 'smtp'] as $box => $transport) {
    mbx_use($box);
    $mime = function (array $in) use ($t, $transport): string {
        $c = mbx_compose($in + ['to' => 'someone@example.com', 'subject' => 'Re: test', 'body' => 'Hello']);
        $t("$transport: transport", $c['mailer']->Mailer === $transport);
        return explode("\r\n\r\n", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $c['mailer']->getSentMIMEMessage())), 2)[0] . "\r\n";
    };
    $h = $mime(['in_reply_to' => $long]);
    $t("$transport: long In-Reply-To on one line", strpos($h, "\r\nIn-Reply-To: $long\r\n") !== false);
    $t("$transport: References = the same ID",     strpos($h, "\r\nReferences: $long\r\n") !== false);

    $ten = $ids(10);
    $h = $mime(['in_reply_to' => $ten[9], 'references' => $ten]);
    $t("$transport: 10 references, one per line",  strpos($h, "\r\nReferences: " . implode("\r\n ", $ten) . "\r\n") !== false);
    $t("$transport: 10 references unfolded",       mbx_raw_header($h, 'References') === implode(' ', $ten));
    $t("$transport: nothing encoded",              strpos($h, '=?') === false);

    $h = $mime(['in_reply_to' => '<a1@b.it>']);
    $t("$transport: short ID unchanged",           strpos($h, "\r\nIn-Reply-To: <a1@b.it>\r\n") !== false);

    $subject = 'Città – più prova';
    $h = $mime(['subject' => $subject, 'in_reply_to' => $long]);
    $enc = mbx_raw_header($h, 'Subject');
    $t("$transport: accented subject encoded",     strpos($enc, '=?UTF-8?') === 0 && iconv_mime_decode($enc, 0, 'UTF-8') === $subject);

    $all = $ids(60);
    $h = $mime(['in_reply_to' => $all[59], 'references' => $all]);
    $got = mbx_msgids(mbx_raw_header($h, 'References'));
    $t("$transport: 60 IDs → first + last 20",     $got === array_merge([$all[0]], array_slice($all, -20)));
    $t("$transport: last one = In-Reply-To",       end($got) === mbx_raw_header($h, 'In-Reply-To'));

    // An ID that does not fit in a 998-character line is left out, never split.
    $huge = '<' . str_repeat('x', 990) . '@example.com>';
    $h = $mime(['in_reply_to' => $long, 'references' => ['<a1@b.it>', $huge]]);
    $t("$transport: oversized ID dropped",         mbx_raw_header($h, 'References') === '<a1@b.it> ' . $long);
    $t("$transport: no line over 998",             max(array_map('strlen', explode("\r\n", $h))) <= 998);
}
mbx_use('info');
$t('parent moved to the end',        mbx_thread_headers(null, ['in_reply_to' => '<p@q.com>', 'references' => '<a@b.it> <p@q.com> <c@d.it>']) === ['<p@q.com>', '<a@b.it> <c@d.it> <p@q.com>']);

echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
