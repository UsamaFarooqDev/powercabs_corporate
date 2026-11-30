<?php
session_start();
// Read-only use of the session: release its file lock now so this request
// does not serialise the page's other AJAX calls (and page loads) behind
// its Supabase round-trips. $_SESSION stays readable after this.
session_write_close();
require_once __DIR__ . '/../auth/supabase.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}

if (!isset($_SESSION['user'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
}

$employee_id = htmlspecialchars(trim($_POST['id'] ?? ''));

if ($employee_id === '') {
    echo json_encode(['success' => false, 'message' => 'Employee ID is required.']);
    exit;
}

$cid = $_SESSION['user']['cid'] ?? '';

try {
    $supabase = new SupabaseClient(true);
    // Confirm this employee belongs to the logged-in company before deleting.
    $existing = $supabase->select('corporate_employees', ['corp_id' => $employee_id, 'cid' => $cid], 'corp_id', null, 1);
    if (empty($existing)) {
        echo json_encode(['success' => false, 'message' => 'Employee not found.']);
        exit;
    }
    $supabase->delete('corporate_employees', ['corp_id' => $employee_id]);
    echo json_encode(['success' => true, 'message' => 'Employee removed successfully.']);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Error removing employee.']);
}
