<?php
/**
 * Incoming auto-assign: language of a lead when the form and the contact disagree (21 Dec 2026, Ava Kim: "Booking Form IT",
 * phone +1 415, no text of her own → was Italian → Paola). Only la_detect_language(), no DB.
 * Run: php -d extension_dir=C:/Utility/PHP/ext -d extension=mbstring tools/tests/lead_autoassign_lang_test.php
 */
error_reporting(E_ALL);
$src = file_get_contents($argv[1] ?? __DIR__ . '/../../modules/leads/includes/lead_autoassign_service.php');
$src = str_replace("require_once __DIR__ . '/booking_service.php';", '', $src, $n);
if ($n !== 1) { echo "cannot load the service\n"; exit(1); }
eval('?>' . $src);

$form = fn(string $f) => json_encode(['recent_conversion_event_name' => $f]);
$cases = [
    'Ava Kim: IT form, +1, no text → en' => [[
        'source' => 'Form', 'customer_name' => 'Ava Kim', 'email' => 'docrice40@gmail.com', 'phone' => '+1 (415) 295-1107',
        'initial_request' => "--- HubSpot Form ---\nForm: subscribe: Booking Form IT\nName: Ava Kim\nEmail: docrice40@gmail.com\nWhatsApp/Phone: +1 (415) 295-1107",
        'raw_data' => $form('subscribe: Booking Form IT')], 'en'],
    'IT form, +1, Italian text → it' => [[
        'source' => 'Form', 'customer_name' => 'Marco Rossi', 'email' => 'm@gmail.com', 'phone' => '+1 415 295 1107',
        'initial_request' => "Form: Booking Form IT\nOther Info/Requests: Ciao, vorremmo un preventivo per il nostro viaggio di nozze ad agosto",
        'raw_data' => $form('Booking Form IT')], 'it'],
    'IT form, +39, no text → it' => [[
        'source' => 'Form', 'customer_name' => 'Anna B', 'email' => 'a@gmail.com', 'phone' => '+39 333 1234567',
        'initial_request' => "Form: Booking Form IT", 'raw_data' => $form('Booking Form IT')], 'it'],
    'IT form, no phone, gmail → it' => [[
        'source' => 'Form', 'customer_name' => 'Anna B', 'email' => 'a@gmail.com', 'phone' => '',
        'initial_request' => "Form: Booking Form IT", 'raw_data' => $form('Booking Form IT')], 'it'],
    'EN form, +39, no text → en (Italian origin handles it)' => [[
        'source' => 'Form', 'customer_name' => 'Anna B', 'email' => 'a@gmail.com', 'phone' => '+39 333 1234567',
        'initial_request' => "Form: Booking Form EN", 'raw_data' => $form('Booking Form EN')], 'en'],
    'IT form, .de email, no text → de' => [[
        'source' => 'Form', 'customer_name' => 'Hans M', 'email' => 'h@firma.de', 'phone' => '',
        'initial_request' => "Form: Booking Form IT", 'raw_data' => $form('Booking Form IT')], 'de'],
    'iBot Italian fields + Italian chat, +44 → it' => [[
        'source' => 'iBot', 'customer_name' => 'Giulia', 'email' => 'g@gmail.com', 'phone' => '+44 7700 900123',
        'initial_request' => "Conversation: ciao vorrei informazioni per un viaggio con il nostro gruppo, siamo 4 persone",
        'raw_data' => json_encode(['ibotdestinazioni' => 'Tanzania', 'ibotperiodo' => 'agosto'])], 'it'],
];
$fail = 0;
foreach ($cases as $label => [$lead, $want]) {
    $r = la_detect_language($lead);
    $ok = $r['lang'] === $want;
    if (!$ok) $fail++;
    printf("%s %-55s %s (%s)\n", $ok ? 'ok  ' : 'FAIL', $label, $r['lang'], $r['why']);
}
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
