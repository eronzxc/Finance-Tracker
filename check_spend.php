<?php
// JSON endpoint used by the pre-save warning modal. Read-only: never writes.
session_start();
require 'db.php';
require 'budget_lib.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['warnings' => []]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['warnings' => []]);
    exit;
}

$amount = (float) ($_POST['amount'] ?? 0);
$cat    = (int)   ($_POST['category_id'] ?? 0);
$date   = $_POST['date'] ?? '';
$tx_id  = (int)   ($_POST['transaction_id'] ?? 0);

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    echo json_encode(['warnings' => []]);
    exit;
}

try {
    $warnings = sentimo_check_expense($pdo, (int)$_SESSION['user_id'], $cat, $amount, $date, $tx_id);
} catch (Throwable $e) {
    $warnings = []; // never block saving because the checker failed
}
echo json_encode(['warnings' => $warnings]);
