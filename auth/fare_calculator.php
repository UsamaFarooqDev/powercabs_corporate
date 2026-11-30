<?php
/**
 * Corporate fare calculator — port of pw_dispatcher/lib/fare_calculator.php
 * (loadPricingConfigMap / resolvePricingConfig / pricingDiscountIsLive /
 * calcFareDetails / calcFareHardcodedFallback). KEEP IN SYNC MANUALLY with
 * that file and with the browser twin in js/fare_calculator.js.
 *
 * Fares come from the live `pricing_config` table, exactly like the
 * Dispatcher and the passenger app (pw_app ride_selection.dart):
 *   - day/night is picked from the day row's own day_start_hour/day_end_hour,
 *     evaluated at the CURRENT Europe/Dublin hour (booking time — the app and
 *     the Dispatcher price scheduled rides at booking time too);
 *   - (base_fare + booking_fee + km*per_km_rate + min*per_min_rate)
 *       * type_multiplier * surge_multiplier (when surge_enabled)
 *     -> live config discount -> minimum_fare clamp.
 * Corporate then adds, on top of that metered fare:
 *   - +10% for Meet & Greet bookings (CORPORATE_MEET_GREET_PREMIUM);
 *   - the flat revenue-model fixed fee (corporate.revenue_fixed_fee).
 *
 * php/save_ride.php and php/save_meetgreet.php are the authority: they
 * recompute the fare with these functions and write that to rides.fare_eur.
 * The browser only shows an estimate from the same config.
 *
 * Requires auth/supabase.php to be loaded first.
 */

const CORPORATE_MEET_GREET_PREMIUM = 1.10;

/**
 * pricing_config columns the fare math reads. Only these are kept (and sent
 * to the browser) — the table also holds driver-commission and scheduling
 * settings that the booking page has no business seeing.
 */
const CORPORATE_PRICING_FIELDS = [
    'id', 'ride_type', 'time_period', 'day_start_hour', 'day_end_hour',
    'base_fare', 'booking_fee', 'per_km_rate', 'per_min_rate', 'type_multiplier',
    'minimum_fare', 'surge_enabled', 'surge_multiplier', 'surge_label',
    'range_low_pct', 'range_high_pct',
    'discount_enabled', 'discount_type', 'discount_value', 'discount_label',
    'discount_valid_from', 'discount_valid_until', 'discount_max_uses',
    'discount_uses_count', 'discount_min_fare',
];

function corporate_dublin_hour(): int {
    return (int) (new DateTimeImmutable('now', corporate_business_tz()))->format('G');
}

/**
 * Every active pricing_config row grouped as [ride_type][time_period] => row
 * (missing ride_type → 'all', missing time_period → 'day'), trimmed to
 * CORPORATE_PRICING_FIELDS. Returns [] when Supabase is unreachable; callers
 * then use the Dispatcher's last-resort fallback.
 */
function corporate_load_pricing_config_map(SupabaseClient $db): array {
    try {
        $rows = $db->select('pricing_config', ['is_active' => 'true']);
    } catch (Throwable $e) {
        error_log('[fare_calculator] pricing_config lookup failed: ' . $e->getMessage());
        return [];
    }
    $keep = array_flip(CORPORATE_PRICING_FIELDS);
    $map = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !isset($row['is_active']) || $row['is_active'] !== true) continue;
        $type   = (string) ($row['ride_type'] ?? 'all');
        $period = (string) ($row['time_period'] ?? 'day');
        $map[$type][$period] = array_intersect_key($row, $keep);
    }
    return $map;
}

/**
 * Port of resolvePricingConfig(): case-insensitive ride-type key first, then
 * 'all'. Day vs night uses the day row's own day_start_hour/day_end_hour
 * (default 8–20). A key that yields nothing falls through to 'all'.
 */
function corporate_resolve_pricing_config(array $pricing, string $rideType, int $hour): ?array {
    $specificKey = '';
    $allKey = '';
    foreach (array_keys($pricing) as $k) {
        $k = (string) $k;
        if ($specificKey === '' && strtolower($k) === strtolower($rideType)) $specificKey = $k;
        if ($allKey === '' && strtolower($k) === 'all') $allKey = $k;
    }

    foreach ([$specificKey, $allKey] as $key) {
        if ($key === '') continue;
        $periods  = $pricing[$key];
        $dayCfg   = $periods['day'] ?? null;
        $nightCfg = $periods['night'] ?? null;
        $bothCfg  = $periods['both'] ?? null;

        if ($dayCfg !== null) {
            $dayStart = isset($dayCfg['day_start_hour']) ? intval($dayCfg['day_start_hour']) : 8;
            $dayEnd   = isset($dayCfg['day_end_hour']) ? intval($dayCfg['day_end_hour']) : 20;
            if ($hour >= $dayStart && $hour < $dayEnd) return $dayCfg;
            if ($nightCfg !== null) return $nightCfg;
            if ($bothCfg !== null) return $bothCfg;
        } elseif ($nightCfg !== null) {
            return $nightCfg;
        } elseif ($bothCfg !== null) {
            return $bothCfg;
        } elseif (!empty($periods)) {
            return reset($periods);
        }
    }
    return null;
}

/** Port of pricingDiscountIsLive(): enabled, inside its date window, under max uses. */
function corporate_pricing_discount_is_live(array $cfg): bool {
    if (empty($cfg['discount_enabled']) || empty($cfg['discount_type'])) return false;
    $now   = time();
    $from  = !empty($cfg['discount_valid_from']) ? strtotime($cfg['discount_valid_from']) : false;
    $until = !empty($cfg['discount_valid_until']) ? strtotime($cfg['discount_valid_until']) : false;
    if ($from !== false && $now <= $from) return false;
    if ($until !== false && $now >= $until) return false;
    if (isset($cfg['discount_max_uses']) && intval($cfg['discount_uses_count'] ?? 0) >= intval($cfg['discount_max_uses'])) return false;
    return true;
}

/** Port of calcFareDetails() for one pricing_config row (metered fare, before corporate add-ons). */
function corporate_calc_fare_details(array $cfg, float $distanceKm, float $durationMin): array {
    $f = function ($k, $d = 0.0) use ($cfg) {
        return isset($cfg[$k]) ? floatval($cfg[$k]) : $d;
    };

    $surgeOn = !empty($cfg['surge_enabled']);
    $surge   = $surgeOn ? $f('surge_multiplier', 1.0) : 1.0;

    $raw = ($f('base_fare') + $f('booking_fee') + ($distanceKm * $f('per_km_rate')) + ($durationMin * $f('per_min_rate')))
        * $f('type_multiplier', 1.0) * $surge;

    $discountLabel = null;
    if (corporate_pricing_discount_is_live($cfg)) {
        $discVal = $f('discount_value');
        if ($raw >= $f('discount_min_fare')) {
            if ($cfg['discount_type'] === 'percentage') {
                $raw -= $raw * ($discVal / 100);
            } elseif ($cfg['discount_type'] === 'fixed') {
                $raw -= $discVal;
            }
        }
        $label = $cfg['discount_label'] ?? 'Promo';
        if ($cfg['discount_type'] === 'percentage') {
            $discountLabel = $label . ' • ' . number_format($discVal, 0) . '% off';
        } elseif ($cfg['discount_type'] === 'fixed') {
            $discountLabel = $label . ' • €' . number_format($discVal, 2) . ' off';
        } else {
            $discountLabel = $label;
        }
    }

    $surgeLabel = null;
    if ($surgeOn && $surge > 1.0) {
        $surgeLabel = $cfg['surge_label'] ?? (number_format($surge, 1) . 'x');
    }

    return [
        'fare_eur'          => round(max($raw, $f('minimum_fare')), 2),
        'range_low_pct'     => $f('range_low_pct', 0.85),
        'range_high_pct'    => $f('range_high_pct', 1.20),
        'surge_label'       => $surgeLabel,
        'discount_label'    => $discountLabel,
        'pricing_config_id' => $cfg['id'] ?? null,
    ];
}

/**
 * Port of calcFareHardcodedFallback(). Used ONLY when no pricing_config row
 * applies at all (table unreachable/empty), same as the Dispatcher, so a
 * booking is never priced at €0.
 */
function corporate_calc_fare_fallback(float $distanceKm, float $durationMin, string $rideType, int $hour): float {
    $day = $hour >= 8 && $hour < 20;
    $meter = 3.0 + ($day ? 4.4 : 5.4) + ($distanceKm * ($day ? 1.32 : 1.81)) + ($durationMin * ($day ? 0.20 : 0.30));
    $multipliers = [
        'Economy' => 1.0, 'Economy XL' => 1.2, 'Business' => 1.0, 'Business Plus' => 1.2,
        'Limousine' => 2.0, 'Wheelchair accessible' => 1.1, 'Wheelchair Taxi' => 1.1,
        'Pets Taxi' => 1.15, 'Courier / Parcel' => 0.9, 'Parcel Delivery' => 0.9,
    ];
    return round($meter * ($multipliers[$rideType] ?? 1.0), 2);
}

/** Flat per-ride fee for revenue-model accounts (0 otherwise). */
function corporate_revenue_fixed_fee(array $billing): float {
    if (strtolower((string) ($billing['billing_model'] ?? '')) !== 'revenue') return 0.0;
    $fee = round(floatval($billing['revenue_fixed_fee'] ?? 0), 2);
    return $fee > 0 ? $fee : 0.0;
}

/**
 * The fare the company is quoted and billed for one trip:
 *   metered (pricing_config) [* 1.10 for Meet & Greet] + revenue fixed fee.
 *
 * @return array{fare_eur:float, metered_eur:float, fare_min:float, fare_max:float,
 *               surge_label:?string, discount_label:?string,
 *               pricing_config_id:?string, source:string}
 */
function corporate_fare_quote(array $pricingMap, string $rideType, float $distanceKm, float $durationMin,
                              array $billing, bool $meetGreet = false, ?int $hour = null): array {
    $hour = $hour ?? corporate_dublin_hour();
    $cfg  = corporate_resolve_pricing_config($pricingMap, $rideType, $hour);

    if ($cfg !== null) {
        $details = corporate_calc_fare_details($cfg, $distanceKm, $durationMin);
        $source  = 'pricing_config';
    } else {
        $details = [
            'fare_eur'          => corporate_calc_fare_fallback($distanceKm, $durationMin, $rideType, $hour),
            'range_low_pct'     => 0.85,
            'range_high_pct'    => 1.20,
            'surge_label'       => null,
            'discount_label'    => null,
            'pricing_config_id' => null,
        ];
        $source = 'fallback';
    }

    $metered = $details['fare_eur'];
    $fare    = $meetGreet ? round($metered * CORPORATE_MEET_GREET_PREMIUM, 2) : $metered;
    $fare    = round($fare + corporate_revenue_fixed_fee($billing), 2);

    return [
        'fare_eur'          => $fare,
        'metered_eur'       => $metered,
        'fare_min'          => round($fare * $details['range_low_pct'], 2),
        'fare_max'          => round($fare * $details['range_high_pct'], 2),
        'surge_label'       => $details['surge_label'],
        'discount_label'    => $details['discount_label'],
        'pricing_config_id' => $details['pricing_config_id'],
        'source'            => $source,
    ];
}

/**
 * Server-side fare check used by the save endpoints. The client sends the
 * fare it displayed; the server recomputes it. Anything more than a cent or
 * so apart (config changed while the page was open, browser clock on the
 * other side of a day/night boundary, tampering) is refused so the user
 * never books — or pays via Stripe — a price they were not shown.
 */
const CORPORATE_FARE_TOLERANCE_EUR = 0.02;

function corporate_fare_mismatch(float $clientFare, float $serverFare): bool {
    return abs($clientFare - $serverFare) > CORPORATE_FARE_TOLERANCE_EUR;
}

/** rides.meta fields the driver app reads for the fare range / badges (same keys the Dispatcher writes). */
function corporate_fare_meta(array $quote): array {
    $meta = ['fare_min' => $quote['fare_min'], 'fare_max' => $quote['fare_max']];
    if ($quote['discount_label'] !== null) $meta['discount_label'] = $quote['discount_label'];
    if ($quote['surge_label'] !== null)    $meta['surge_label']    = $quote['surge_label'];
    if ($quote['pricing_config_id'] !== null) $meta['pricing_config_id'] = $quote['pricing_config_id'];
    return $meta;
}
