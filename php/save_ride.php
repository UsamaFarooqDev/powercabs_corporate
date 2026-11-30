<?php
session_start();
// Read-only use of the session: release its file lock now so this request
// does not serialise the page's other AJAX calls (and page loads) behind
// its Supabase round-trips. $_SESSION stays readable after this.
session_write_close();
require_once __DIR__ . '/../auth/supabase.php';
require_once __DIR__ . '/../auth/fare_calculator.php';

header('Content-Type: application/json');

/**
 * Turn Supabase/Postgres API errors into short, user-facing messages (no raw JSON).
 */
function mapSupabaseErrorToUserMessage(Throwable $e): string
{
    $msg = $e->getMessage();
    $payload = null;
    if (preg_match('/Supabase error \(\d+\):\s*(\{.*\})\s*$/s', $msg, $m)) {
        $payload = json_decode($m[1], true);
    }

    if (is_array($payload)) {
        $code = isset($payload['code']) ? (string) $payload['code'] : '';
        $detail = isset($payload['details']) ? (string) $payload['details'] : '';
        $pgMsg = isset($payload['message']) ? (string) $payload['message'] : '';

        if ($code === '23505') {
            if (stripos($detail, 'rides_pkey') !== false
                || stripos($pgMsg, 'rides_pkey') !== false
                || preg_match('/Key \(id\)=\(/', $detail)) {
                return 'Your ride could not be booked because of a booking ID conflict. Please try again once.';
            }
            return 'Your ride could not be booked because it conflicts with an existing record. Please adjust your details and try again.';
        }
        if ($code === '23503') {
            return 'Your ride could not be booked because a linked record is missing or invalid. Refresh the page and try again.';
        }
        if ($code === '23514') {
            return 'Your ride could not be booked because some values failed validation. Check pickup time and other fields, then try again.';
        }
        if ($code === 'PGRST204') {
            return 'Your ride could not be booked because the rides table schema is missing one or more required fields for corporate bookings.';
        }
    }

    if (stripos($msg, '"23505"') !== false || stripos($msg, 'duplicate key') !== false) {
        return 'Your ride could not be booked because of a duplicate or conflict in the database. Please try again. If it continues, contact support.';
    }

    return 'We could not save your ride right now. Please try again in a moment. If the problem continues, contact support.';
}

// Check if user is logged in
if (!isset($_SESSION['user'])) {
    echo json_encode(['success' => false, 'message' => 'User not logged in']);
    exit;
}

$user = $_SESSION['user'];
$companyname = $user['name'];
$cid = $user['cid'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);

    // Validate required fields
    $baseRequired = ['pickup', 'dropoff', 'carType', 'pickupTime', 'paymentSource', 'distance', 'eta', 'fare'];
    foreach ($baseRequired as $field) {
        if (!array_key_exists($field, $data) || $data[$field] === '' || $data[$field] === null) {
            echo json_encode(['success' => false, 'message' => "Missing or empty field: $field"]);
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

    $employee_id    = $isEmployee ? $data['employee_id']   : '';
    $employee       = $isEmployee ? $data['employee_name'] : $guestName;

    // Who is travelling: 1 passenger (employee) and/or N guests.
    $party = corporate_party($passengerType, (string)$employee, $guestName, intval($data['guest_count'] ?? 1));
    // Guest-only rides have no passenger account (user_id null), so they are
    // written as 'Powercabs Dispatch' rides — the shape the driver app and the
    // Dispatcher already handle for no-account passengers. corporate_ride_kind()
    // still recognises them as ours through cid + booking_label/meta.
    $rideSource = $party['passenger_type'] === 'guest' ? CORPORATE_SOURCE_GUEST : CORPORATE_SOURCE_RIDE;
    $pickup         = $data['pickup'];
    $destination    = $data['dropoff'];
    $carType        = $data['carType'];
    $pickupTime     = $data['pickupTime'];
    $paymentSource  = $data['paymentSource'];
    $clientFare     = floatval($data['fare']); // what the page displayed — checked, never stored
    $eta            = floatval($data['eta']);
    $distance       = floatval($data['distance']);

    if ($distance <= 0 && $eta <= 0) {
        echo json_encode(['success' => false, 'message' => 'Please choose a pickup and drop-off so we can calculate the fare.']);
        exit;
    }

    // Book Now and Schedule for Later are separate flows. Statuses are written in
    // the platform's lowercase vocabulary so the other apps pick the ride up:
    //  - 'searching': pw_dispatcher's Unassigned tab, the driver app's trip list
    //    and the send-ride-notification broadcast all match exactly 'searching'.
    //  - 'scheduled': pw_dispatcher's Pre-orders tab, the driver app's scheduled
    //    rides screen and notify-scheduled-reminders match exactly 'scheduled'.
    // Corporate pages display them as "Searching" / "Scheduled".
    $statusRaw = strtolower(trim((string)($data['status'] ?? 'searching')));
    $isScheduled = $statusRaw === 'scheduled';
    $status = $isScheduled ? 'scheduled' : 'searching';

    if ($isScheduled) {
        // Schedule: the customer's picked Europe/Dublin time, converted to UTC.
        // Never fall back to "now" — a bad value is an error, not an instant ride.
        $pickupTimeIso = corporate_pickup_time_to_utc((string)$pickupTime);
        if ($pickupTimeIso === null) {
            echo json_encode(['success' => false, 'message' => 'Please pick a valid pickup date and time.']);
            exit;
        }
        if (strtotime($pickupTimeIso) <= time()) {
            echo json_encode(['success' => false, 'message' => 'Scheduled pickup time must be in the future (Irish time).']);
            exit;
        }
    } else {
        // Book Now: dispatch immediately. The pickup instant is the server's
        // clock, not the browser's — a browser outside Ireland (or with a wrong
        // clock) must not move an immediate ride into the future or past.
        $pickupTimeIso = corporate_now_utc_iso();
    }
    $pickupTimeLocalLabel = (new DateTimeImmutable($pickupTimeIso))
        ->setTimezone(corporate_business_tz())->format('D d M Y, H:i') . ' (Irish time)';

    try {
    $supabase = new SupabaseClient(true);

    // Authoritative fare: recomputed from the live pricing_config table with
    // the same math as pw_dispatcher (auth/fare_calculator.php). The browser
    // estimate is only checked against it, never written.
    $pricingMap = corporate_load_pricing_config_map($supabase);
    if (empty($pricingMap)) {
        // pricing_config could not be read (network/Supabase hiccup). Don't
        // fall back to the hardcoded formula here: it would quote and book a
        // different price than the page showed.
        echo json_encode(['success' => false, 'message' => 'We could not confirm the fare right now. Please try again in a moment.']);
        exit;
    }
    $billing    = corporate_billing_config($supabase, $user);
    $quote      = corporate_fare_quote($pricingMap, (string)$carType, $distance, $eta, $billing);
    $fare       = $quote['fare_eur'];
    if (corporate_fare_mismatch($clientFare, $fare)) {
        echo json_encode([
            'success' => false,
            'code'    => 'fare_changed',
            'message' => sprintf('The fare for this trip is now €%.2f (you were shown €%.2f). Please review it and book again.', $fare, $clientFare),
            'fare'    => $fare,
            'pricing' => (object) $pricingMap,
        ]);
        exit;
    }

    if (strtolower((string)$paymentSource) === 'corporate_credit') {
        $credit = compute_credit_balance($supabase, $user, $billing);
        if (empty($credit['is_revenue']) || $credit['balance'] <= 0 || $fare > $credit['balance']) {
            echo json_encode([
                'success' => false,
                'message' => sprintf('Insufficient credits. You have €%.2f but this ride costs €%.2f.', (float)($credit['balance'] ?? 0), $fare),
            ]);
            exit;
        }
    }

    $corpUserId = $isEmployee && $employee_id !== ''
        ? corporate_resolve_employee_user_id($supabase, $cid, $employee_id)
        : null;

    $insertPayload = [
        // Canonical rides columns (required for the merged model).
        'pickup_addr' => $pickup,
        'dest_addr' => $destination,
        'payment_method' => strtolower((string)$paymentSource),
        'ride_type' => $carType,
        'status' => $status,
        'source' => $rideSource,
        'cid' => $cid,
        'fare_eur' => $fare,
        'distance_km' => $distance,
        'duration_min' => $eta,
        // Legacy corporate pickup column (UTC instant). Kept because
        // pw_dispatcher's corporate assign page and M&G list still read it;
        // scheduled_at below is the canonical pickup column for Scheduled rides.
        'enroute_at' => $pickupTimeIso
    ];
    // Keep only business-identity compatibility fields, avoid duplicate ride metrics.
    $optional = [
        'company'        => $companyname,
        'employee'       => $employee,
        'employee_id'    => $employee_id,
        'guest_name'     => $guestName,
        'guest_phone'    => $guestPhone,
        'passenger_type' => $party['passenger_type'],
        // Corporate kind marker — what keeps a 'Powercabs Dispatch' guest ride ours.
        'booking_label'  => CORPORATE_SOURCE_RIDE,
        'label'          => CORPORATE_SOURCE_RIDE,
        'ride_label'     => CORPORATE_SOURCE_RIDE,
        'pickup_lat'     => isset($data['pickup_lat']) && $data['pickup_lat'] !== '' ? floatval($data['pickup_lat']) : null,
        'pickup_lng'     => isset($data['pickup_lng']) && $data['pickup_lng'] !== '' ? floatval($data['pickup_lng']) : null,
        'dest_lat'       => isset($data['dest_lat'])   && $data['dest_lat']   !== '' ? floatval($data['dest_lat'])   : null,
        'dest_lng'       => isset($data['dest_lng'])   && $data['dest_lng']   !== '' ? floatval($data['dest_lng'])   : null,
        'user_id'        => $corpUserId,
        'scheduled_at'   => $isScheduled ? $pickupTimeIso : null,
        'is_scheduled'   => $isScheduled ? true : null,
        // Fare range / surge / discount badges the driver app reads (same keys pw_dispatcher writes).
        'meta'           => corporate_fare_meta($quote) + corporate_ride_meta($party, CORPORATE_SOURCE_RIDE, $cid, (string)$companyname, $guestName, $guestPhone),
    ];
    foreach ($optional as $k => $v) {
        if ($v !== null && $v !== '') $insertPayload[$k] = $v;
    }

    // Unknown optional columns are dropped and retried.
    $optionalKeys = array_keys($optional);
    $maxAttempts = 12;
    while ($maxAttempts-- > 0) {
        try {
            $supabase->insert('rides', $insertPayload);
            break;
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $col = null;
            if (preg_match("/Could not find the '([^']+)' column/", $msg, $m)) $col = $m[1];
            else if (preg_match('/column "([^"]+)" of relation/i', $msg, $m)) $col = $m[1];
            else if (preg_match('/Key \(([a-zA-Z_]+)\)=/', $msg, $m)) $col = $m[1];

            if ($col !== null && array_key_exists($col, $insertPayload) && in_array($col, $optionalKeys, true)) {
                unset($insertPayload[$col]);
                continue;
            }
            throw $e;
        }
    }
    // Compose WhatsApp message for Dispatcher
    $passengerLine = $isEmployee ? "$employee (ID: $employee_id)" : "$employee (Guest)";
    if ($isEmployee && $isGuest && $guestName !== '') {
        $passengerLine .= " + Guest: $guestName";
    }
    $passengerLine .= " — {$party['party_label']}";
    $message = "New Ride Request\n\n"
        . "Company: $companyname\n"
        . "Passenger: $passengerLine\n"
        . "Pickup: $pickup\n"
        . "Drop-off: $destination\n"
        . "Pickup Time: " . ($isScheduled ? $pickupTimeLocalLabel : "ASAP — $pickupTimeLocalLabel") . "\n"
        . "Car Type: $carType\n"
        . "Payment Source: $paymentSource\n"
        . "Estimated Fare: $fare €\n"
        . "Distance: $distance km\n"
        . "ETA: $eta minutes\n\n"
        . "Please arrange vehicle dispatch promptly.";

    // Telesign credentials
    $customer_id = '45A2501D-9CFF-49AE-AA4E-FB8368B30873';
    $api_key = '3Hm4qrSCPzLeX+32dM4fPQIrrGy2mWremcNzQi6K5wBbGoSGvqFqlHn6XlRgx8fp+BUPgY1xrA9ACI//qEPNhA==';

    // Dispatcher WhatsApp number (E.164 format without '+')
    $dispatcher_phone = '353899654467'; // Replace with actual dispatcher number

    // Encode credentials
    $encoded_auth = base64_encode("$customer_id:$api_key");

    // Prepare POST payload
    $post_data = [
        'phone_number' => $dispatcher_phone,
        'message' => $message,
        'message_type' => 'ARN' // Application to Person Notification
    ];

    // Initialize cURL
    $ch = curl_init();

    curl_setopt($ch, CURLOPT_URL, "https://rest-api.telesign.com/v1/messaging");
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Basic $encoded_auth",
        "Content-Type: application/x-www-form-urlencoded"
    ]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post_data));

    // Execute cURL
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (curl_errno($ch)) {
        // cURL error — silently ignore
    }


    echo json_encode(['success' => true, 'message' => 'Ride booked successfully. Dispatcher notified via WhatsApp.']);
    } catch (Throwable $e) {
      error_log('[save_ride] ' . $e->getMessage()
        . ' | payload_keys=' . json_encode(array_keys($insertPayload ?? [])));
      echo json_encode([
        'success' => false,
        'message' => mapSupabaseErrorToUserMessage($e),
      ]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
}
?>
