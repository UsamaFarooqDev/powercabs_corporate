<?php
session_start();
// Read-only use of the session: release its file lock now so this request
// does not serialise the page's other AJAX calls (and page loads) behind
// its Supabase round-trips. $_SESSION stays readable after this.
session_write_close();
require_once __DIR__ . '/../auth/supabase.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user']) || empty($_SESSION['user']['cid'])) {
    echo json_encode(['success' => false, 'message' => 'User not logged in']);
    exit;
}

$cid = $_SESSION['user']['cid'];

try {
    $supabase = new SupabaseClient(true);
    $rides = corporate_fetch_rides($supabase, $cid, 100);
    // Driver name for the "Driver X has been assigned/arrived" toasts.
    $rides = corporate_attach_driver_names($supabase, $rides);

    $totalRides = count($rides);
    $pendingRides = 0;
    $expense = 0.0;
    foreach ($rides as $ride) {
        if (in_array($ride['status'] ?? '', ['Pending', 'Searching', 'Scheduled'])) {
            $pendingRides++;
        }
        if (($ride['status'] ?? '') === 'Completed') {
            $expense += floatval($ride['fare'] ?? 0);
        }
    }

    echo json_encode([
        'success' => true,
        'rides' => $rides,
        'stats' => [
            'totalRides' => $totalRides,
            'pendingRides' => $pendingRides,
            'expense' => round($expense, 2),
        ],
    ]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Failed to load rides']);
}
?>
