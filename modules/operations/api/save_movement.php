<?php
require_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../includes/ops_service.php';   // night confirmation: ops_is_night_movement(), ops_movements_schema()
require_permission('operations');

ob_start();
header('Content-Type: application/json');

function normalise_time($v) {
    $v = trim($v);
    if ($v === '') return null;
    $v = preg_replace('/[,.]/', ':', $v);             // 10,30 → 10:30
    if (preg_match('/^(\d{1,2}):(\d{2})/', $v, $m))
        return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
    if (preg_match('/^(\d{3,4})$/', $v, $m)) {        // 1030 → 10:30
        $s = str_pad($m[1], 4, '0', STR_PAD_LEFT);
        return substr($s, 0, 2) . ':' . substr($s, 2, 2);
    }
    return null;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['error' => 'POST only']);
    exit;
}

$id            = (int)($_POST['id'] ?? 0);
$move_date     = $_POST['move_date']     ?? '';
$movement_type = $_POST['movement_type'] ?? '';
$client_name   = trim($_POST['client_name']   ?? '');
$pax           = max(1, (int)($_POST['pax'] ?? 1));
$flight        = trim($_POST['flight']        ?? '');
$move_time     = normalise_time($_POST['move_time'] ?? '');
$pickup        = trim($_POST['pickup']        ?? '');
$dropoff       = trim($_POST['dropoff']       ?? '');
$driver        = trim($_POST['driver']        ?? '');
$notes         = trim($_POST['notes']         ?? '');
$dropbox_folder = trim($_POST['dropbox_folder'] ?? '');

if (!$move_date || !in_array($movement_type, ['Arrival', 'Departure', 'Transfer'])) {
    echo json_encode(['error' => 'Date and movement type are required']);
    exit;
}

try {
    // Duplicate check — same date + type + client + flight
    $dupSql = 'SELECT id FROM movements WHERE move_date = ? AND movement_type = ? AND client_name = ? AND COALESCE(flight,"") = ?';
    $dupParams = [$move_date, $movement_type, $client_name, $flight];
    if ($id) { $dupSql .= ' AND id != ?'; $dupParams[] = $id; }
    $dup = $pdo->prepare($dupSql);
    $dup->execute($dupParams);
    if ($dup->fetch()) {
        echo json_encode(['error' => 'duplicate', 'duplicate' => true,
            'message' => "Duplicate: a {$movement_type} for \"{$client_name}\" on {$move_date}" . ($flight ? " ({$flight})" : '') . " already exists."]);
        exit;
    }

    // Night shift (00:00–06:00, 21 Dec 2026): the daily list shows the row on the evening before, so a person
    // confirms the flight date and the night the driver goes (dialog night_confirm.js) before it is saved.
    // An edit that keeps an already confirmed date / time / type needs no new confirmation.
    ops_movements_schema($pdo);
    $nightBy = $nightAt = null;
    if (ops_is_night_movement($movement_type, $move_time)) {
        $old = null;
        if ($id) {
            $st = $pdo->prepare('SELECT move_date, move_time, movement_type, night_confirmed_by, night_confirmed_at FROM movements WHERE id = ?');
            $st->execute([$id]);
            $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $same = $old && $old['night_confirmed_at'] && $old['move_date'] === $move_date
             && substr((string)$old['move_time'], 0, 5) === $move_time && $old['movement_type'] === $movement_type;
        if ($same) {
            [$nightBy, $nightAt] = [$old['night_confirmed_by'], $old['night_confirmed_at']];
        } elseif (($_POST['night_confirmed'] ?? '') !== '1') {
            ob_end_clean();
            echo json_encode(['ok' => false, 'need_night_confirm' => true,
                'night' => ['client' => $client_name, 'type' => $movement_type, 'date' => $move_date, 'time' => $move_time, 'flight' => $flight]]);
            exit;
        } else {
            $u = current_user();
            $nightBy = mb_substr($u['full_name'] ?: $u['username'] ?: 'unknown', 0, 100);
            $nightAt = date('Y-m-d H:i:s');
        }
    }

    if ($id) {
        $pdo->prepare('UPDATE movements SET move_date=?,movement_type=?,client_name=?,pax=?,flight=?,move_time=?,pickup=?,dropoff=?,driver=?,notes=?,dropbox_folder=?,night_confirmed_by=?,night_confirmed_at=? WHERE id=?')
            ->execute([$move_date,$movement_type,$client_name,$pax,$flight?:null,$move_time,$pickup,$dropoff,$driver,$notes?:null,$dropbox_folder?:null,$nightBy,$nightAt,$id]);
        ob_end_clean();
        echo json_encode(['ok' => true, 'action' => 'updated', 'id' => $id]);
    } else {
        $stmt = $pdo->prepare('INSERT INTO movements (move_date,movement_type,client_name,pax,flight,move_time,pickup,dropoff,driver,notes,dropbox_folder,night_confirmed_by,night_confirmed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$move_date,$movement_type,$client_name,$pax,$flight?:null,$move_time,$pickup,$dropoff,$driver,$notes?:null,$dropbox_folder?:null,$nightBy,$nightAt]);
        ob_end_clean();
        echo json_encode(['ok' => true, 'action' => 'created', 'id' => $pdo->lastInsertId()]);
    }
} catch (Exception $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
