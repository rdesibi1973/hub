<?php
/**
 * Incoming auto-assign: la_agency_words() — "tour operator" / "travel agency" hold a lead only when the writer means themselves
 * (24 Dec 2026: two private clients asking for our "tour operator licence" were held as agencies). No DB.
 * Run: php -d extension_dir=C:/Utility/PHP/ext -d extension=mbstring tools/tests/lead_autoassign_agency_test.php
 */
error_reporting(E_ALL);
$src = file_get_contents($argv[1] ?? __DIR__ . '/../../modules/leads/includes/lead_autoassign_service.php');
$src = str_replace("require_once __DIR__ . '/booking_service.php';", '', $src, $n);
if ($n !== 1) { echo "cannot load the service\n"; exit(1); }
eval('?>' . $src);

$private = [
    "- Estremi della vostra licenza di tour operator e delle coperture assicurative.",
    "Could you confirm availability, your current tour operator licence, payment and cancellation terms",
    "- Tour Operator licence number",
    "Gentile Tour Operator,\nsiamo una coppia di Milano",
    "Subject: Looking for a Tour Operator\nHello, we are two adults",
    "Are you able to recommend a trustworthy tour operator that summits Mt. Kilimanjaro?",
    "Already received a quotation from an Italian tour operator for a two-night safari",
    "We would like to book directly with a locally owned Tanzanian tour operator",
    "At the moment we are comparing different tour operators and would like to take our time",
    "I already ask some quotation to a travel agency.",
    "si salti il passaggio dell'agenzia viaggi italiana",
    "Siamo una coppia e cerchiamo un tour operator serio",
    "We are a family looking for a tour operator in Arusha",
    "We want to work with a local tour operator",
];
$agency = [
    "We are a Spanish-Moroccan travel agency based in Spain and Morocco",
    "We are an Italian travel agency.",
    "we are the travel agency from China and we will have a trip",
    "I'm Silvia, and I'm a travel agent with the Example Group.",
    "My name is Lei, and I run a travel agency in China.",
    "For your information, I work with Example Travel, an Italian tour operator responsible for the technical organisation",
    "sono titolare di Example Safari, un tour operator con sede a Nairobi",
    "Example Tours is a tour operator company registered in Dar es Salaam",
    "Siamo un'agenzia di viaggi di Verona",
    "Siamo un tour operator di Roma",
    "Il nostro tour operator vorrebbe un preventivo",
    "Buongiorno,\nvorrei un preventivo\n\nAnna Verdi\nAgenzia di Viaggi",
    "Cordiali saluti\n*Agenzia Viaggi Esempio*",
    "Buon Pomeriggio da Agenzia Viaggio Esempio,",
    "Cordiali saluti\nTour Operator",
    "un preventivo per i nostri clienti",
    "Please send your net rates",
];
$fail = 0;
foreach ([[$private, false], [$agency, true]] as [$list, $want]) {
    foreach ($list as $t) {
        $w = la_agency_words($t);
        $ok = ($w !== '') === $want;
        if (!$ok) $fail++;
        printf("%s %-7s %s%s\n", $ok ? 'ok  ' : 'FAIL', $want ? 'agency' : 'private', mb_substr(str_replace("\n", ' / ', $t), 0, 80), $w !== '' ? "  [$w]" : '');
    }
}
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
