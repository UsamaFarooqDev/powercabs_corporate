<?php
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

$cid         = $_SESSION['user']['cid'];
$employeeId  = isset($_GET['employee_id']) ? trim((string)$_GET['employee_id']) : '';
$fromDate    = isset($_GET['from']) ? trim((string)$_GET['from']) : '';
$toDate      = isset($_GET['to'])   ? trim((string)$_GET['to'])   : '';

if ($employeeId === '') {
    echo json_encode(['success' => false, 'message' => 'Employee is required']);
    exit;
}

try {
    $supabase = new SupabaseClient(true);
    $rows = $supabase->select('rides',
        ['cid' => $cid, 'employee_id' => $employeeId],
        'id,status,source,cid,booking_label,meta,pickup_addr,dest_addr,scheduled_at,enroute_at,created_at,vehicle_number,distance_km,fare_eur',
        'created_at.desc'
    );
    $rides = array_values(array_filter($rows, function ($r) {
        return corporate_ride_kind($r) !== null && strtolower((string)($r['status'] ?? '')) === 'completed';
    }));

    // Optional date range filter on pickupTime (client supplies YYYY-MM-DD)
    if ($fromDate !== '' || $toDate !== '') {
        $fromTs = $fromDate !== '' ? strtotime($fromDate . ' 00:00:00') : null;
        $toTs   = $toDate   !== '' ? strtotime($toDate   . ' 23:59:59') : null;
        $rides = array_values(array_filter($rides, function ($r) use ($fromTs, $toTs) {
            // Both sides are Europe/Dublin wall-clock strings with no offset,
            // so strtotime() compares them consistently in PHP's default tz.
            $pt = corporate_ride_pickup_local($r);
            $ts = $pt ? strtotime($pt) : false;
            if (!$ts) return false;
            if ($fromTs !== null && $ts < $fromTs) return false;
            if ($toTs   !== null && $ts > $toTs)   return false;
            return true;
        }));
    }

    // Canonical charge field on rides is fare_eur.
    $out = [];
    foreach ($rides as $r) {
        $charge = $r['fare_eur'] ?? 0;
        $isMeetGreet = corporate_is_meet_greet_ride($r);
        // rides has no guest_name column; corporate keeps it in meta.
        $meta = is_string($r['meta'] ?? null) ? json_decode($r['meta'], true) : ($r['meta'] ?? null);
        $guestNameField = trim((string)(is_array($meta) ? ($meta['guest_name'] ?? '') : ''));
        $out[] = [
            'id'             => $r['id']             ?? null,
            'pickup'         => $r['pickup_addr']    ?? '',
            'destination'    => $r['dest_addr']      ?? '',
            'pickupTime'     => corporate_ride_pickup_local($r),
            'vehicle_number' => $r['vehicle_number'] ?? '',
            'distance'       => $r['distance_km']    ?? '',
            'charge'         => floatval($charge),
            'source'         => $r['source']         ?? '',
            'guest_name'     => $guestNameField,
            'ride_kind'      => $isMeetGreet ? 'meet_and_greet' : 'corporate_ride',
            'ride_kind_label'=> $isMeetGreet ? 'Meet & Greet' : 'Corporate Ride',
        ];
    }

    echo json_encode(['success' => true, 'rides' => $out]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Failed to load rides']);
}
