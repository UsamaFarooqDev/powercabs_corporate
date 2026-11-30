<?php
require_once __DIR__ . '/config.php';

class SupabaseClient {
    private string $baseUrl;
    private string $apiKey;

    public function __construct(bool $serviceRole = true) {
        $this->baseUrl = SUPABASE_URL;
        $this->apiKey = $serviceRole ? SUPABASE_SERVICE_ROLE_KEY : SUPABASE_ANON_KEY;
    }

    /**
     * @param string $prefer Single Prefer: value (no "Prefer:" prefix), e.g. return=representation or return=minimal
     */
    private function request(string $method, string $path, array $query = [], $body = null, string $prefer = 'return=representation', array $extraHeaders = []): array {
        $url = rtrim($this->baseUrl, '/') . $path;
        if (!empty($query)) {
            $url .= '?' . http_build_query($query);
        }

        $headers = array_merge([
            'apikey: ' . $this->apiKey,
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
            'Prefer: ' . $prefer,
        ], $extraHeaders);

        // One cURL handle per PHP request, reset between calls. curl_reset()
        // clears the options but keeps the handle's connection cache, so every
        // Supabase call after the first reuses the open TLS connection instead
        // of paying a fresh TCP + TLS handshake — a page makes 4–8 calls, and
        // the handshake was most of each call's time.
        static $shared = null;
        if ($shared === null) {
            $shared = curl_init();
        } else {
            curl_reset($shared);
        }
        $ch = $shared;
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_TCP_KEEPALIVE, 1);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        // Fail fast: don't let a single hung request eat PHP's 30 s budget.
        // CONNECTTIMEOUT covers DNS + TCP/TLS handshake; TIMEOUT covers the
        // whole exchange. Keep both well under PHP max_execution_time.
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 12);
        // IPv4 only — some Windows hosts hang when IPv6 routes silently drop.
        if (defined('CURL_IPRESOLVE_V4')) {
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        }
        // Encourage connection re-use & avoid Expect: 100-continue stalls.
        curl_setopt($ch, CURLOPT_FORBID_REUSE, false);
        $headers[] = 'Expect:';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        $errno    = curl_errno($ch);
        // The shared handle stays open for the next call; PHP frees it at
        // the end of the request.

        if ($response === false || $err) {
            // Surface the cURL error number so callers can distinguish a
            // timeout (CURLE_OPERATION_TIMEDOUT = 28) from other failures.
            throw new Exception('Supabase request failed [' . $errno . ']: ' . $err);
        }

        $decoded = json_decode($response, true);
        if ($httpCode < 200 || $httpCode >= 300) {
            $message = is_array($decoded) ? json_encode($decoded) : $response;
            throw new Exception('Supabase error (' . $httpCode . '): ' . $message);
        }

        return is_array($decoded) ? $decoded : [];
    }

    public function select(string $table, array $filters = [], string $select = '*', ?string $order = null, ?int $limit = null): array {
        $query = ['select' => $select];
        foreach ($filters as $column => $value) {
            $query[$column] = 'eq.' . $value;
        }
        if ($order !== null) {
            $query['order'] = $order;
        }
        if ($limit !== null) {
            $query['limit'] = $limit;
        }
        return $this->request('GET', '/rest/v1/' . $table, $query);
    }

    public function insert(string $table, array $data): array {
        return $this->request('POST', '/rest/v1/' . $table, [], $data);
    }

    public function update(string $table, array $filters, array $data): array {
        $query = [];
        foreach ($filters as $column => $value) {
            $query[$column] = 'eq.' . $value;
        }
        return $this->request('PATCH', '/rest/v1/' . $table, $query, $data);
    }

    public function delete(string $table, array $filters): array {
        $query = [];
        foreach ($filters as $column => $value) {
            $query[$column] = 'eq.' . $value;
        }
        return $this->request('DELETE', '/rest/v1/' . $table, $query, null, 'return=minimal');
    }

    /**
     * SELECT with raw PostgREST operator filters, e.g. ['created_at' => 'gte.2026-08-01T00:00:00Z']
     */
    public function selectWithOperators(string $table, array $operatorFilters, string $select = '*', ?string $order = null, ?int $limit = null): array {
        $query = ['select' => $select];
        foreach ($operatorFilters as $column => $value) {
            $query[$column] = $value; // value already includes the operator, e.g. 'eq.abc' or 'gte.2026-01-01'
        }
        if ($order !== null) $query['order'] = $order;
        if ($limit !== null) $query['limit'] = $limit;
        return $this->request('GET', '/rest/v1/' . $table, $query);
    }

    /**
     * DELETE with PostgREST operator filters, e.g. ['expiry' => 'lt.2026-01-01T00:00:00Z']
     */
    public function deleteWithOperators($table, array $operatorFilters) {
        $query = [];
        foreach ($operatorFilters as $column => $condition) {
            $query[$column] = $condition;
        }
        return $this->request('DELETE', '/rest/v1/' . $table, $query, null, 'return=minimal');
    }
}


function corporate_resolve_employee_user_id(SupabaseClient $supabase, string $cid, string $corpId): ?string {
    $corpId = trim($corpId);
    if ($corpId === '') return null;

    try {
        $rows = $supabase->select('corporate_employees', ['corp_id' => $corpId, 'cid' => $cid], 'id', null, 1);
        $uid = $rows[0]['id'] ?? null;
        return ($uid !== null && corporate_is_uuid((string)$uid)) ? (string)$uid : null;
    } catch (Throwable $e) {
        error_log('[corporate_resolve_employee_user_id] ' . $e->getMessage());
        return null;
    }
}

/*
 * ── Which rides belong to the corporate portal ──
 *
 * Employee and Employee + Guest bookings keep source 'corporate' /
 * 'corporate meet_and_greet'. Guest-only bookings have no passenger account
 * (user_id is null), so they are written with source 'Powercabs Dispatch' —
 * the same shape as pw_dispatcher's "new passenger" orders, which the driver
 * app and the Dispatcher already handle. They stay ours through `cid` plus
 * the corporate kind in booking_label/label/ride_label and meta.corporate_kind.
 *
 * Every corporate read of `rides` must classify rows with corporate_ride_kind()
 * — never compare `source` directly — or guest rides disappear from the UI,
 * invoices and credits.
 */
const CORPORATE_SOURCE_RIDE        = 'corporate';
const CORPORATE_SOURCE_MEET_GREET  = 'corporate meet_and_greet';
const CORPORATE_SOURCE_GUEST       = 'Powercabs Dispatch';

/**
 * 'corporate' | 'corporate meet_and_greet' for a corporate booking, null for
 * anything else (driver/passenger-app/dispatcher rides that share the table).
 */
function corporate_ride_kind(array $row): ?string {
    $source = strtolower(trim((string)($row['source'] ?? '')));
    if ($source === CORPORATE_SOURCE_RIDE || $source === CORPORATE_SOURCE_MEET_GREET) return $source;
    if ($source !== strtolower(CORPORATE_SOURCE_GUEST)) return null;

    // A Dispatcher "Powercabs Dispatch" order has no cid and no corporate label.
    if (trim((string)($row['cid'] ?? '')) === '') return null;
    $meta = $row['meta'] ?? null;
    if (is_string($meta)) $meta = json_decode($meta, true);
    $labels = [
        $row['booking_label'] ?? null, $row['label'] ?? null, $row['ride_label'] ?? null,
        is_array($meta) ? ($meta['corporate_kind'] ?? null) : null,
    ];
    foreach ($labels as $l) {
        $l = strtolower(trim((string)$l));
        if ($l === CORPORATE_SOURCE_MEET_GREET) return CORPORATE_SOURCE_MEET_GREET;
    }
    foreach ($labels as $l) {
        if (strtolower(trim((string)$l)) === CORPORATE_SOURCE_RIDE) return CORPORATE_SOURCE_RIDE;
    }
    return null;
}

function corporate_is_meet_greet_ride(array $row): bool {
    return corporate_ride_kind($row) === CORPORATE_SOURCE_MEET_GREET;
}

/**
 * Who is travelling, for rides.meta (driver app / Dispatcher) and the
 * dispatcher WhatsApp text. Employee counts as 1 passenger; guests are
 * counted separately so the driver sees e.g. "1 passenger + 2 guests".
 *
 * @return array{passenger_type:string, employee_count:int, guest_count:int,
 *               seats:int, party_label:string, lead_name:string}
 */
function corporate_party(string $passengerType, string $employeeName, string $guestName, int $guestCount): array {
    $hasEmployee = in_array($passengerType, ['employee', 'both'], true);
    $hasGuest    = in_array($passengerType, ['guest', 'both'], true);
    $employees   = $hasEmployee ? 1 : 0;
    $guests      = $hasGuest ? max(1, min(7, $guestCount)) : 0;

    $parts = [];
    if ($employees) $parts[] = '1 passenger';
    if ($guests)    $parts[] = $guests . ' guest' . ($guests === 1 ? '' : 's');

    return [
        'passenger_type' => $hasEmployee && $hasGuest ? 'both' : ($hasGuest ? 'guest' : 'employee'),
        'employee_count' => $employees,
        'guest_count'    => $guests,
        'seats'          => max(1, $employees + $guests),
        'party_label'    => implode(' + ', $parts),
        'lead_name'      => $hasEmployee ? trim($employeeName) : trim($guestName),
    ];
}

/**
 * rides.meta block written by save_ride.php / save_meetgreet.php.
 * customer_name / customer_phone / seats are the keys pw_dispatcher's own
 * "Powercabs Dispatch" orders use (Dispatcher get_rides.php falls back to
 * meta.customer_name); the rest describe the corporate party for the driver
 * app ("1 passenger + 2 guests"). The rides table has no guest_name /
 * guest_phone / passenger_type columns, so meta is where they survive.
 */
function corporate_ride_meta(array $party, string $kind, string $cid, string $company, string $guestName, string $guestPhone): array {
    $meta = [
        'corporate_kind' => $kind,
        'cid'            => $cid,
        'company'        => $company,
        'seats'          => $party['seats'],
        'customer_name'  => $party['lead_name'],
        'passenger_type' => $party['passenger_type'],
        'employee_count' => $party['employee_count'],
        'guest_count'    => $party['guest_count'],
        'party_label'    => $party['party_label'],
    ];
    if ($party['guest_count'] > 0) {
        if ($guestName !== '')  $meta['guest_name']  = $guestName;
        if ($guestPhone !== '') $meta['guest_phone'] = $guestPhone;
        // Guest-only: the guest is the person the driver calls.
        if ($party['employee_count'] === 0 && $guestPhone !== '') $meta['customer_phone'] = $guestPhone;
    }
    return $meta;
}

/**
 * Columns the ride tables (dashboard, history, snapshot) actually render.
 * Never select `*` on rides for a list: the shared table carries large
 * jsonb/text columns (route_track, checkpoints, stripe_meta, …) that the
 * driver app fills with GPS traces, and pulling them for every row was the
 * main cost of the dashboard/history loads and the 60 s snapshot poll.
 * All of these columns exist today; if one is ever dropped the read fails
 * and the page degrades to empty, like every other read path here.
 */
const CORPORATE_RIDE_LIST_COLUMNS =
    'id,status,source,cid,booking_label,meta,employee,pickup_addr,dest_addr,'
  . 'scheduled_at,enroute_at,created_at,vehicle_number,fare_eur,driver_id,checkpoints';

/*
 * ── Ride timeline (rides.checkpoints) ──
 *
 * The driver app records each milestone in rides.checkpoints as
 * {accepted|arrived|started|completed|cancelled: {at, lat, lng}}, with `at` a
 * true UTC instant ("…Z"). These are the ONLY trustworthy milestone times:
 * the driver app writes rides.enroute_at / completed_at from the phone's
 * local clock without a zone, so they are off by the phone's UTC offset
 * (seen +5 h on test devices). Never build the timeline from those columns.
 *
 * Driver-app flow: assigned (accepted) → arrived (at pickup) → enroute
 * (passenger on board — checkpoint `started`) → completed.
 */
const CORPORATE_TIMELINE_STAGES = [
    'accepted'  => 'Driver assigned',
    'arrived'   => 'Driver arrived',
    'started'   => 'Ride started · en route',
    'completed' => 'Ride completed',
    'cancelled' => 'Ride cancelled',
];
/** Display status → the checkpoint that status implies has happened. */
const CORPORATE_STATUS_STAGE = [
    'Assigned' => 'accepted', 'Arrived' => 'arrived', 'En Route' => 'started',
    'In Progress' => 'started', 'Completed' => 'completed', 'Cancelled' => 'cancelled',
];

/**
 * Ordered milestones for one ride: [{key, label, at}] where `at` is an
 * Irish wall-clock "Y-m-d\TH:i:s" (or '' when the status shows the stage
 * happened but the app didn't record a time — older driver-app builds).
 */
function corporate_ride_timeline(array $row, string $displayStatus): array {
    $cps = $row['checkpoints'] ?? null;
    if (is_string($cps)) $cps = json_decode($cps, true);
    if (!is_array($cps)) $cps = [];

    $items = [];
    foreach (CORPORATE_TIMELINE_STAGES as $key => $label) {
        $at = is_array($cps[$key] ?? null) ? (string)($cps[$key]['at'] ?? '') : '';
        if ($at === '' || strtotime($at) === false) continue;
        $items[] = ['key' => $key, 'label' => $label, 'at' => corporate_utc_to_business_local($at), 'ts' => strtotime($at)];
    }
    // Status says a stage happened that has no checkpoint: show it, untimed.
    $implied = CORPORATE_STATUS_STAGE[$displayStatus] ?? null;
    if ($implied !== null && !in_array($implied, array_column($items, 'key'), true)) {
        $items[] = ['key' => $implied, 'label' => CORPORATE_TIMELINE_STAGES[$implied], 'at' => '', 'ts' => PHP_INT_MAX];
    }
    // In the order they actually happened.
    usort($items, fn($a, $b) => $a['ts'] <=> $b['ts']);
    return array_map(fn($i) => ['key' => $i['key'], 'label' => $i['label'], 'at' => $i['at']], $items);
}

/**
 * "Ride details" button for the server-rendered first paint. Must match
 * window.pcRideDetailsButtonHtml() in modules/ride-details-modal.php, which
 * renders it for live updates; the modal shows the ride's timeline.
 */
function corporate_ride_details_button_html(array $ride): string {
    $live = in_array($ride['status'] ?? '', ['Assigned', 'Arrived', 'En Route', 'In Progress'], true)
        ? '<span class="rd-dot" title="Ride in progress"></span>' : '';
    return '<button type="button" class="btn-ride-details" data-ride-id="' . htmlspecialchars((string)($ride['id'] ?? ''), ENT_QUOTES) . '" title="View ride timeline">'
         . '<i class="bi bi-clock-history"></i> Ride details ' . $live . '</button>';
}

/** Adds driver_name to each ride that has a driver (one batched lookup). */
function corporate_attach_driver_names(SupabaseClient $supabase, array $rides): array {
    $ids = array_values(array_unique(array_filter(array_map(
        fn($r) => corporate_is_uuid((string)($r['driver_id'] ?? '')) ? (string)$r['driver_id'] : null, $rides))));
    $names = [];
    if (!empty($ids)) {
        try {
            $rows = $supabase->selectWithOperators('drivers', ['id' => 'in.(' . implode(',', $ids) . ')'], 'id,full_name');
            foreach ($rows as $d) $names[(string)$d['id']] = trim((string)($d['full_name'] ?? ''));
        } catch (Throwable $e) {
            error_log('[corporate_attach_driver_names] ' . $e->getMessage());
        }
    }
    foreach ($rides as &$r) {
        $r['driver_name'] = $names[(string)($r['driver_id'] ?? '')] ?? '';
    }
    unset($r);
    return $rides;
}

/** One rides row → the shape home.php / rideHistory.php / rides_snapshot.php render. */
function corporate_normalize_ride(array $row): array {
    $statusKey = strtolower(trim((string)($row['status'] ?? '')));
    // Driver app / dispatcher write lowercase statuses ('canceled', 'enroute', ...).
    $statusMap = ['' => 'Pending', 'canceled' => 'Cancelled', 'cancelled' => 'Cancelled', 'enroute' => 'En Route', 'en_route' => 'En Route'];
    $status = $statusMap[$statusKey] ?? ucwords(str_replace('_', ' ', $statusKey));
    $meta = $row['meta'] ?? null;
    if (is_string($meta)) $meta = json_decode($meta, true);
    return [
        'id'             => (string)($row['id'] ?? ''),
        'employee'       => $row['employee'] ?? '',
        'party'          => is_array($meta) ? (string)($meta['party_label'] ?? '') : '',
        'pickup'         => $row['pickup_addr'] ?? '',
        'destination'    => $row['dest_addr'] ?? '',
        // Europe/Dublin wall clock, no offset (scheduled_at → enroute_at → created_at).
        'pickupTime'     => corporate_ride_pickup_local($row),
        'vehicle_number' => $row['vehicle_number'] ?? 'N/A',
        'fare'           => $row['fare_eur'] ?? 0,
        'status'         => $status,
        'category'       => corporate_is_meet_greet_ride($row) ? 'Meet & Greet' : 'Corporate',
        'driver_id'      => (string)($row['driver_id'] ?? ''),
        'timeline'       => corporate_ride_timeline($row, $status),
    ];
}

/**
 * This company's corporate rides, newest first, normalised for display.
 * Over-fetches a little because non-corporate rows sharing the cid are
 * filtered out in PHP.
 */
function corporate_fetch_rides(SupabaseClient $supabase, string $cid, ?int $limit = null): array {
    $rows = $supabase->select('rides', ['cid' => $cid], CORPORATE_RIDE_LIST_COLUMNS, 'created_at.desc', $limit);
    $rows = array_values(array_filter($rows, fn($r) => corporate_ride_kind($r) !== null));
    return array_map('corporate_normalize_ride', $rows);
}

/** True if $v looks like a well-formed uuid (any RFC 4122 variant/version). */
function corporate_is_uuid(string $v): bool {
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim($v)) === 1;
}

/*
 * ── Pickup-time contract (shared with pw_dispatcher, pw_app, pw_app_driver) ──
 *
 * rides.scheduled_at / rides.enroute_at are `timestamptz` and hold TRUE UTC
 * instants — the same convention the passenger app (toUtc()), the driver app
 * edge functions and pw_dispatcher/api/create_order.php use. The business runs
 * in Ireland, so a pickup time typed into a corporate form ("2026-11-30T10:30")
 * is a Europe/Dublin wall-clock time and is converted to UTC here, DST-aware.
 *
 * For display, corporate pages convert the instant back to Europe/Dublin and
 * hand the UI a naive "Y-m-d\TH:i:s" string (see corporate_utc_to_business_local),
 * which the existing formatters print digit-for-digit.
 */
const CORPORATE_BUSINESS_TZ = 'Europe/Dublin';

function corporate_business_tz(): DateTimeZone {
    return new DateTimeZone(CORPORATE_BUSINESS_TZ);
}

/** Current instant as an ISO-8601 UTC string, e.g. 2026-11-26T14:05:09+00:00. */
function corporate_now_utc_iso(): string {
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:sP');
}

/**
 * Parses a customer-picked pickup time into a UTC instant.
 *
 * Accepts a datetime-local value ("YYYY-MM-DDTHH:mm" or with ":ss"), which is
 * interpreted as Europe/Dublin wall-clock time. A value that already carries an
 * explicit offset or "Z" is honoured as-is. Returns null for anything else —
 * never silently substitutes "now".
 *
 * DST: a non-existent spring-forward time (e.g. 01:30 on the last Sunday of
 * March) rolls forward by an hour (01:30 → 02:30 IST); an ambiguous autumn
 * time (01:00–01:59 on the last Sunday of October) resolves to the second,
 * GMT occurrence — PHP's behaviour, pinned by tests/ride-scheduling.
 */
function corporate_parse_pickup_instant(string $raw): ?DateTimeImmutable {
    $raw = trim($raw);
    if ($raw === '') return null;

    $re = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/';
    if (!preg_match($re, $raw, $m)) return null;
    [$y, $mo, $d, $h, $mi] = [(int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4], (int)$m[5]];
    $s = isset($m[6]) && $m[6] !== '' ? (int)$m[6] : 0;
    if (!checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 59) return null;

    $offset = $m[7] ?? '';
    $tz = $offset === '' ? corporate_business_tz() : new DateTimeZone($offset === 'Z' ? 'UTC' : $offset);
    try {
        $dt = new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s), $tz);
    } catch (Throwable $e) {
        return null;
    }
    return $dt->setTimezone(new DateTimeZone('UTC'));
}

/**
 * Customer-picked pickup time → ISO-8601 UTC string for rides.scheduled_at /
 * rides.enroute_at, or null when $raw is empty/unparseable.
 */
function corporate_pickup_time_to_utc(string $raw): ?string {
    $dt = corporate_parse_pickup_instant($raw);
    return $dt ? $dt->format('Y-m-d\TH:i:sP') : null;
}

/**
 * A stored timestamptz (as PostgREST returns it, e.g. "2026-11-30T10:30:00+00:00")
 * → Europe/Dublin wall-clock "Y-m-d\TH:i:s" with no offset, for display.
 * Returns the input unchanged if it can't be parsed.
 */
function corporate_utc_to_business_local(?string $ts): string {
    $ts = trim((string)$ts);
    if ($ts === '') return '';
    try {
        // An explicit offset in $ts wins; a value with none is a UTC instant
        // (the Postgres/PostgREST session timezone is UTC).
        $dt = new DateTimeImmutable($ts, new DateTimeZone('UTC'));
        return $dt->setTimezone(corporate_business_tz())->format('Y-m-d\TH:i:s');
    } catch (Throwable $e) {
        return $ts;
    }
}

/**
 * The pickup instant of a rides row, as stored (UTC).
 *
 * scheduled_at first: it is the dedicated pickup column and nothing in the
 * platform overwrites it with an unrelated time. enroute_at is the legacy
 * corporate pickup column — still written for compatibility, but the driver
 * app overwrites it when the driver sets off and the dispatcher's corporate
 * assign page rewrites it — so it is only a fallback (e.g. after the driver
 * edge function releases a missed pre-order and nulls scheduled_at).
 */
function corporate_ride_pickup_instant(array $row): string {
    foreach (['scheduled_at', 'enroute_at', 'created_at'] as $col) {
        $v = trim((string)($row[$col] ?? ''));
        if ($v !== '') return $v;
    }
    return '';
}

/** Pickup time of a rides row, as Europe/Dublin wall-clock "Y-m-d\TH:i:s" for display. */
function corporate_ride_pickup_local(array $row): string {
    return corporate_utc_to_business_local(corporate_ride_pickup_instant($row));
}

function corporateRequireLogin() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (empty($_SESSION['user']) || empty($_SESSION['user']['cid'])) {
        header('Location: login.php');
        exit;
    }
    return $_SESSION['user'];
}

/**
 * Filter candidates for corporate row (id, email, then cid column name variants).
 *
 * @return array<int, array<string, mixed>>
 */
function corporate_row_filters_try(array $user): array {
    $filters = [];
    $uid = $user['id'] ?? null;
    if ($uid !== null && $uid !== '') {
        $filters[] = ['id' => $uid];
    }
    $email = trim((string)($user['email'] ?? ''));
    if ($email !== '') {
        $filters[] = ['email' => $email];
    }
    $cid = trim((string)($user['cid'] ?? ''));
    if ($cid !== '') {
        $filters[] = ['cid' => $cid];
        $filters[] = ['CID' => $cid];
        $filters[] = ['company_id' => $cid];
    }
    return $filters;
}

/**
 * Billing setup for the logged-in company. Accounts on the `revenue` billing
 * model pay a flat per-ride fee on top of the metered fare; `regular` accounts
 * pay the metered fare only.
 *
 * Falls back to the regular model whenever the row, the column, or Supabase
 * itself is unavailable — a booking page must never break over billing setup.
 *
 * @return array{billing_model:string, revenue_fixed_fee:float}
 */
function corporate_billing_config(SupabaseClient $supabase, array $user): array {
    $config = ['billing_model' => 'regular', 'revenue_fixed_fee' => 0.0, 'revenue_tiers' => []];

    foreach (corporate_row_filters_try($user) as $filter) {
        try {
            $rows = $supabase->select('corporate', $filter, '*', null, 1);
        } catch (Throwable $e) {
            continue;
        }
        if (empty($rows) || !is_array($rows[0])) continue;

        $model = strtolower(trim((string)($rows[0]['billing_model'] ?? '')));
        $config['billing_model'] = $model !== '' ? $model : 'regular';
        if ($config['billing_model'] === 'revenue') {
            $fee = round(floatval($rows[0]['revenue_fixed_fee'] ?? 0), 2);
            $config['revenue_fixed_fee'] = $fee > 0 ? $fee : 0.0;
            $raw = $rows[0]['revenue_tiers'] ?? null;
            $config['revenue_tiers'] = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        }
        break;
    }

    return $config;
}

/**
 * Compute the corporate credit balance for the current month.
 *
 * Credits are earned via ride-count tiers (loyalty programme) and reset at the
 * start of every calendar month. When a corporate employee books a ride with
 * payment_method = 'corporate_credit', that ride's fare is deducted from the
 * month's earned balance.
 *
 * @return array{is_revenue:bool, balance:float, credits_earned:float, credits_used:float, month_label:string, reset_date:string}
 */
function compute_credit_balance(SupabaseClient $supabase, array $user, array $billing): array {
    $empty = ['is_revenue' => false, 'balance' => 0.0, 'credits_earned' => 0.0, 'credits_used' => 0.0, 'month_label' => '', 'reset_date' => ''];

    if (($billing['billing_model'] ?? 'regular') !== 'revenue') return $empty;

    $tiers = $billing['revenue_tiers'] ?? [];
    $cid   = trim((string)($user['cid'] ?? ''));
    if ($cid === '') return $empty;

    $tz    = new DateTimeZone('Europe/Dublin');
    $now   = new DateTime('now', $tz);
    $from  = $now->format('Y-m-01') . 'T00:00:00+00:00';
    $to    = $now->format('Y-m-t')  . 'T23:59:59+00:00';

    try {
        // All completed corporate rides this month (ordered ascending for tier numbering)
        $rides = $supabase->selectWithOperators('rides', [
            'cid'        => 'eq.' . $cid,
            'status'     => 'eq.completed',
            'created_at' => 'gte.' . $from,
        ], 'id,created_at,fare_eur,final_fare,total_charged,payment_method,source,cid,booking_label,meta', 'created_at.asc', 500);

        // Corporate bookings only (incl. guest rides tagged 'Powercabs Dispatch').
        $rides = array_values(array_filter($rides, fn($r) => corporate_ride_kind($r) !== null));

        // Further filter to within month end (gte filter is open-ended)
        $toTs = strtotime($to);
        $rides = array_values(array_filter($rides, fn($r) => strtotime($r['created_at'] ?? '0') <= $toTs));

        // Compute credits earned from tier config
        $creditsEarned = 0.0;
        foreach ($rides as $i => $ride) {
            $rideNumber = $i + 1;
            foreach ($tiers as $tier) {
                $tFrom = (int)($tier['from'] ?? 1);
                $tTo   = isset($tier['to']) && $tier['to'] !== null ? (int)$tier['to'] : PHP_INT_MAX;
                if ($rideNumber >= $tFrom && $rideNumber <= $tTo) {
                    $creditsEarned += (float)($tier['discount'] ?? 0);
                    break;
                }
            }
        }

        // Compute credits already used (rides paid with corporate_credit this month)
        $creditsUsed = 0.0;
        foreach ($rides as $ride) {
            if (strtolower(trim((string)($ride['payment_method'] ?? ''))) === 'corporate_credit') {
                $creditsUsed += (float)($ride['total_charged'] ?? $ride['final_fare'] ?? $ride['fare_eur'] ?? 0);
            }
        }

        $balance   = max(0.0, round($creditsEarned - $creditsUsed, 2));
        $resetDate = (clone $now)->modify('first day of next month')->format('F j, Y');

        return [
            'is_revenue'     => true,
            'balance'        => $balance,
            'credits_earned' => round($creditsEarned, 2),
            'credits_used'   => round($creditsUsed, 2),
            'month_label'    => $now->format('F Y'),
            'reset_date'     => $resetDate,
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}

