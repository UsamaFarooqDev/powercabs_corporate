<?php
/**
 * Auto-cancels this company's stale corporate bookings: rides still waiting
 * for a driver (pending/scheduled/searching) whose pickup time passed more
 * than CLEANUP_GRACE_SECONDS ago.
 *
 * Why the grace window: "Book Now" stores pickup time = the moment of booking,
 * and `enroute_at` holds the browser's wall-clock digits (not true UTC). With
 * no grace, every Book Now ride was already "in the past" on the next page
 * load and got cancelled before the dispatcher could assign a driver.
 */
session_start();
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
    $rows = $supabase->select('rides', ['cid' => $cid], 'id,status,source,driver_id,enroute_at', 'enroute_at.asc');

    $cancelled = 0;
    foreach ($rows as $r) {
        // Never touch driver-app / dispatcher rides that happen to share the cid.
        $source = strtolower(trim((string)($r['source'] ?? '')));
        if (!in_array($source, ['corporate', 'corporate meet_and_greet'], true)) continue;

        $status = strtolower(trim((string)($r['status'] ?? '')));
        if (!in_array($status, ['pending', 'scheduled', 'searching'], true)) continue;

        // A driver is already attached — leave it to the driver/dispatcher.
        if (!empty($r['driver_id'])) continue;

        $pt = (string)($r['enroute_at'] ?? '');
        if ($pt === '') continue;

        // enroute_at holds wall-clock digits; compare them as such (drop the +00:00).
        $ts = strtotime(substr(preg_replace('/[T]/', ' ', $pt), 0, 19));
        if ($ts === false || $ts >= $cutoff) continue;

        $supabase->update('rides', ['id' => $r['id'], 'cid' => $cid], ['status' => 'Cancelled']);
        $cancelled++;
    }

    echo json_encode(['success' => true, 'cancelled' => $cancelled]);
} catch (Throwable $e) {
    error_log('[cleanup_rides] ' . $e->getMessage());
    echo json_encode(['success' => false]);
}
