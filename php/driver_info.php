<?php
/**
 * Returns the assigned driver's public details for one of this company's rides.
 * GET ?ride_id=<uuid>  →  { success, driver: {...}, ride_status }
 *
 * Only exposes what a passenger needs (name, phone, photo, vehicle) — never
 * licence numbers, documents, IBAN, PPSN etc. from the drivers table.
 */
session_start();
// Read-only use of the session: release its file lock now so this request
// does not serialise the page's other AJAX calls (and page loads) behind
// its Supabase round-trips. $_SESSION stays readable after this.
session_write_close();
require_once __DIR__ . '/../auth/supabase.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user']) || empty($_SESSION['user']['cid'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

$cid    = $_SESSION['user']['cid'];
$rideId = trim((string)($_GET['ride_id'] ?? ''));
if ($rideId === '' || !preg_match('/^[0-9a-fA-F-]{36}$/', $rideId)) {
    echo json_encode(['success' => false, 'message' => 'Invalid ride.']);
    exit;
}

// Statuses for which a driver is (or was) attached to the ride.
const DRIVER_INFO_STATUSES = ['assigned', 'enroute', 'en_route', 'en route', 'arrived', 'in_progress', 'in progress', 'dropoff_requested', 'completed'];

try {
    $supabase = new SupabaseClient(true);

    // Ownership check: ride must belong to this company and be a corporate booking.
    $rides = $supabase->select('rides', ['id' => $rideId, 'cid' => $cid], 'id,status,source,cid,booking_label,meta,driver_id,vehicle_number', null, 1);
    $ride  = $rides[0] ?? null;
    if (!$ride || corporate_ride_kind($ride) === null) {
        echo json_encode(['success' => false, 'message' => 'Ride not found.']);
        exit;
    }

    $status = strtolower(trim((string)($ride['status'] ?? '')));
    if (!in_array($status, DRIVER_INFO_STATUSES, true)) {
        echo json_encode(['success' => false, 'message' => 'Driver details are available once a driver is assigned.']);
        exit;
    }

    $driverId = trim((string)($ride['driver_id'] ?? ''));
    if ($driverId === '') {
        echo json_encode(['success' => false, 'message' => 'No driver has been linked to this ride yet.']);
        exit;
    }

    $drivers = $supabase->select(
        'drivers',
        ['id' => $driverId],
        'id,full_name,phone,profile_pic_url,vehicle_make,vehicle_model,vehicle_number,plate_no,car_color,no_seats',
        null,
        1
    );
    $d = $drivers[0] ?? null;
    if (!$d) {
        echo json_encode(['success' => false, 'message' => 'Driver details could not be found.']);
        exit;
    }

    $plate = trim((string)($d['plate_no'] ?? ''));
    if ($plate === '') $plate = trim((string)($d['vehicle_number'] ?? ''));
    if ($plate === '') $plate = trim((string)($ride['vehicle_number'] ?? ''));

    echo json_encode([
        'success'     => true,
        'ride_status' => $status,
        'driver'      => [
            'name'          => (string)($d['full_name'] ?? ''),
            'phone'         => (string)($d['phone'] ?? ''),
            'photo'         => (string)($d['profile_pic_url'] ?? ''),
            'vehicle_make'  => (string)($d['vehicle_make'] ?? ''),
            'vehicle_model' => (string)($d['vehicle_model'] ?? ''),
            'plate'         => $plate,
            'color'         => (string)($d['car_color'] ?? ''),
            'seats'         => (string)($d['no_seats'] ?? ''),
        ],
    ]);
} catch (Throwable $e) {
    error_log('[driver_info] ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Could not load driver details. Please try again.']);
}
