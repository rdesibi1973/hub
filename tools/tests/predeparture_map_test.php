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
echo $fail ? "\n$fail FAILED\n" : "\nAll ok\n";
exit($fail ? 1 : 0);
