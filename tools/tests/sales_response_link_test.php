<?php
/**
 * sr_link_one(): a reply with no thread headers (phone mail app) stays in the conversation with the same subject and
 * address instead of going to the agency's most recent request (13 Dec 2026). No DB.
 * Run: php tools/tests/sales_response_link_test.php
 */
require __DIR__ . '/../../modules/leads/includes/sales_response_service.php';

$fail = 0;
function check(string $what, $got, $want): void {
    global $fail;
    $ok = $got === $want;
    if (!$ok) $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok ? '' : ' — got ' . json_encode($got) . ', want ' . json_encode($want)) . "\n";
}

$t = strtotime('2026-11-17 10:00:00 UTC');
$reqs = [1 => ['closed' => false, 'recv_ts' => $t - 60 * 86400, 'code' => 'oldgroup(agency-x)'],
         2 => ['closed' => false, 'recv_ts' => $t - 5 * 86400, 'code' => 'newrequest(agency-x)']];
$byAddr = ['valeria@agency.test' => [1 => true, 2 => true]];
$byDom = ['agency.test' => [1 => true, 2 => true]];
$conv = [sr_conv_key('Re: Preventivo TEMBO 16 pax', 'valeria@agency.test') => [1, $t]];
$mail = function (string $subject, array $x = []) use ($t) {
    return $x + ['direction' => 'savannah', 'date_utc' => gmdate('Y-m-d H:i:s', $t + 3600), 'from_addr' => 'safari@savannahexplorers.com',
                 'to_addrs' => 'valeria@agency.test', 'subject' => $subject, 'in_reply_to' => null, 'refs' => null];
};
$link = function (array $m, array $conv) use ($reqs, $byAddr, $byDom) { return sr_link_one($m, $reqs, $byAddr, $byDom, [], [], $conv); };

check('prefixes removed', sr_subject_base('R: Re: Fwd: RE[2]:  Preventivo  Tembo'), 'preventivo tembo');
check('short subject: no key', sr_conv_key('Re: info', 'a@b.test'), '');
check('phone reply → its conversation', $link($mail('Re: R: Preventivo TEMBO 16 pax'), $conv), [1, 'thread', 0]);
check('no conversation known → most recent, ambiguous', $link($mail('Re: Preventivo TEMBO 16 pax'), []), [2, 'address', 1]);
check('new mail, same subject, no Re: → not guessed', $link($mail('Preventivo TEMBO 16 pax'), $conv), [2, 'address', 1]);
check('other subject → most recent, ambiguous', $link($mail('Re: Kenya settembre'), $conv), [2, 'address', 1]);
check('folder name in the subject wins', $link($mail('Re: Preventivo TEMBO 16 pax NewRequest(Agency-X)'), $conv), [2, 'subject', 0]);
check('conversation too old', $link($mail('Re: Preventivo TEMBO 16 pax', ['date_utc' => gmdate('Y-m-d H:i:s', $t + 61 * 86400)]), $conv), [2, 'address', 1]);

echo $fail ? "\n$fail FAILED\n" : "\nall ok\n";
exit($fail ? 1 : 0);
