<?php
/**
 * Auto-cancels this company's stale corporate bookings: rides still waiting
 * for a driver (pending/scheduled/searching) whose pickup time passed more
 * than CLEANUP_GRACE_SECONDS ago.
 *
 * Why the grace window: "Book Now" stores pickup time = the moment of booking,
 * so with no grace every Book Now ride would already be "in the past" on the
 * next page load and get cancelled before the dispatcher could assign a driver.
 *
 * scheduled_at / enroute_at hold true UTC instants (see the pickup-time
 * contract in auth/supabase.php), so they compare directly against time().
 */
session_start();
// Read-only use of the session: release its file lock now so this request
// does not serialise the page's other AJAX calls (and page loads) behind
// its Supabase round-trips. $_SESSION stays readable after this.
session_write_close();
require_once __DIR__ . '/../auth/supabase.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user']) || empty($_SESSION['user']['cid'])) {
    echo json_encode(['success' => false]);
    exit;
}

const CLEANUP_GRACE_SECONDS = 3 * 3600;

$cid   = $_SESSION['user']['cid'];
$cutoff = time() - CLEANUP_GRACE_SECONDS;

try {
    $supabase = new SupabaseClient(true);
    $rows = $supabase->select('rides', ['cid' => $cid], 'id,status,source,cid,booking_label,meta,driver_id,scheduled_at,enroute_at,created_at', 'created_at.asc');

    $cancelled = 0;
    foreach ($rows as $r) {
        // Never touch driver-app / dispatcher rides that happen to share the cid.
        if (corporate_ride_kind($r) === null) continue;

        $status = strtolower(trim((string)($r['status'] ?? '')));
        if (!in_array($status, ['pending', 'scheduled', 'searching'], true)) continue;

        // A driver is already attached — leave it to the driver/dispatcher.
        if (!empty($r['driver_id'])) continue;

        $pt = corporate_ride_pickup_instant($r);
        if ($pt === '') continue;

        $ts = strtotime($pt); // offset-bearing UTC instant
        if ($ts === false || $ts >= $cutoff) continue;

        $supabase->update('rides', ['id' => $r['id'], 'cid' => $cid], ['status' => 'Cancelled']);
        $cancelled++;
    }

    echo json_encode(['success' => true, 'cancelled' => $cancelled]);
} catch (Throwable $e) {
    error_log('[cleanup_rides] ' . $e->getMessage());
    echo json_encode(['success' => false]);
}
