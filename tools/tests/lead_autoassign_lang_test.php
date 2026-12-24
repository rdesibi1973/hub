<?php
/**
 * Incoming auto-assign: language of a lead when the form and the contact disagree (21 Dec 2026, Ava Kim: "Booking Form IT",
 * phone +1 415, no text of her own → was Italian → Paola), and la_italian_origin(): the fields numero_di_persone / periodo are
 * filled by the English forms and iBot too (24 Dec 2026, Gary Gastman: "Form EN", +1 → was "cliente italiano"). No DB.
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

// Italian client writing in English: [lead, Italian?]
$raw = fn(array $p) => json_encode($p);
$shared = ['numero_di_persone' => '2', 'periodo' => 'May 2027'];
$simbaEn = ['recent_conversion_event_name' => 'Beach Safari Tarangire, Serengeti, Ngorongoro and Zanzibar: Beach Simba Form EN'];
$lead = fn(string $src, string $name, string $email, string $phone, array $p, string $text = '') => [
    'source' => $src, 'customer_name' => $name, 'email' => $email, 'phone' => $phone, 'initial_request' => $text, 'raw_data' => $raw($p)];
$origin = [
    'Gary Gastman: EN form, +1' => [$lead('Form', 'Gary Gastman', 'g@gmail.com', '+19785550101', $simbaEn + $shared + ['ip_country' => 'united states']), false],
    'Tiffany Lim: EN form, 1408 without +' => [$lead('Form', 'Tiffany Lim', 't@gmail.com', '14085550101', $simbaEn + $shared), false],
    'EN form, captured fields' => [$lead('Form', 'John Smith', 'j@gmail.com', '', $simbaEn + ['_captured_form' => $shared]), false],
    'Ruairi: iBot in English' => [$lead('iBot', 'Ruairi', 'r@gmail.com', '', ['numero_di_persone' => '2', 'ibotdestinations' => 'Tanzania', 'ibotperiod' => 'June 2027']), false],
    'Rosa Casas: iBot, Spain' => [$lead('iBot', 'Rosa Casas', 'c@gmail.com', '', ['numero_di_persone' => '4', 'ibotperiod' => 'August 27', 'ip_country' => 'spain']), false],
    'Ava Kim: IT form, +1' => [$lead('Form', 'Ava Kim', 'a@gmail.com', '+1 (415) 555-0101', ['recent_conversion_event_name' => 'subscribe: Booking Form IT']), false],
    'EN form, old Italian iBot fields' => [$lead('Form', 'John Smith', 'j@gmail.com', '+441632960101', $simbaEn + ['ibotdestinazioni' => 'Tanzania']), false],
    'IT form, no other sign' => [$lead('Form', 'Kim B', 'k@gmail.com', '', ['recent_conversion_event_name' => 'Form di Prenotazione | Savannah Explorers: Booking Form IT']), true],
    'IT form, +44, Italian name' => [$lead('Form', 'Marco Rossi', 'm@gmail.com', '+441632960101', ['recent_conversion_event_name' => 'Booking Form IT']), true],
    'EN form, +39' => [$lead('Form', 'Marianna S', 'm@gmail.com', '+393330000000', $simbaEn + $shared), true],
    'iBot, IP Italy + first name' => [$lead('iBot', 'Giorgia', 'g@gmail.com', '', ['numero_di_persone' => '1', 'ibotperiod' => 'safari', 'ip_country' => 'italy']), true],
    'iBot in Italian' => [$lead('iBot', 'Kim', 'k@gmail.com', '', ['ibotdestinazioni' => 'Tanzania', 'numero_di_persone' => '2']), true],
];
foreach ($origin as $label => [$l, $want]) {
    $r = la_italian_origin($l);
    $ok = $r['it'] === $want;
    if (!$ok) $fail++;
    printf("%s %-55s %s (%s)\n", $ok ? 'ok  ' : 'FAIL', $label, $r['it'] ? 'Italian' : 'not Italian', $r['why']);
}
$r = la_detect_language($lead('Form', 'Kim B', 'k@gmail.com', '', $simbaEn + $shared));
if ($r['lang'] !== 'en') { $fail++; echo "FAIL EN form with shared fields, no text → {$r['lang']}\n"; }
$r = la_detect_language($lead('Form', 'Anna B', 'a@gmail.com', '', ['recent_conversion_event_name' => 'Booking Form IT', 'ibotdestinations' => 'Tanzania',
    'ibotperiod' => 'May', 'activities' => 'safari']));
if ($r['lang'] !== 'it') { $fail++; echo "FAIL IT form with old English iBot fields → {$r['lang']}\n"; }
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
