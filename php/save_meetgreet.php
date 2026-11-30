<?php
session_start();
// Read-only use of the session: release its file lock now so this request
// does not serialise the page's other AJAX calls (and page loads) behind
// its Supabase round-trips. $_SESSION stays readable after this.
session_write_close();
require_once __DIR__ . '/../auth/supabase.php';
require_once __DIR__ . '/../auth/fare_calculator.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user']) || empty($_SESSION['user']['cid'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$user        = $_SESSION['user'];
$cid         = $user['cid'];
$companyName = trim((string)($user['name'] ?? ''));

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    echo json_encode(['success' => false, 'message' => 'Invalid payload']);
    exit;
}

// ── Validate required fields ──
$baseRequired = ['pickup', 'dropoff', 'flight_no', 'flight_time', 'fare', 'distance', 'carType'];
foreach ($baseRequired as $f) {
    if (!array_key_exists($f, $data) || $data[$f] === '' || $data[$f] === null) {
        echo json_encode(['success' => false, 'message' => "Missing field: $f"]);
        exit;
    }
}
$passengerType = trim((string)($data['passenger_type'] ?? 'employee'));
$isEmployee    = in_array($passengerType, ['employee', 'both'], true);
$isGuest       = in_array($passengerType, ['guest', 'both'], true);
$guestName     = trim((string)($data['guest_name']  ?? ''));
$guestPhone    = trim((string)($data['guest_phone'] ?? ''));

if ($isEmployee && (empty($data['employee_id']) || empty($data['employee_name']))) {
    echo json_encode(['success' => false, 'message' => 'Employee is required.']);
    exit;
}
if ($isGuest && $guestName === '') {
    echo json_encode(['success' => false, 'message' => 'Guest name is required.']);
    exit;
}

// M&G is always a scheduled pickup: the picked Europe/Dublin time → UTC instant.
// Never fall back to "now".
$pickupTimeIso = corporate_pickup_time_to_utc((string)$data['flight_time']);
if ($pickupTimeIso === null) {
    echo json_encode(['success' => false, 'message' => 'Please pick a valid flight date and time.']);
    exit;
}
if (strtotime($pickupTimeIso) <= time()) {
    echo json_encode(['success' => false, 'message' => 'Flight date and time must be in the future (Irish time).']);
    exit;
}
$serviceType   = (string)($data['service_type'] ?? 'Arrival');
$paidVia       = trim((string)($data['paid_via'] ?? 'stripe'));
$paymentMethod = ($paidVia === 'company') ? 'Bill to company' : 'stripe';

$allowedTerminals = [
    'Terminal 1 — Arrivals',
    'Terminal 2 — Arrivals',
    'Terminal 1 — Departures',
    'Terminal 2 — Departures',
    'Terminal not sure',
    'Platinum Arrivals',
    'Platinum Departures',
];
$terminalRaw = trim((string)($data['terminal'] ?? ''));
$terminal    = in_array($terminalRaw, $allowedTerminals, true) ? $terminalRaw : '';

$notesParts = [];
$notesParts[] = sprintf('[Meet & Greet · %s]', $serviceType);
if (!empty($data['airport_name']) || !empty($data['airport_code'])) {
    $notesParts[] = 'Airport: ' . trim(($data['airport_name'] ?? '') . ' (' . ($data['airport_code'] ?? '') . ')');
}
if ($terminal !== '')           $notesParts[] = 'Terminal: ' . $terminal;
if (!empty($data['airline']))   $notesParts[] = 'Airline: '  . $data['airline'];
if (!empty($data['flight_no'])) $notesParts[] = 'Flight: '   . $data['flight_no'];
$notesParts[] = sprintf('Pax: %d · Bags: %d',
    intval($data['passengers'] ?? 1),
    intval($data['luggage']    ?? 0)
);
if (!empty($data['placard'])) $notesParts[] = 'Welcome board: ' . $data['placard'];
if ($guestName !== '')        $notesParts[] = 'Guest: '   . $guestName . ($guestPhone !== '' ? " ($guestPhone)" : '');
if (!empty($data['notes']))   $notesParts[] = 'Note: '    . $data['notes'];
$mgNotes = implode(' · ', $notesParts);

$supabase = new SupabaseClient(true);

// ── Authoritative fare ──
// Recomputed from the live pricing_config table with the same math as
// pw_dispatcher (auth/fare_calculator.php) + 10% Meet & Greet premium + the
// revenue-model fee. The browser's figure is only checked against it. A
// mismatch is refused (not silently repriced) because Stripe bookings were
// paid for the amount the page showed.
$distanceKm  = floatval($data['distance']);
$durationMin = intval($data['eta'] ?? 0);
if ($distanceKm <= 0 && $durationMin <= 0) {
    echo json_encode(['success' => false, 'message' => 'Please pick an airport and an address so we can calculate the fare.']);
    exit;
}
$pricingMap = corporate_load_pricing_config_map($supabase);
if (empty($pricingMap)) {
    // pricing_config could not be read (network/Supabase hiccup). Don't
    // fall back to the hardcoded formula here: it would quote and book a
    // different price than the page showed.
    echo json_encode(['success' => false, 'message' => 'We could not confirm the fare right now. Please try again in a moment.']);
    exit;
}
$quote      = corporate_fare_quote($pricingMap, (string)$data['carType'], $distanceKm, $durationMin,
                                   corporate_billing_config($supabase, $user), true);
$clientFare = floatval($data['fare']);
if (corporate_fare_mismatch($clientFare, $quote['fare_eur'])) {
    $msg = sprintf('The fare for this trip is now €%.2f (you were shown €%.2f). Please review it and confirm again.',
        $quote['fare_eur'], $clientFare);
    if ($paidVia !== 'company') {
        $msg .= ' If you already paid via Stripe, please contact us about the difference.';
    }
    echo json_encode([
        'success' => false,
        'code'    => 'fare_changed',
        'message' => $msg,
        'fare'    => $quote['fare_eur'],
        'pricing' => (object) $pricingMap,
    ]);
    exit;
}

// ── Who is travelling ──
// The form's Passengers field is the total head-count. The employee (if any)
// is 1 passenger; everyone else is a guest.
$totalPax  = max(1, intval($data['passengers'] ?? 1));
$partyName = $isEmployee ? (string)($data['employee_name'] ?? '') : $guestName;
$party     = corporate_party($passengerType, $partyName, $guestName, $isEmployee ? $totalPax - 1 : $totalPax);
// Guest-only bookings have no passenger account → 'Powercabs Dispatch' (see
// corporate_ride_kind()); the M&G kind is kept in booking_label + meta.
$rideSource = $party['passenger_type'] === 'guest' ? CORPORATE_SOURCE_GUEST : CORPORATE_SOURCE_MEET_GREET;

// ── rides-table payload: canonical columns first ──
$insertPayload = [
    'pickup_addr'    => (string)$data['pickup'],
    'dest_addr'      => (string)$data['dropoff'],
    'payment_method' => $paymentMethod,
    'ride_type'      => (string)$data['carType'],
    'status'         => 'scheduled', // lowercase: matched exactly by dispatcher, driver app and edge functions
    'source'         => $rideSource,
    'cid'            => $cid,
    'fare_eur'       => $quote['fare_eur'],
    'distance_km'    => $distanceKm,
    'duration_min'   => $durationMin,
    // Legacy corporate pickup column (UTC instant), still read by
    // pw_dispatcher's M&G list and corporate assign page. scheduled_at
    // (optional block below) is the canonical pickup column.
    'enroute_at'     => $pickupTimeIso,
];
// Keep only business-identity compatibility fields, avoid duplicate ride metrics.
$effectiveEmpName = $isEmployee ? (string)($data['employee_name'] ?? '') : $guestName;
$effectiveEmpId   = $isEmployee ? (string)($data['employee_id']   ?? '') : '';

$corpUserId = $isEmployee && $effectiveEmpId !== ''
    ? corporate_resolve_employee_user_id($supabase, $cid, $effectiveEmpId)
    : null;

$optionalLegacy = [
    'company'        => $companyName,
    'employee'       => $effectiveEmpName,
    'employee_id'    => $effectiveEmpId,
    'guest_name'     => $guestName,
    'guest_phone'    => $guestPhone,
    'passenger_type' => $party['passenger_type'],
];
foreach ($optionalLegacy as $k => $v) {
    if ($v !== null && $v !== '') {
        $insertPayload[$k] = $v;
    }
}

$optional = [
    'label'            => 'corporate meet_and_greet',
    'booking_label'    => 'corporate meet_and_greet',
    'ride_label'       => 'corporate meet_and_greet',
    'notes'            => $mgNotes,
    'description'      => $mgNotes,
    'special_requests' => $mgNotes,
    'comments'         => $mgNotes,
    // Terminal / meeting point columns for Meet & Greet specifics.
    'terminal'         => $terminal,
    'meeting_point'    => $terminal,
    'terminal_name'    => $terminal,
    'pickup_lat'       => isset($data['pickup_lat'])  ? floatval($data['pickup_lat'])  : null,
    'pickup_lng'       => isset($data['pickup_lng'])  ? floatval($data['pickup_lng'])  : null,
    'dest_lat'         => isset($data['dropoff_lat']) ? floatval($data['dropoff_lat']) : null,
    'dest_lng'         => isset($data['dropoff_lng']) ? floatval($data['dropoff_lng']) : null,
    'user_id'          => $corpUserId,
    'scheduled_at'     => $pickupTimeIso,
    'is_scheduled'     => true,
    // Fare range / surge / discount badges the driver app reads (same keys pw_dispatcher writes).
    'meta'             => corporate_fare_meta($quote)
                          + corporate_ride_meta($party, CORPORATE_SOURCE_MEET_GREET, $cid, $companyName, $guestName, $guestPhone),
];
foreach ($optional as $k => $v) {
    if ($v !== null && $v !== '') {
        $insertPayload[$k] = $v;
    }
}

try {
    $inserted = false;
    $lastInsertError = null;

    $optionalKeys = array_merge(array_keys($optionalLegacy), array_keys($optional));
    $maxAttempts  = 12;
    while ($maxAttempts-- > 0) {
        try {
            $result = $supabase->insert('rides', $insertPayload);
            if (!is_array($result) || empty($result)) {
                throw new Exception('Insert returned no row.');
            }
            $first = is_array($result[0] ?? null) ? $result[0] : [];
            $newId = $first['id'] ?? ($first['ride_id'] ?? ($first['uuid'] ?? null));
            if ($newId === null || $newId === '') {
                $lookup = $supabase->select('rides', [
                    'cid' => $cid,
                    'source' => $rideSource,
                    'employee_id' => (string)$data['employee_id'],
                    'pickup_addr' => (string)$data['pickup'],
                    'dest_addr' => (string)$data['dropoff'],
                ], 'id', 'created_at.desc', 1);
                if (!empty($lookup) && is_array($lookup[0])) {
                    $newId = $lookup[0]['id'] ?? null;
                }
            }
            $inserted = true;
            break;
        } catch (Throwable $e) {
            $lastInsertError = $e;
            $msg = $e->getMessage();
            $col = null;
            if (preg_match("/Could not find the '([^']+)' column/", $msg, $m)) $col = $m[1];
            else if (preg_match("/column \"([^\"]+)\" of relation/i", $msg, $m)) $col = $m[1];
            else if (preg_match('/Key \(([a-zA-Z_]+)\)=/', $msg, $m)) $col = $m[1];

            if ($col !== null && array_key_exists($col, $insertPayload) && in_array($col, $optionalKeys, true)) {
                unset($insertPayload[$col]);
                continue;
            }
            throw $e;
        }
    }
    if (!$inserted) {
        if ($lastInsertError instanceof Throwable) throw $lastInsertError;
        throw new Exception('Could not save booking after retry attempts.');
    }

    echo json_encode([
        'success' => true,
        'message' => 'Your ride has been confirmed. Based on driver availability it will be assigned shortly.',
        'ride_id' => $newId ?? null,
    ]);
} catch (Throwable $e) {
    error_log('[save_meetgreet] ' . $e->getMessage()
        . ' | payload_keys=' . json_encode(array_keys($insertPayload ?? [])));
    echo json_encode([
        'success' => false,
        'message' => 'Could not save booking. ' . $e->getMessage(),
    ]);
}
