<?php
/**
 * modules/iti/program_ai_help.php — how to use "Create Program with AI" (1 Dec 2026), Italian / English (?lang=it|en).
 * Linked from the request page ("?" next to the button) and from program_ai.php. Static text: when the form, the
 * statuses or the mails of program_ai.php / iti_ai_job_service.php change, change this page too.
 */
require_once __DIR__ . '/../../includes/auth.php';
require_login();
require_once __DIR__ . '/includes/iti_functions.php';
require_once __DIR__ . '/includes/iti_ai_job_service.php';

$lang = (($_GET['lang'] ?? '') === 'en') ? 'en' : 'it';
$back = (int)($_GET['request_id'] ?? 0);
$self = function (string $l) use ($back) { return 'program_ai_help.php?lang=' . $l . ($back ? '&request_id=' . $back : ''); };

// Status labels as the page shows them (AIJ_STATUSES) + what they mean.
$statusHelp = [
    'it' => [
        'queued'     => 'La richiesta aspetta il suo turno: l\'AI controlla la coda ogni pochi minuti.',
        'working'    => 'L\'AI sta preparando il Calc e il programma.',
        'needs_info' => 'L\'AI ha una domanda: rispondete sulla pagina, la richiesta torna in coda.',
        'done'       => 'Calc e programma pronti: controllate il prezzo e validate.',
        'validated'  => 'Avete controllato e validato: potete preparare Word / PDF e inviare.',
        'failed'     => 'Qualcosa non è andato: il messaggio dice cosa è già fatto. "Retry" o finite a mano.',
        'cancelled'  => 'Richiesta annullata.',
    ],
    'en' => [
        'queued'     => 'The request waits for its turn: the AI checks the queue every few minutes.',
        'working'    => 'The AI is preparing the Calc and the program.',
        'needs_info' => 'The AI has a question: answer on the page, the request goes back in the queue.',
        'done'       => 'Calc and program ready: check the price and validate.',
        'validated'  => 'You checked and validated: you can make the Word / PDF and send it.',
        'failed'     => 'Something went wrong: the message says what is already done. "Retry" or finish by hand.',
        'cancelled'  => 'Request cancelled.',
    ],
];

$page_title = ($lang === 'it' ? 'Come si usa' : 'How to use') . ' Program with AI — Itinerary Builder';
$extra_css = iti_extra_css() . '
.aih{max-width:860px}
.aih-card{background:#fff;border:1px solid #eee;border-radius:10px;padding:18px 22px;margin-bottom:16px}
.aih-card h3{margin:0 0 10px;font-size:1.02rem}
.aih-card p,.aih-card li{font-size:.88rem;line-height:1.6}
.aih-card ol,.aih-card ul{margin:6px 0 0 20px;padding:0}
.aih-card li{margin-bottom:6px}
.aih-lang{display:flex;gap:6px}
.aih-lang a{padding:4px 12px;border:1.5px solid #e5e7eb;border-radius:14px;font-size:.78rem;text-decoration:none;color:inherit}
.aih-lang a.on{border-color:var(--red);color:var(--red);font-weight:600}
.aih-key{background:#fff8e1;border-left:4px solid #f0ad00;padding:10px 14px;border-radius:6px;font-size:.88rem;margin:10px 0 0}
.aih-flow{display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:.8rem;margin:4px 0 2px}
.aih-flow span.step{background:#f3f4f6;border-radius:12px;padding:3px 10px}
.aih-st{width:100%;border-collapse:collapse;font-size:.85rem}
.aih-st td{padding:6px 8px;border-bottom:1px solid #f3f4f6;vertical-align:top}
.aih-st td:first-child{white-space:nowrap;width:1%}
.aih-badge{display:inline-block;padding:2px 9px;border-radius:10px;font-size:.72rem;font-weight:600;color:#fff}
@media (max-width:640px){.aih-card{padding:14px 14px}.aih-st td:first-child{white-space:normal}}
';
include __DIR__ . '/../../includes/layout_header.php';
?>
<main>
<?php iti_nav('Programs'); ?>
<div class="aih">

<div class="page-header">
  <div>
    <h2>🤖 <?= $lang === 'it' ? 'Come si usa "Create Program with AI"' : 'How to use "Create Program with AI"' ?></h2>
    <div class="sub">
      <?php if ($back): ?><a href="program_ai.php?request_id=<?= $back ?>">← <?= $lang === 'it' ? 'Torna alla richiesta AI' : 'Back to the AI request' ?></a> · <?php endif; ?>
      <?= $lang === 'it' ? 'Guida per i venditori' : 'Guide for the sellers' ?>
    </div>
  </div>
  <div class="aih-lang">
    <a href="<?= h($self('it')) ?>" class="<?= $lang === 'it' ? 'on' : '' ?>">Italiano</a>
    <a href="<?= h($self('en')) ?>" class="<?= $lang === 'en' ? 'on' : '' ?>">English</a>
  </div>
</div>

<?php if ($lang === 'it'): ?>

<div class="aih-card">
  <h3>Cos'è</h3>
  <p>Sulla pagina della richiesta, il pulsante <b>🤖 Create Program with AI</b> sostituisce "Create from sample". Voi dite da quale Calc
    partire e cosa cambiare. L'AI compila il Calc nella cartella Dropbox della richiesta e prepara il programma ITI. Voi controllate il
    prezzo e validate: niente va all'agenzia o al cliente senza il vostro controllo.</p>
  <div class="aih-flow">
    <span class="step">1 · Compilate il modulo</span>→<span class="step">2 · L'AI prepara Calc + programma</span>→<span class="step">3 · Mail "check the Calc"</span>→<span class="step">4 · Controllate e validate</span>→<span class="step">5 · Word / PDF e invio</span>
  </div>
  <div class="aih-key"><b>Il prezzo resta sotto la vostra responsabilità.</b> L'AI prepara, voi controllate.</div>
</div>

<div class="aih-card">
  <h3>Come si compila (7 sezioni)</h3>
  <ol>
    <li><b>Calc e date.</b> In "Start from", se nella cartella c'è già un Calc fatto da voi, potete partire da quello: l'AI tiene quello
      che avete già scritto (foglio pax, jeep, prezzi) e fa solo le modifiche. Altrimenti scegliete un template Calc. Poi indicate la data
      di inizio e la lingua del programma, e spuntate "Dates only indicative" se le date non sono sicure.</li>
    <li><b>Ospiti e camere.</b> Adulti, ragazzi (12–17) e bambini (0–11) con l'età, poi le camere per tipo. Le camere devono tornare con
      i pax, altrimenti l'AI vi farà una domanda.</li>
    <li><b>Giorni.</b> Compaiono i giorni del Calc. Per cambiare un lodge scrivete le prime lettere e sceglietelo dalla lista. Se non c'è,
      scrivetelo comunque e l'AI lo cerca. Lasciate vuoto per tenere il lodge del Calc. Da qui potete anche togliere dei giorni.</li>
    <li><b>Attività da aggiungere</b>, con il giorno e dove / quando (es. "mattina, dal lodge").</li>
    <li><b>Notti da aggiungere</b>: dopo quale giorno, quante notti, dove e quale lodge.</li>
    <li><b>Estensione mare</b>: dove, notti, hotel, pasti, volo e transfer, oppure "own arrangement" se l'hotel non lo prenotiamo noi.</li>
    <li><b>Anything else</b>: tutto quello che l'AI deve sapere, per esempio il percorso giorno per giorno come lo vuole il cliente, i voli,
      una luna di miele, le diete…</li>
  </ol>
  <p>Poi cliccate <b>Send to the AI</b>. I numeri dei giorni sono quelli del Calc di partenza, prima di togliere o aggiungere notti.</p>
</div>

<div class="aih-card">
  <h3>Viaggi di un partner (Kenya con BTG…)</h3>
  <p>Quando un partner locale fa tutti i servizi e manda una sola fattura, in alto scegliete <b>"Trip run by a partner"</b>. Al posto di
    template, giorni, attività, notti e mare il modulo chiede tre file:</p>
  <ul>
    <li><b>Il Calc (Excel)</b>, obbligatorio, oppure scegliete in "Start from" quello già in cartella. Va compilato così: date e lodge di ogni
      notte con i pasti (FB / AI) nella colonna HOTEL/LODGE, pax in B2:B4 (adulti e bambini separati), camere sotto ROOMS TYPE, prezzo bambino
      in H8 con "Child price" in I8. Il <b>totale del partner</b> va nella riga vuota subito sopra <i>Totals</i>: importo in ACTIVITIES (H),
      "Kenya package — partner" in ACTIVITY DESC (I). Non su una riga di un giorno, e scritto <b>10295</b>, non 10.295.</li>
    <li><b>Il programma del partner</b> (PDF / Word), obbligatorio: l'AI scrive i giorni del nostro programma da lì, senza il nome del partner.
      Va nella cartella <code>partner/</code>.</li>
    <li><b>Il prezzo del partner</b>: BTG non lo mette né nel programma né nella fattura, lo scrive nella <b>mail</b> (costo per adulto / bambino,
      totale). Trascinate la mail da Outlook / Thunderbird (.msg / .eml), salvatela in PDF, oppure incollatene il testo nel riquadro. Va anche
      una fattura, se il prezzo è lì. L'AI prende il costo da lì e controlla il Calc. Va nella cartella <code>partner/</code>.</li>
  </ul>
  <p><b>Markup minimo 18 %</b>: il prezzo al cliente deve essere almeno il costo netto del partner + 18 %, sul totale e su ogni quota
    (adulto, ragazzo, bambino). Esempio: BTG 2659 per adulto → almeno 3138. Se è più basso l'AI si ferma e vi chiede di alzare il prezzo nel
    Calc, oppure di rispondere che Roberto ha dato l'ok.</p>
  <p>Quello che il programma del partner non dice (family room, camere comunicanti, guida in italiano…) scrivetelo in "Anything else".</p>
</div>

<div class="aih-card">
  <h3>Cosa succede dopo</h3>
  <ul>
    <li>L'AI lavora la coda ogni pochi minuti e vi manda una mail a ogni passaggio importante.</li>
    <li><b>Se ha una domanda</b>: rispondete sulla pagina (il link è nella mail) e la richiesta torna in coda.</li>
    <li><b>Quando è pronta</b> ricevete la mail "check the Calc", con il nome del Calc, il prezzo per persona, il margine, i costi dei lodge
      con il contratto da cui li ha presi e i punti "To check".</li>
    <li><b>Voi controllate</b> il Calc in Excel (lodge, costi, prezzo) e il programma (link "Programme" / "Preview"). Se qualcosa non va,
      correggete il Calc e rigenerate il programma dal Calc, oppure fate una nuova richiesta. Poi spuntate "I checked the Calc" e cliccate
      <b>✓ Calc checked</b>.</li>
    <li>La vostra validazione conferma anche i <b>costi dei lodge letti nei contratti</b>, che verranno riusati nei preventivi successivi:
      controllateli bene (⚠️ = letto per la prima volta, ✓ = già confermato).</li>
    <li><b>Solo dopo</b> fate Word / PDF e l'invio come al solito. L'AI non crea file e non pubblica niente.</li>
  </ul>
</div>

<div class="aih-card">
  <h3>Gli stati della richiesta</h3>
  <table class="aih-st">
  <?php foreach (AIJ_STATUSES as $k => $s): ?>
    <tr><td><span class="aih-badge" style="background:<?= h($s['color']) ?>"><?= h($s['label']) ?></span></td><td><?= h($statusHelp['it'][$k] ?? '') ?></td></tr>
  <?php endforeach; ?>
  </table>
</div>

<div class="aih-card">
  <h3>Consigli</h3>
  <ul>
    <li>Più siete precisi, meno domande vi farà.</li>
    <li>Scegliete lodge e attività dalla lista, quando ci sono.</li>
    <li>Se l'etichetta di un giorno nel Calc non corrisponde alle vostre note (es. "Crater", ma la notte è a Manyara), l'AI segue le note e
      ve lo segnala. Correggete l'etichetta prima di rigenerare il programma, altrimenti perdete i testi corretti.</li>
    <li>Un lodge che non esiste nell'Hub non viene sostituito con un altro: la richiesta si ferma finché Roberto non lo crea, poi "Retry".</li>
    <li>Gruppi più grandi del foglio pax più grande del template: li prezza Roberto a mano.</li>
    <li>Se una richiesta resta "In queue" a lungo, ditelo a Roberto.</li>
  </ul>
</div>

<div class="aih-card">
  <h3>Altre funzioni AI in ITI</h3>
  <ul>
    <li><b>Pre-check del Calc</b>, sulla pagina del programma finale: elenca cosa correggere nel Calc, cosa decidere, cosa mappare e cosa controllare.</li>
    <li><b>Traduzioni</b>: molti sample non hanno i testi in spagnolo e tedesco, e l'Hub li traduce da solo. Se manca ancora qualcosa,
      nell'editor compare "Translate missing texts".</li>
    <li><b>Assistente programma</b> (in prova, per ora solo per alcuni): una chat sotto il pre-check.</li>
  </ul>
</div>

<?php else: ?>

<div class="aih-card">
  <h3>What it is</h3>
  <p>On the request page, the <b>🤖 Create Program with AI</b> button replaces "Create from sample". You say which Calc to start from and
    what to change. The AI fills the Calc in the request's Dropbox folder and builds the ITI program. You check the price and validate:
    nothing goes to the agency or the client without your check.</p>
  <div class="aih-flow">
    <span class="step">1 · Fill in the form</span>→<span class="step">2 · The AI prepares Calc + program</span>→<span class="step">3 · "Check the Calc" email</span>→<span class="step">4 · Check and validate</span>→<span class="step">5 · Word / PDF and send</span>
  </div>
  <div class="aih-key"><b>The price stays your responsibility.</b> The AI prepares, you check.</div>
</div>

<div class="aih-card">
  <h3>How to fill it in (7 sections)</h3>
  <ol>
    <li><b>Calc and dates.</b> In "Start from", if you already made a Calc in the folder, you can start from it: the AI keeps what you
      wrote (pax sheet, jeeps, prices) and only makes the changes. Otherwise pick a Calc template. Then enter the start date and the
      program language, and tick "Dates only indicative" if the dates aren't sure.</li>
    <li><b>Guests and rooms.</b> Adults, teens (12–17) and children (0–11) with their ages, then the rooms by type. The rooms must fit the
      pax, otherwise the AI will ask.</li>
    <li><b>Days.</b> The Calc's days appear. To change a lodge, type a few letters and pick it from the list. If it isn't there, type it
      anyway and the AI will look for it. Leave it empty to keep the Calc's lodge. You can also remove days here.</li>
    <li><b>Activities to add</b>, with the day and where / when (e.g. "morning, from the lodge").</li>
    <li><b>Nights to add</b>: after which day, how many nights, where and which lodge.</li>
    <li><b>Beach extension</b>: where, nights, hotel, meals, flight and transfers, or "own arrangement" if we don't book the hotel.</li>
    <li><b>Anything else</b>: everything the AI must know, for example the day-by-day route as the client wants it, flights, a honeymoon,
      dietary needs…</li>
  </ol>
  <p>Then click <b>Send to the AI</b>. Day numbers are those of the starting Calc, before removing or adding nights.</p>
</div>

<div class="aih-card">
  <h3>Trips run by a partner (Kenya with BTG…)</h3>
  <p>When a local partner runs every service and sends one invoice, choose <b>"Trip run by a partner"</b> at the top. Instead of the template,
    days, activities, nights and beach, the form asks for three files:</p>
  <ul>
    <li><b>The Calc (Excel)</b>, required, or pick the one already in the folder in "Start from". Fill it in like this: dates and each night's
      lodge with the meals (FB / AI) in the HOTEL/LODGE column, pax in B2:B4 (adults and children apart), rooms under ROOMS TYPE, child price
      in H8 with "Child price" in I8. The <b>partner's total</b> goes on the empty row just above <i>Totals</i>: amount in ACTIVITIES (H),
      "Kenya package — partner" in ACTIVITY DESC (I). Not on a day row, and typed <b>10295</b>, not 10.295.</li>
    <li><b>The partner's program</b> (PDF / Word), required: the AI writes the days of our program from it, without the partner's name.
      It goes in the <code>partner/</code> folder.</li>
    <li><b>The partner's price</b>: BTG puts it neither in the program nor in the invoice but in the <b>mail</b> (cost per adult / child,
      total). Drag the mail from Outlook / Thunderbird (.msg / .eml), save it as PDF, or paste its text in the box. An invoice works too,
      if the price is there. The AI takes the cost from it and checks the Calc. It goes in the <code>partner/</code> folder.</li>
  </ul>
  <p><b>Minimum markup 18 %</b>: the price to the client must be at least the partner's net cost + 18 %, on the total and on each
    per-person price (adult, teen, child). Example: BTG 2659 per adult → at least 3138. If it is lower the AI stops and asks you to raise
    the price in the Calc, or to answer that Roberto agreed.</p>
  <p>Write what the partner's program doesn't say (family room, connecting rooms, Italian-speaking guide…) in "Anything else".</p>
</div>

<div class="aih-card">
  <h3>What happens next</h3>
  <ul>
    <li>The AI works the queue every few minutes and emails you at each important step.</li>
    <li><b>If it has a question</b>: answer on the page (the link is in the email) and the request goes back in the queue.</li>
    <li><b>When it's ready</b> you get a "check the Calc" email with the Calc name, the price per person, the margin, the lodge costs with
      the contract they came from, and the "To check" points.</li>
    <li><b>You check</b> the Calc in Excel (lodges, costs, price) and the program ("Programme" / "Preview" links). If something is wrong,
      fix the Calc and regenerate the program from the Calc, or send a new request. Then tick "I checked the Calc" and click
      <b>✓ Calc checked</b>.</li>
    <li>Your validation also confirms the <b>lodge costs the AI read in the contracts</b>, which will be reused for later quotes, so check
      them carefully (⚠️ = read for the first time, ✓ = already confirmed).</li>
    <li><b>Only then</b> make the Word / PDF and send as usual. The AI doesn't create files or publish anything.</li>
  </ul>
</div>

<div class="aih-card">
  <h3>Request statuses</h3>
  <table class="aih-st">
  <?php foreach (AIJ_STATUSES as $k => $s): ?>
    <tr><td><span class="aih-badge" style="background:<?= h($s['color']) ?>"><?= h($s['label']) ?></span></td><td><?= h($statusHelp['en'][$k] ?? '') ?></td></tr>
  <?php endforeach; ?>
  </table>
</div>

<div class="aih-card">
  <h3>Tips</h3>
  <ul>
    <li>The more precise you are, the fewer questions it will ask.</li>
    <li>Pick lodges and activities from the list when they're there.</li>
    <li>If a day's label in the Calc doesn't match your notes (e.g. "Crater", but the night is at Manyara), the AI follows your notes and
      flags it. Fix the label before regenerating the program, or you lose the corrected texts.</li>
    <li>A lodge that isn't in the Hub is never replaced by another one: the request stops until Roberto creates it, then "Retry".</li>
    <li>Groups bigger than the template's largest pax sheet: Roberto prices them by hand.</li>
    <li>If a request stays "In queue" for a long time, tell Roberto.</li>
  </ul>
</div>

<div class="aih-card">
  <h3>Other AI features in ITI</h3>
  <ul>
    <li><b>Calc pre-check</b>, on the final program page: lists what to fix in the Calc, what to decide, what to map and what to check.</li>
    <li><b>Translations</b>: many samples have no Spanish or German texts, and the Hub translates them on its own. If something is still
      missing, "Translate missing texts" shows in the editor.</li>
    <li><b>Program assistant</b> (trial, only for some for now): a chat below the pre-check.</li>
  </ul>
</div>

<?php endif; ?>
</div>
</main>
<?php include __DIR__ . '/../../includes/layout_footer.php'; ?>
