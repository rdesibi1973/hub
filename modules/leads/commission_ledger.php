<?php
/**
 * commission_ledger.php — 💰 Commissioni: the commissions ledger (sellers + networks), ADMIN ONLY.
 * Opens on "Venditori — mese per mese" (view=month, cl_monthly_summary(): per month and seller amount, approved / to approve,
 * paid, to pay; a cell links to the detail); view=network the same per network period; view=detail = the lines below.
 * Per beneficiary and period: da approvare, da pagare (this period + carried over), in attesa, pagato; Approve / Edit /
 * Hold / No commission / Note on each line, the penalty flag on cancellations, "Rinvia" on fixed fees, "Registra pagamento",
 * exports (internal / clean for Promoservice and Lamprati), rules and beneficiaries.
 * Logic: includes/commission_ledger_service.php (shared with the Agent API commissions_ledger, commission_set, …).
 */
require_once 'config.php';
require_once __DIR__ . '/includes/commission_ledger_service.php';
requireLogin();
if (!cl_can_see()) { header('Location: requests.php'); exit; }   // server-side: no commission data for any other role
$pageTitle = 'Commissioni';
$db = db();
cl_schema($db);

$bens   = cl_beneficiaries($db);
// Views: 'month' = sellers month by month (default), 'network' = networks by period, 'detail' = lines of one period.
$view   = (string)($_GET['view'] ?? ((isset($_GET['period']) || isset($_GET['ben']) || $_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['format'])) ? 'detail' : 'month'));
if (!in_array($view, ['month', 'network', 'detail'], true)) $view = 'month';
$nMonths = in_array((int)($_GET['months'] ?? 12), [6, 12, 24], true) ? (int)($_GET['months'] ?? 12) : 12;
$period = (string)($_GET['period'] ?? date('Y-m'));
if (!cl_period_range($period)) $period = date('Y-m');
$benSel = (int)($_GET['ben'] ?? 0);
$self   = function (array $extra = []) use ($period, $benSel) {
    return 'commission_ledger.php?' . http_build_query(array_merge(['view' => 'detail', 'period' => $period, 'ben' => $benSel ?: null], $extra));
};

// ── POST actions (PRG) ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        flash('Sessione scaduta: ricarica la pagina e riprova.', 'error');
        header('Location: ' . $self());
        exit;
    }
    $act = (string)($_POST['action'] ?? '');
    $lid = (int)($_POST['line_id'] ?? 0);
    $res = null;
    try {
        switch ($act) {
            case 'approve':  $res = cl_line_set($db, $lid, ['status' => 'approved'] + (trim((string)($_POST['note'] ?? '')) !== '' ? ['note' => $_POST['note']] : [])); break;
            case 'hold':     $res = cl_line_set($db, $lid, ['status' => 'on_hold'] + (trim((string)($_POST['note'] ?? '')) !== '' ? ['note' => $_POST['note']] : [])); break;
            case 'reject':   $res = cl_line_set($db, $lid, ['status' => 'rejected', 'note' => ($_POST['note'] ?? '') ?: 'Nessuna commissione']); break;
            case 'review':   $res = cl_line_set($db, $lid, ['status' => 'to_review']); break;
            case 'edit':
                $f = ['note' => $_POST['note'] ?? null];
                if (trim((string)($_POST['rate'] ?? '')) !== '') $f['rate'] = $_POST['rate'];
                if (trim((string)($_POST['amount'] ?? '')) !== '') $f['amount'] = $_POST['amount'];
                elseif (!empty($_POST['amount_clear'])) $f['amount'] = null;
                if (!empty($_POST['approve'])) $f['status'] = 'approved';
                $res = cl_line_set($db, $lid, $f);
                break;
            case 'penalty':  $res = cl_line_set($db, $lid, ['no_comm_on_penalty' => !empty($_POST['no_comm_on_penalty']) ? 1 : 0]); break;
            case 'postpone': $res = cl_fixed_postpone($db, $lid, (string)($_POST['note'] ?? '')); break;
            case 'approve_all':
                $res = cl_approve($db, array_map('intval', (array)($_POST['ids'] ?? [])));
                $res['error'] = $res['errors'] ? implode('; ', $res['errors']) : null;
                break;
            case 'payment':
                $alloc = trim((string)($_POST['allocate'] ?? ''));
                $res = cl_payment_add($db, ['beneficiary_id' => (int)($_POST['beneficiary_id'] ?? 0), 'amount' => $_POST['amount'] ?? null,
                    'currency' => $_POST['currency'] ?? '', 'fx_rate' => $_POST['fx_rate'] ?? null,
                    'amount_usd' => ($_POST['amount_usd'] ?? '') !== '' ? $_POST['amount_usd'] : null, 'paid_at' => $_POST['paid_at'] ?? '',
                    'reference' => $_POST['reference'] ?? '', 'paid_by' => $_POST['paid_by'] ?? '', 'note' => $_POST['note'] ?? '',
                    'allocate' => $alloc !== '' ? array_map('intval', preg_split('/[\s,;]+/', $alloc)) : 'auto']);
                break;
            case 'payment_cancel': $res = cl_payment_cancel($db, (int)($_POST['payment_id'] ?? 0), (string)($_POST['reason'] ?? 'cancelled from the page')); break;
            case 'fixed_run': $made = cl_fixed_run($db); $res = ['ok' => true, 'msg' => count($made) . ' fixed-fee line(s) made.']; break;
            case 'settings':
                [$ok, $err] = cl_settings_save($db, (string)($_POST['rules'] ?? ''));
                $res = ['ok' => $ok, 'error' => $err];
                break;
            case 'beneficiary':
                $f = array_intersect_key($_POST, array_flip(['name', 'kind', 'rule', 'cadence', 'basis', 'pay_currency', 'fixed_amount', 'fixed_currency',
                                                             'fixed_every', 'fixed_label', 'fixed_from', 'note', 'agent_id', 'referrer_id']));
                $f['active'] = !empty($_POST['active']) ? 1 : 0;
                $res = cl_beneficiary_save($db, (int)($_POST['id'] ?? 0), $f);
                break;
        }
    } catch (Throwable $e) {
        $res = ['ok' => false, 'error' => $e->getMessage()];
    }
    if ($res !== null) {
        if (!empty($res['ok'])) flash($res['msg'] ?? 'Saved.', 'success');
        if (!empty($res['error'])) flash($res['error'], 'error');
    }
    header('Location: ' . $self(['open' => $_POST['open'] ?? null]) . (isset($_POST['anchor']) ? '#' . preg_replace('/[^a-z0-9_-]/i', '', $_POST['anchor']) : ''));
    exit;
}

// ── Exports ──────────────────────────────────────────────────────
if (in_array($_GET['format'] ?? '', ['xlsx', 'xlsx_clean'], true)) {
    $clean = $_GET['format'] === 'xlsx_clean';
    $led = cl_ledger($db, $period, $benSel ?: null, $clean ? '' : 'all');
    $bin = cl_xlsx_from_rows(cl_export_table($led, $clean));
    $nm = 'commissioni_' . ($benSel && isset($bens[$benSel]) ? preg_replace('/[^A-Za-z0-9]/', '', $bens[$benSel]['name']) . '_' : '') . $period . ($clean ? '_estratto' : '') . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nm . '"');
    header('Cache-Control: no-cache, no-store');
    echo $bin;
    exit;
}

$led = $view === 'detail' ? cl_ledger($db, $period, $benSel ?: null) : null;
$sum = $view === 'detail' ? null : cl_monthly_summary($db, $view === 'network' ? 'network' : 'seller', $nMonths);
$open = (string)($_GET['open'] ?? '');
$money = function ($v, $cur = '') { return ($v < 0 ? '−' : '') . number_format(abs((float)$v), 2) . ($cur !== '' && $cur !== 'USD' ? ' ' . $cur : ''); };
$pct = function ($v) { return $v === null ? '—' : rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.') . '%'; };
$statusLbl = ['proposed' => 'proposta', 'to_review' => 'da verificare', 'approved' => 'approvata', 'on_hold' => 'sospesa', 'rejected' => 'nessuna'];
$stateLbl = ['waiting' => 'in attesa', 'payable' => 'da pagare', 'paid' => 'pagata'];
// Period choices: last 14 months + quarters of this and last year.
$periods = [];
for ($i = -1; $i < 14; $i++) $periods[] = date('Y-m', strtotime(date('Y-m-01') . ' -' . $i . ' months'));
foreach ([date('Y'), date('Y') - 1] as $y) { for ($q = 4; $q >= 1; $q--) $periods[] = $y . '-Q' . $q; $periods[] = $y . '-H2'; $periods[] = $y . '-H1'; $periods[] = (string)$y; }
if (!in_array($period, $periods, true)) array_unshift($periods, $period);
// Every POST form of the page carries the CSRF token.
$csrfInput = '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
ob_start(function ($html) use ($csrfInput) { return preg_replace('/(<form method="POST"[^>]*>)/', '$1' . $csrfInput, $html); });
include 'includes/header.php';
?>
<style>
.cl-card{background:var(--white);border-radius:10px;padding:14px 16px;box-shadow:0 1px 6px rgba(0,0,0,.06);margin-bottom:18px}
.cl-tot{display:flex;gap:14px;flex-wrap:wrap;font-size:.78rem;margin:6px 0 10px}
.cl-tot div{background:#f6f7f9;border-radius:6px;padding:5px 10px}
.cl-tot b{font-size:.92rem}
.cl-t{width:100%;font-size:.76rem;border-collapse:collapse}
.cl-t th{background:#f0f2f5;text-align:left;padding:5px 6px;font-weight:700;white-space:nowrap}
.cl-t td{padding:5px 6px;border-top:1px solid #eee;vertical-align:top}
.cl-t td.n{text-align:right;white-space:nowrap}
.cl-sec{font-weight:700;font-size:.8rem;margin:12px 0 4px;color:var(--grey-dk)}
.cl-badge{display:inline-block;border-radius:8px;padding:0 6px;font-size:.68rem;font-weight:700}
.cl-proposed{background:#E3EEFB;color:#1F5FA8}.cl-to_review{background:#FDECC8;color:#8A5A00}.cl-approved{background:#E3F3E6;color:#2E6B3E}
.cl-on_hold{background:#eee;color:#555}.cl-rejected{background:#f3e3e3;color:#8a2a2a}
.cl-why{color:var(--grey-mid);font-size:.7rem;max-width:340px}
.cl-why .rv{color:#8A5A00;font-weight:600}
.cl-act form{display:inline}
.cl-act button{font-size:.68rem;padding:1px 6px;margin:1px}
.cl-edit{display:none;margin-top:4px;padding:6px;background:#fafafa;border:1px solid #eee;border-radius:6px}
.cl-edit input{font-size:.72rem;padding:2px 4px}
details.cl-more summary{cursor:pointer;font-size:.8rem;font-weight:700;margin:6px 0}
@media (max-width:700px){.cl-t{display:block;overflow-x:auto}}
.cl-tabs{display:flex;gap:4px;flex-wrap:wrap;margin-bottom:12px;border-bottom:2px solid #e5e7eb}
.cl-tabs a{padding:7px 12px;font-size:.8rem;font-weight:600;color:var(--grey-dk);text-decoration:none;border-radius:8px 8px 0 0}
.cl-tabs a.on{background:var(--white);color:var(--red);box-shadow:0 -1px 4px rgba(0,0,0,.06);border-bottom:2px solid var(--red);margin-bottom:-2px}
.cl-tabs a:last-child{margin-left:auto;font-weight:400;font-size:.74rem}
.cm-t td{min-width:120px}
.cm-t td:first-child{min-width:110px}
.cm-a{display:block;color:inherit;text-decoration:none}
.cm-a:hover .cm-c{outline:2px solid #9bb7e0}
.cm-c{border-radius:6px;padding:4px 7px;margin-bottom:2px;font-size:.72rem;line-height:1.35;border-left:4px solid transparent}
.cm-c b{font-size:.86rem}
.cm-todo{background:#FFF6E0;border-left-color:#E0A800}.cm-due{background:#FDECEC;border-left-color:#C62828}
.cm-paid{background:#E8F5EB;border-left-color:#2E7D32}.cm-later{background:#EEF3FB;border-left-color:#5B8BD0}.cm-zero{background:#f4f4f4;border-left-color:#bbb;color:#777}
.cm-legend .cm-c{display:inline-block;margin:0 2px;padding:1px 6px}
.cm-todo-t{color:#8A5A00;font-weight:600}.cm-open{color:#C62828;font-weight:700}.cm-ok{color:#2E7D32;font-weight:600}.cm-later-t{color:#2F5E9E;font-weight:600}
.cm-d{color:var(--grey-mid);font-size:.68rem;font-weight:400}
.cm-sum td{background:#fafbfc;border-bottom:2px solid #e5e7eb}
.cm-cur td:first-child{border-left:3px solid var(--red)}
</style>

<div class="page-header">
  <div>
    <h2>💰 Commissioni</h2>
    <div class="sub"><?php if ($view === 'detail'): ?>Dettaglio <?= h($period) ?> (<?= h(date('d M Y', strtotime($led['from']))) ?> – <?= h(date('d M Y', strtotime($led['to']))) ?>)<?php else: ?><?= $view === 'network' ? 'Network per periodo' : 'Venditori mese per mese' ?><?php endif; ?> · solo admin</div>
  </div>
</div>

<div class="cl-tabs">
  <a href="commission_ledger.php" class="<?= $view === 'month' ? 'on' : '' ?>">📅 Venditori — mese per mese</a>
  <a href="commission_ledger.php?view=network" class="<?= $view === 'network' ? 'on' : '' ?>">🤝 Network — per periodo</a>
  <a href="<?= h($self()) ?>" class="<?= $view === 'detail' ? 'on' : '' ?>">📋 Dettaglio righe, approvazioni e pagamenti</a>
  <a href="commissions.php" title="Promoservice / Lamprati / Elena: report per pratica dallo split congelato, referrer e backfill">Network: report per pratica ↗</a>
</div>

<?php if ($view !== 'detail'):
  // Cell of the month table: one block per currency.
  $cellHtml = function (array $byCur, string $href, bool $future) use ($money) {
      $o = '';
      foreach ($byCur as $cur => $c) {
          $cls = abs($c['amount']) < 0.01 && $c['lines'] ? 'zero' : ($c['to_approve'] >= 0.01 || $c['on_hold'] >= 0.01 ? 'todo' : (abs($c['open']) >= 0.01 ? ($future ? 'later' : 'due') : 'paid'));
          $o .= '<div class="cm-c cm-' . $cls . '"><b>' . $money($c['amount'], $cur) . '</b>';
          if ($c['to_approve'] >= 0.01) $o .= '<div class="cm-todo-t">⏳ da approvare ' . $money($c['to_approve'], $cur) . ($c['review'] ? ' <span title="da verificare">⚠' . $c['review'] . '</span>' : '') . '</div>';
          if ($c['on_hold'] >= 0.01) $o .= '<div class="cm-todo-t">⏸ sospese ' . $money($c['on_hold'], $cur) . '</div>';
          if (abs($c['approved']) >= 0.01) $o .= '<div>✓ approvate ' . $money($c['approved'], $cur) . '</div>';
          if (abs($c['paid']) >= 0.01) $o .= '<div>💸 pagate ' . $money($c['paid'], $cur) . ($c['last_paid'] ? ' <span class="cm-d">' . h(date('j M', strtotime($c['last_paid']))) . '</span>' : '') . '</div>';
          if (abs($c['open']) >= 0.01) $o .= $future ? '<div class="cm-later-t">matura più avanti · ' . $money($c['open'], $cur) . '</div>'
                         : '<div class="cm-open">da pagare ' . $money($c['open'], $cur) . '</div>';
          elseif ($cls === 'paid') $o .= '<div class="cm-ok">✔ tutto pagato</div>';
          elseif ($cls === 'zero') $o .= '<div class="cm-d">' . $c['lines'] . ' pratic' . ($c['lines'] > 1 ? 'he' : 'a') . ' a 0</div>';
          $o .= '</div>';
      }
      return '<a class="cm-a" href="' . h($href) . '">' . $o . '</a>';
  };
  $plabel = function ($p) use ($sum) {
      if ($p === 'waiting') return 'In attesa<div class="cm-d">deposito / viaggio non ancora</div>';
      if ($p === 'older') return 'Precedenti<div class="cm-d">solo aperto / da approvare</div>';
      $r = cl_period_range($p);
      $lbl = preg_match('/^\d{4}-\d{2}$/', $p) ? ucfirst(date('F Y', strtotime($p . '-01'))) : $p;
      return h($lbl) . ($p === $sum['current'] ? '<div class="cm-d">in corso</div>' : ($r && $r[0] > date('Y-m-d') ? '<div class="cm-d">futuro</div>' : ''));
  };
  $detailHref = function ($p, $bid = 0) {
      $q = ['view' => 'detail', 'period' => in_array($p, ['waiting', 'older'], true) ? date('Y-m') : $p];
      if ($bid) $q['ben'] = $bid;
      return 'commission_ledger.php?' . http_build_query($q);
  };
  // Due now (approved, not paid, period up to the current one) and to approve, per beneficiary.
  $dueNow = []; $toApp = [];
  foreach ($sum['cells'] as $p => $byBen) {
      $payable = $p === 'older' || ($p !== 'waiting' && ($r = cl_period_range($p)) && $r[0] <= date('Y-m-d'));
      foreach ($byBen as $bid => $byCur) foreach ($byCur as $cur => $c) {
          if ($payable) $dueNow[$bid][$cur] = ($dueNow[$bid][$cur] ?? 0) + $c['open'];
          $toApp[$bid][$cur] = ($toApp[$bid][$cur] ?? 0) + $c['to_approve'];
      }
  }
?>
<div class="cl-card">
  <form method="GET" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;font-size:.78rem;margin-bottom:8px">
    <input type="hidden" name="view" value="<?= h($view) ?>">
    <label>Ultimi <select name="months" onchange="this.form.submit()"><?php foreach ([6, 12, 24] as $n): ?><option value="<?= $n ?>" <?= $n === $nMonths ? 'selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select> mesi</label>
    <span class="cm-legend"><span class="cm-c cm-todo">da approvare</span> <span class="cm-c cm-due">approvate, da pagare</span> <span class="cm-c cm-paid">pagate</span> <span class="cm-c cm-later">matura più avanti</span> <span class="cm-c cm-zero">a 0</span></span>
  </form>
  <div style="font-size:.72rem;color:var(--grey-mid);margin-bottom:8px">
    <?= $view === 'network' ? 'Ogni network nel suo periodo (trimestre / mese) secondo data di viaggio o deposito.' : 'Mese = mese del deposito (quando la commissione matura).' ?>
    Clic su una casella = le righe di quel mese, con Approva / Modifica / Registra pagamento.
  </div>
  <?php if (!$sum['beneficiaries']): ?><div style="color:var(--grey-mid)">Nessun beneficiario.</div><?php else: ?>
  <div style="overflow-x:auto">
  <table class="cl-t cm-t">
    <thead><tr><th><?= $view === 'network' ? 'Periodo' : 'Mese' ?></th>
      <?php foreach ($sum['beneficiaries'] as $b): ?><th><a href="<?= h($detailHref(date('Y-m'), $b['id'])) ?>"><?= h($b['name']) ?></a><?= $b['active'] ? '' : ' <span class="cm-d">(inattivo)</span>' ?></th><?php endforeach; ?>
      <th>Totale</th></tr></thead>
    <tbody>
      <tr class="cm-sum"><td><b>Adesso</b><div class="cm-d">da pagare oggi · da approvare</div></td>
        <?php $allDue = []; $allApp = [];
        foreach ($sum['beneficiaries'] as $bid => $b): ?><td>
          <?php $any = false; foreach (($dueNow[$bid] ?? []) as $cur => $v): if (abs($v) < 0.01) continue; $any = true; $allDue[$cur] = ($allDue[$cur] ?? 0) + $v; ?><div class="cm-open" style="font-size:.85rem"><?= $money($v, $cur) ?></div><?php endforeach; ?>
          <?php foreach (($toApp[$bid] ?? []) as $cur => $v): if ($v < 0.01) continue; $any = true; $allApp[$cur] = ($allApp[$cur] ?? 0) + $v; ?><div class="cm-todo-t">⏳ <?= $money($v, $cur) ?></div><?php endforeach; ?>
          <?= $any ? '' : '<span class="cm-ok">✔</span>' ?></td><?php endforeach; ?>
        <td><?php foreach ($allDue as $cur => $v): ?><div class="cm-open" style="font-size:.85rem"><?= $money($v, $cur) ?></div><?php endforeach; ?>
            <?php foreach ($allApp as $cur => $v): ?><div class="cm-todo-t">⏳ <?= $money($v, $cur) ?></div><?php endforeach; ?></td>
      </tr>
      <?php if (!$sum['periods']): ?><tr><td colspan="<?= count($sum['beneficiaries']) + 2 ?>" style="color:var(--grey-mid)">Nessuna commissione nel periodo.</td></tr><?php endif; ?>
      <?php foreach ($sum['periods'] as $p):
        $r = cl_period_range($p); $future = $p === 'waiting' || ($r && $r[0] > date('Y-m-d')); ?>
      <tr<?= $p === $sum['current'] ? ' class="cm-cur"' : '' ?>>
        <td style="white-space:nowrap"><a href="<?= h($detailHref($p)) ?>" style="color:inherit"><b><?= $plabel($p) ?></b></a></td>
        <?php foreach ($sum['beneficiaries'] as $bid => $b): ?>
          <td><?= isset($sum['cells'][$p][$bid]) ? $cellHtml($sum['cells'][$p][$bid], $detailHref($p, $bid), $future) : '<span class="cm-d">—</span>' ?></td>
        <?php endforeach; ?>
        <td><?= isset($sum['period_totals'][$p]) ? $cellHtml($sum['period_totals'][$p], $detailHref($p), $future) : '' ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
<?php else: ?>
<div class="cl-card">
  <form method="GET" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;font-size:.8rem">
    <input type="hidden" name="view" value="detail">
    <label>Periodo<br><select name="period" onchange="this.form.submit()" style="padding:5px 8px">
      <?php foreach ($periods as $p): ?><option value="<?= h($p) ?>" <?= $p === $period ? 'selected' : '' ?>><?= h($p) ?></option><?php endforeach; ?>
    </select></label>
    <label>Beneficiario<br><select name="ben" onchange="this.form.submit()" style="padding:5px 8px">
      <option value="">Tutti</option>
      <?php foreach ($bens as $b): ?><option value="<?= $b['id'] ?>" <?= $benSel === $b['id'] ? 'selected' : '' ?>><?= h($b['name']) ?><?= $b['active'] ? '' : ' (inactive)' ?></option><?php endforeach; ?>
    </select></label>
    <a class="btn btn-outline btn-sm" href="<?= h($self(['format' => 'xlsx'])) ?>">⬇ Excel (interno)</a>
    <a class="btn btn-outline btn-sm" href="<?= h($self(['format' => 'xlsx_clean'])) ?>" title="Per Promoservice / Lamprati: senza note né markup">⬇ Excel (estratto)</a>
  </form>
  <div style="font-size:.72rem;color:var(--grey-mid);margin-top:8px">
    Venditori: maturano col deposito, mese del deposito, base = totale fatture − note di credito, pagabili solo se approvate.
    Network: trimestre, data di viaggio (o deposito), approvate in automatico salvo cancellazioni / avvisi.
    Da pagare = righe maturate fino alla fine del periodo e non ancora pagate (anche dei periodi prima).
  </div>
</div>

<?php foreach ($led['beneficiaries'] as $g):
  $b = $g['beneficiary']; $bid = $b['id'];
  $allLines = array_merge($g['to_approve'], $g['due'], $g['waiting'], $g['paid_lines']);
  if (!$benSel && !$allLines && !$g['payments'] && !array_filter($g['balance'], function ($x) { return abs($x['due']) >= 0.01 || $x['on_account'] >= 0.01; })) continue;
?>
<div class="cl-card" id="b<?= $bid ?>">
  <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:baseline">
    <div style="font-weight:800;font-size:1rem"><?= h($b['name']) ?>
      <span style="font-weight:400;font-size:.74rem;color:var(--grey-mid)"><?= h($b['kind'] === 'seller' ? 'venditore · ' . $b['rule'] . ' · mensile' : 'network · ' . ($b['cadence'] === 'quarterly' ? 'trimestrale' : 'mensile') . ' · ' . ($b['basis'] === 'travel' ? 'data viaggio' : 'deposito')) ?> · paga in <?= h($b['pay_currency']) ?></span></div>
    <a href="<?= h($self(['ben' => $bid])) ?>" style="font-size:.74rem">solo <?= h($b['name']) ?></a>
  </div>
  <div class="cl-tot">
    <?php foreach ($g['totals'] ?: ['USD' => ['to_approve' => 0, 'due' => 0, 'carried' => 0, 'waiting' => 0, 'paid_in_period' => 0]] as $cur => $t): ?>
      <div>Da approvare <b><?= $money($t['to_approve'], $cur) ?></b></div>
      <div>Da pagare <b style="color:var(--red)"><?= $money($t['due'], $cur) ?></b><?= abs($t['carried']) >= 0.01 ? ' <span style="color:var(--grey-mid)">(di cui riportato ' . $money($t['carried'], $cur) . ')</span>' : '' ?></div>
      <div>In attesa <b><?= $money($t['waiting'], $cur) ?></b></div>
      <div>Pagato nel periodo <b><?= $money($t['paid_in_period'], $cur) ?></b></div>
    <?php endforeach; ?>
    <?php foreach ($g['balance'] as $cur => $bal): if ($bal['on_account'] >= 0.01): ?>
      <div>Acconto non allocato <b><?= $money($bal['on_account'], $cur) ?></b></div>
    <?php endif; endforeach; ?>
  </div>

  <?php
  $sections = ['to_approve' => 'Da approvare', 'due' => 'Da pagare', 'waiting' => 'In attesa (deposito / viaggio non ancora)', 'paid_lines' => 'Pagate nel periodo'];
  foreach ($sections as $sk => $slabel): if (!$g[$sk]) continue; ?>
  <div class="cl-sec"><?= h($slabel) ?> (<?= count($g[$sk]) ?>)
    <?php if ($sk === 'to_approve'): $ok = array_values(array_filter($g[$sk], function ($l) { return $l['status'] === 'proposed' && $l['rate'] !== null; })); if ($ok): ?>
      <form method="POST" style="display:inline;margin-left:8px" onsubmit="return confirm('Approvare le <?= count($ok) ?> proposte senza avvisi?')">
        <input type="hidden" name="action" value="approve_all"><input type="hidden" name="anchor" value="b<?= $bid ?>">
        <?php foreach ($ok as $l): ?><input type="hidden" name="ids[]" value="<?= (int)$l['id'] ?>"><?php endforeach; ?>
        <button class="btn btn-outline btn-sm" style="font-size:.68rem;padding:1px 8px">Approva le <?= count($ok) ?> proposte</button>
      </form>
    <?php endif; endif; ?>
  </div>
  <table class="cl-t">
    <thead><tr><th>Pratica</th><th>Agenzia</th><th>Conferma</th><th class="n">Fattura</th><th>Dep.</th><th class="n">Markup</th><th>Orangi</th><th>Prezzo sp.</th>
      <th class="n">Base</th><th class="n">%</th><th class="n">Importo</th><th class="n">Aperto</th><th>Stato</th><th>Motivi / note</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($g[$sk] as $l): $eid = 'e' . $l['id']; ?>
      <tr id="l<?= (int)$l['id'] ?>"<?= $l['cancelled'] ? ' style="background:#fff7f7"' : '' ?>>
        <td><?php if ($l['request_id']): ?><a href="request_view.php?id=<?= (int)$l['request_id'] ?>"><?= h((string)($l['folder'] ?: $l['customer'] ?: '#' . $l['request_id'])) ?></a><?php if ($l['group_folder']): ?><div class="cl-why"><?= h($l['group_folder']) ?></div><?php endif; ?>
            <?php else: ?><strong><?= h(['fixed' => 'Fisso', 'opening' => 'Saldo iniziale', 'adjustment' => 'Rettifica', 'clawback' => 'Recupero'][$l['kind']] ?? $l['kind']) ?></strong> <?= h((string)$l['period']) ?><?php endif; ?>
            <?php if ($l['kind'] === 'clawback'): ?><div class="cl-why">recupero su cancellazione (riga <?= (int)$l['parent_line_id'] ?>)</div><?php endif; ?>
            <?php if ($l['position']): ?><div class="cl-why"><?= h($l['position']) ?></div><?php endif; ?></td>
        <td><?= h((string)$l['agency']) ?></td>
        <td style="white-space:nowrap"><?= h((string)$l['confirmation_date']) ?><?php if ($l['start_date']): ?><div class="cl-why">viaggio <?= h($l['start_date']) ?></div><?php endif; ?></td>
        <td class="n"><?= $l['invoice_total'] !== null ? $money($l['invoice_total']) : '' ?><?= $l['credit_notes'] ? '<div class="cl-why">NC −' . $money($l['credit_notes']) . '</div>' : '' ?></td>
        <td><?= $l['deposit'] === null ? '' : ($l['deposit'] ? '✓ <span class="cl-why">' . h((string)$l['first_paid']) . '</span>' : '—') ?></td>
        <td class="n"><?= $l['markup'] !== null ? $pct($l['markup']) : '' ?></td>
        <td><?= $l['orangi'] === null ? '' : ($l['orangi'] ? 'sì' : 'no') ?></td>
        <td><?= $l['special_price'] === null ? '' : ($l['special_price'] ? '<b style="color:#8A5A00">sì</b>' : 'no') ?></td>
        <td class="n"><?= $l['base'] !== null ? $money($l['base']) : '' ?></td>
        <td class="n"><?= $pct($l['rate']) ?></td>
        <td class="n"><b><?= $money($l['amount'], $l['currency']) ?></b><?= $l['manual_amount'] ? '<div class="cl-why">a mano</div>' : '' ?></td>
        <td class="n"><?= abs($l['open']) >= 0.01 ? $money($l['open'], $l['currency']) : '—' ?></td>
        <td><span class="cl-badge cl-<?= h($l['status']) ?>"><?= h($statusLbl[$l['status']] ?? $l['status']) ?></span>
            <div class="cl-why"><?= h($stateLbl[$l['pay_state']] ?? $l['pay_state']) ?><?= $l['period'] ? ' · ' . h($l['period']) : '' ?></div>
            <?php if ($l['approved_by'] && $l['status'] === 'approved'): ?><div class="cl-why"><?= h($l['approved_by']) ?> <?= h(substr((string)$l['approved_at'], 0, 10)) ?></div><?php endif; ?></td>
        <td class="cl-why"><?php foreach ($l['reasons'] as $x): ?><div><?= h($x) ?></div><?php endforeach; ?>
            <?php foreach ($l['review'] as $x): ?><div class="rv">⚠ <?= h($x) ?></div><?php endforeach; ?>
            <?php if ($l['note']): ?><div style="color:#333">📝 <?= h($l['note']) ?></div><?php endif; ?>
            <?php if ($l['cancelled']): ?>
              <form method="POST" style="margin-top:3px"><input type="hidden" name="action" value="penalty"><input type="hidden" name="line_id" value="<?= (int)$l['id'] ?>">
                <input type="hidden" name="anchor" value="l<?= (int)$l['id'] ?>">
                <label style="color:#8a2a2a;font-weight:700"><input type="checkbox" name="no_comm_on_penalty" value="1" <?= $l['no_comm_on_penalty'] ? 'checked' : '' ?> onchange="this.form.submit()"> Nessuna commissione sulla penale</label>
              </form>
            <?php endif; ?></td>
        <td class="cl-act" style="white-space:nowrap">
          <?php if ($l['status'] !== 'approved' && $l['kind'] !== 'clawback'): ?>
            <form method="POST"><input type="hidden" name="action" value="approve"><input type="hidden" name="line_id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="anchor" value="b<?= $bid ?>"><button class="btn btn-red btn-sm" <?= $l['rate'] === null && !$l['manual_amount'] && $l['kind'] === 'commission' ? 'disabled title="Imposta prima la %"' : '' ?>>Approva</button></form>
          <?php endif; ?>
          <button type="button" class="btn btn-outline btn-sm" onclick="var e=document.getElementById('<?= $eid ?>');e.style.display=e.style.display==='block'?'none':'block'">Modifica</button>
          <?php if ($l['kind'] === 'commission' && $l['status'] !== 'on_hold'): ?>
            <form method="POST"><input type="hidden" name="action" value="hold"><input type="hidden" name="line_id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="anchor" value="b<?= $bid ?>"><button class="btn btn-outline btn-sm">Sospendi</button></form>
          <?php endif; ?>
          <?php if ($l['kind'] === 'commission' && $l['status'] !== 'rejected'): ?>
            <form method="POST" onsubmit="return confirm('Nessuna commissione su questa pratica?')"><input type="hidden" name="action" value="reject"><input type="hidden" name="line_id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="anchor" value="b<?= $bid ?>"><button class="btn btn-outline btn-sm">Nessuna</button></form>
          <?php endif; ?>
          <?php if ($l['kind'] === 'fixed' && abs($l['allocated']) < 0.01): ?>
            <button type="button" class="btn btn-outline btn-sm" onclick="var n=prompt('Rinvia al periodo successivo — nota:','');if(n!==null){var f=document.getElementById('pp<?= (int)$l['id'] ?>');f.note.value=n;f.submit();}">Rinvia</button>
            <form method="POST" id="pp<?= (int)$l['id'] ?>"><input type="hidden" name="action" value="postpone"><input type="hidden" name="line_id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="note" value=""><input type="hidden" name="anchor" value="b<?= $bid ?>"></form>
          <?php endif; ?>
          <div class="cl-edit" id="<?= $eid ?>">
            <form method="POST">
              <input type="hidden" name="action" value="edit"><input type="hidden" name="line_id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="anchor" value="l<?= (int)$l['id'] ?>">
              <?php if ($l['kind'] === 'commission'): ?>% <input type="number" name="rate" step="0.01" min="0" max="30" value="<?= $l['rate'] !== null ? h((string)$l['rate']) : '' ?>" style="width:58px"><?php endif; ?>
              importo <input type="number" name="amount" step="0.01" value="" placeholder="<?= h(number_format($l['amount'], 2, '.', '')) ?>" style="width:84px">
              <?php if ($l['manual_amount']): ?><label><input type="checkbox" name="amount_clear" value="1"> = % × base</label><?php endif; ?><br>
              nota <input type="text" name="note" value="<?= h((string)$l['note']) ?>" style="width:220px"><br>
              <label><input type="checkbox" name="approve" value="1"> e approva</label>
              <button class="btn btn-red btn-sm">Salva</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endforeach; ?>

  <?php if ($g['payments']): ?>
  <div class="cl-sec">Pagamenti nel periodo</div>
  <table class="cl-t">
    <thead><tr><th>Data</th><th class="n">Importo</th><th class="n">Cambio</th><th class="n">USD</th><th>Riferimento</th><th>Pagato da</th><th>Allocato su</th><th class="n">In acconto</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($g['payments'] as $p): ?>
      <tr><td><?= h($p['paid_at']) ?></td><td class="n"><?= $money($p['amount'], $p['currency']) ?></td><td class="n"><?= $p['fx_rate'] !== null ? h((string)$p['fx_rate']) : '' ?></td>
        <td class="n"><?= $p['amount_usd'] !== null ? $money($p['amount_usd']) : '' ?></td><td><?= h((string)$p['reference']) ?></td><td><?= h((string)$p['paid_by']) ?></td>
        <td class="cl-why"><?= h(implode(', ', array_map(function ($a) use ($money) { return '#' . $a['line_id'] . ' ' . $money($a['amount']); }, $p['allocation']))) ?></td>
        <td class="n"><?= $p['on_account'] >= 0.01 ? $money($p['on_account'], $p['currency']) : '' ?></td>
        <td><form method="POST" onsubmit="var r=prompt('Annulla il pagamento — motivo:');if(!r)return false;this.reason.value=r;return true;">
          <input type="hidden" name="action" value="payment_cancel"><input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="reason" value=""><input type="hidden" name="anchor" value="b<?= $bid ?>">
          <button class="btn btn-outline btn-sm" style="font-size:.66rem;padding:0 6px">Annulla</button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <details class="cl-more" <?= $open === 'pay' . $bid ? 'open' : '' ?>>
    <summary>Registra pagamento — <?= h($b['name']) ?></summary>
    <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end;font-size:.76rem">
      <input type="hidden" name="action" value="payment"><input type="hidden" name="beneficiary_id" value="<?= $bid ?>"><input type="hidden" name="anchor" value="b<?= $bid ?>">
      <label>Importo<br><input type="number" name="amount" step="0.01" min="0.01" required style="width:100px"></label>
      <label>Valuta<br><select name="currency"><?php foreach (CL_CURRENCIES as $c): ?><option <?= $c === $b['pay_currency'] ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></label>
      <label title="EUR: USD per EUR (es. 1.1494) · TSH: TSH per USD (es. 2450)">Cambio<br><input type="number" name="fx_rate" step="0.000001" style="width:90px"></label>
      <label title="Lasciare vuoto per calcolarlo dal cambio">USD<br><input type="number" name="amount_usd" step="0.01" style="width:90px"></label>
      <label>Data<br><input type="date" name="paid_at" value="<?= date('Y-m-d') ?>"></label>
      <label>Riferimento<br><input type="text" name="reference" placeholder="fattura / bonifico" style="width:140px"></label>
      <label>Pagato da<br><input type="text" name="paid_by" style="width:100px" value="<?= h($b['pay_currency'] === 'TSH' ? 'Greyson' : ($b['kind'] === 'seller' ? 'Savannah Holidays' : '')) ?>"></label>
      <label title="Id delle righe da pagare per prime (vuoto = dalla più vecchia)">Righe<br><input type="text" name="allocate" placeholder="auto" style="width:80px"></label>
      <label>Nota<br><input type="text" name="note" style="width:140px"></label>
      <button class="btn btn-red btn-sm">Registra</button>
    </form>
  </details>
</div>
<?php endforeach; ?>

<?php if (!$led['beneficiaries']): ?><div class="cl-card" style="color:var(--grey-mid)">Nessuna riga.</div><?php endif; ?>
<?php endif; // detail view ?>

<details class="cl-card cl-more" <?= $open === 'setup' ? 'open' : '' ?>>
  <summary>Beneficiari, quote fisse e regole</summary>
  <table class="cl-t" style="margin-bottom:10px">
    <thead><tr><th>Nome</th><th>Tipo</th><th>Regola</th><th>Cadenza</th><th>Matura</th><th>Valuta</th><th>Fisso</th><th>Ogni</th><th>Etichetta</th><th>Da</th><th>Attivo</th><th></th></tr></thead>
    <tbody>
    <?php foreach (array_merge($bens, [0 => ['id' => 0, 'name' => '', 'kind' => 'seller', 'rule' => 'manual', 'cadence' => 'monthly', 'basis' => 'deposit', 'pay_currency' => 'USD',
                                             'fixed_amount' => null, 'fixed_currency' => null, 'fixed_every' => null, 'fixed_label' => null, 'fixed_from' => null, 'active' => 1, 'agent_id' => null, 'referrer_id' => null]]) as $b): $fid = 'bf' . (int)$b['id']; ?>
      <tr>
        <td><form method="POST" id="<?= $fid ?>" style="margin:0"><input type="hidden" name="action" value="beneficiary"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>"><input type="hidden" name="open" value="setup">
            <input type="text" name="name" value="<?= h($b['name']) ?>" placeholder="Nuovo" style="width:120px"></form>
            <?php if ($b['id']): ?><div class="cl-why"><?= $b['agent_id'] ? 'agent ' . (int)$b['agent_id'] : '' ?><?= $b['referrer_id'] ? 'referrer ' . (int)$b['referrer_id'] : '' ?></div><?php else: ?>
            <input type="number" name="agent_id" form="<?= $fid ?>" placeholder="agent id" style="width:70px"> <input type="number" name="referrer_id" form="<?= $fid ?>" placeholder="ref id" style="width:60px"><?php endif; ?></td>
        <td><select name="kind" form="<?= $fid ?>"><?php foreach (['seller', 'network'] as $k): ?><option <?= $b['kind'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></td>
        <td><select name="rule" form="<?= $fid ?>"><?php foreach (CL_RULES as $k): ?><option <?= $b['rule'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></td>
        <td><select name="cadence" form="<?= $fid ?>"><?php foreach (['monthly', 'quarterly'] as $k): ?><option <?= $b['cadence'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></td>
        <td><select name="basis" form="<?= $fid ?>"><?php foreach (['deposit', 'travel'] as $k): ?><option <?= $b['basis'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></td>
        <td><select name="pay_currency" form="<?= $fid ?>"><?php foreach (CL_CURRENCIES as $k): ?><option <?= $b['pay_currency'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></td>
        <td><input type="number" name="fixed_amount" form="<?= $fid ?>" step="0.01" value="<?= h((string)$b['fixed_amount']) ?>" style="width:70px">
            <select name="fixed_currency" form="<?= $fid ?>"><option value=""></option><?php foreach (CL_CURRENCIES as $k): ?><option <?= $b['fixed_currency'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></td>
        <td><select name="fixed_every" form="<?= $fid ?>"><option value=""></option><?php foreach (['month', 'semester'] as $k): ?><option <?= $b['fixed_every'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></td>
        <td><input type="text" name="fixed_label" form="<?= $fid ?>" value="<?= h((string)$b['fixed_label']) ?>" style="width:90px"></td>
        <td><input type="date" name="fixed_from" form="<?= $fid ?>" value="<?= h((string)$b['fixed_from']) ?>"></td>
        <td style="text-align:center"><input type="checkbox" name="active" value="1" form="<?= $fid ?>" <?= $b['active'] ? 'checked' : '' ?>></td>
        <td><button class="btn btn-outline btn-sm" form="<?= $fid ?>"><?= $b['id'] ? 'Salva' : '+ Aggiungi' ?></button></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="POST" style="margin-bottom:12px"><input type="hidden" name="action" value="fixed_run"><input type="hidden" name="open" value="setup">
    <button class="btn btn-outline btn-sm">Crea le quote fisse fino a oggi</button> <span class="cl-why">(lo fa anche il cron ogni notte)</span></form>
  <form method="POST">
    <input type="hidden" name="action" value="settings"><input type="hidden" name="open" value="setup">
    <div style="font-size:.78rem;font-weight:700;margin-bottom:4px">Regole delle percentuali (skill staff-compensations §2–3) — JSON</div>
    <textarea name="rules" rows="16" style="width:100%;font-family:monospace;font-size:.72rem"><?= h(json_encode(cl_settings($db), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></textarea>
    <button class="btn btn-red btn-sm" style="margin-top:6px">Salva regole</button>
    <span class="cl-why">Valgono per le nuove proposte; le righe già create non cambiano.</span>
  </form>
</details>
<?php include 'includes/footer.php'; ?>
