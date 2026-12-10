<?php
require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/auth.php';

function db(): PDO { global $pdo; return $pdo; }

function requireInvoiceAccess(): void { require_permission('invoices'); }

function isInvoiceAdmin(): bool {
    return in_array(current_user()['role_name'] ?? '', ['admin', 'manager']);
}

if (!function_exists('flash')) {
    function flash(string $msg, string $type = 'success'): void {
        start_session();
        $_SESSION['flash'][] = ['type' => $type, 'message' => $msg];
    }
}
if (!function_exists('getFlash')) {
    function getFlash(): ?array {
        start_session();
        if (!empty($_SESSION['flash'])) {
            $f = $_SESSION['flash'][0]; array_shift($_SESSION['flash']);
            return ['msg' => $f['message'], 'type' => $f['type']];
        }
        return null;
    }
}

function h(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// Constants, numbering, recalculation, credit notes, payments, folder status,
// PDF, import: shared with the Agent API.
require_once __DIR__ . '/includes/invoice_service.php';

// An uncaught error on an invoices page is logged and shown as a readable message, never a bare HTTP 500.
if (PHP_SAPI !== 'cli') {
    set_exception_handler(function (Throwable $e): void {
        error_log('Invoices uncaught (' . ($_SERVER['REQUEST_URI'] ?? '?') . ', user ' . (current_user()['username'] ?? '?') . '): '
                  . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        while (ob_get_level() > 0) ob_end_clean();
        if (!headers_sent()) http_response_code(500);
        $msg  = 'A technical error stopped this page (' . date('d M Y H:i') . '). It has been logged: tell Roberto the time shown here.';
        $json = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false
             || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
        if ($json) {
            if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'success' => false, 'error' => $msg]);
            return;
        }
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Invoices — error</title></head>'
           . '<body style="font-family:sans-serif;max-width:640px;margin:60px auto;padding:0 20px">'
           . '<h2 style="color:#B03A2E">Something went wrong</h2><p>' . h($msg) . '</p>'
           . '<p><a href="invoices.php">Back to invoices</a></p></body></html>';
    });
}
