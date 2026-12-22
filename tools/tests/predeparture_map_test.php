<?php
/**
 * Travel info mail: the map of the northern Tanzania parks is linked only when the trip has mainland Tanzania. No DB.
 * Run: C:\Utility\PHP\php.exe tools/tests/predeparture_map_test.php
 */
require_once __DIR__ . '/../../modules/leads/includes/predeparture_service.php';

$fail = 0;
$t = function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $fail++;
};
$req  = ['id' => 1, 'customer_name' => 'Test', 'practice_code' => 'Test(Nuru-Drct)', 'group_folder' => ''];
$url  = 'https://www.savannahexplorers.com/pdf/TanzaniaMap-compressed.pdf';
$cases = [[['tz'], true], [['tz', 'znz'], true], [['tz', 'ke'], true], [['znz'], false], [['ke'], false], [['znz', 'ke'], false]];
$labels = ['it' => 'Mappa (PDF)', 'en' => 'Map (PDF)', 'fr' => 'Carte (PDF)', 'es' => 'Mapa (PDF)'];
foreach ($labels as $lang => $label) {
    foreach ($cases as [$countries, $want]) {
        $body = predep_build($req, $lang, $countries, '2027-01-15')['body'];
        $n = substr_count($body, '<a href="' . $url . '">' . $label . '</a>');
        $t($lang . ' ' . implode('+', $countries) . ($want ? ': map' : ': no map'), $n === ($want ? 1 : 0) && ($want || !str_contains($body, 'TanzaniaMap')));
        if ($want) $t($lang . ' ' . implode('+', $countries) . ': after the Jambo guide', strpos($body, 'Jambo (PDF)') < strpos($body, $url));
    }
}
// Safari & trekking guide (smartphone + PC): Italian only, with mainland Tanzania
foreach (array_keys($labels) as $lang) {
    foreach ($cases as [$countries, $tz]) {
        $body = predep_build($req, $lang, $countries, '2027-01-15')['body'];
        $base = 'https://www.savannahexplorers.com/pdf/Guida%20al%20Safari%20ed%20al%20Trekking%20in%20Tanzania';
        $want = $lang === 'it' && $tz ? 1 : 0;
        $t($lang . ' ' . implode('+', $countries) . ($want ? ': guide, 2 links' : ': no guide'),
           substr_count($body, $base . '%20-%20SMARTPHONE.pdf"') === $want && substr_count($body, $base . '.pdf"') === $want);
    }
}
// NIC / ZIC: safari + Zanzibar needs only one (first point of entry), never both as mandatory
foreach (array_keys($labels) as $lang) {
    $x = predep_texts($lang); $h = fn(string $k): string => htmlspecialchars(strtok($x[$k], '%'), ENT_QUOTES);
    foreach ($cases as [$countries, $_]) {
        $body = predep_build($req, $lang, $countries, '2027-01-15')['body'];
        $tz = in_array('tz', $countries, true); $znz = in_array('znz', $countries, true);
        $t($lang . ' ' . implode('+', $countries) . ': NIC / ZIC',
           str_contains($body, $h('ins_one')) === ($tz && $znz) && str_contains($body, $h('ins_nic1')) === ($tz && $znz)
           && str_contains($body, $h('ins_zic1')) === ($tz && $znz)
           && str_contains($body, $h('nic')) === ($tz && !$znz) && str_contains($body, $h('zic')) === ($znz && !$tz));
    }
}
// Visa: the eVisa site of the Jambo guides, not the general immigration portal
foreach (array_keys($labels) as $lang) {
    $body = predep_build($req, $lang, ['tz'], '2027-01-15')['body'];
    $t($lang . ': visa link', str_contains($body, '"https://visa.immigration.go.tz"') && !str_contains($body, 'eservices.immigration'));
}
echo $fail ? "\n$fail FAILED\n" : "\nAll ok\n";
exit($fail ? 1 : 0);
