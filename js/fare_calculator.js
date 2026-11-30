/**
 * Live on-screen fare estimate — browser twin of auth/fare_calculator.php,
 * itself a port of pw_dispatcher/lib/fare_calculator.php. KEEP ALL THREE IN
 * SYNC MANUALLY.
 *
 * The pricing map (active pricing_config rows grouped [ride_type][time_period],
 * trimmed to the fare columns) is rendered into the page by PHP as
 * window.PC_PRICING. The server recomputes the fare on save and is the
 * authority on rides.fare_eur; if it disagrees it returns the fresh map and
 * the page calls PCFare.setPricing() and re-quotes.
 */
(function () {
  const MEET_GREET_PREMIUM = 1.10;

  /** PHP round($x, 2) — half away from zero, tolerant of float noise. */
  function round2(x) {
    const s = x < 0 ? -1 : 1;
    return s * Math.round((Math.abs(x) + 1e-9) * 100) / 100;
  }

  function num(v, d) {
    // Mirrors PHP: isset() is false only for null/missing; floatval('') is 0.
    if (v === null || v === undefined) return d;
    const n = parseFloat(v);
    return Number.isFinite(n) ? n : 0;
  }

  /** Current hour (0–23) in Europe/Dublin — booking time, as the server uses. */
  function dublinHour() {
    try {
      const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Europe/Dublin', hour: '2-digit', hourCycle: 'h23',
      }).formatToParts(new Date());
      const h = parseInt(parts.find(p => p.type === 'hour')?.value, 10);
      if (Number.isFinite(h)) return h % 24;
    } catch (_) { /* old browser */ }
    return new Date().getHours();
  }

  function pricing() {
    const p = window.PC_PRICING;
    return p && typeof p === 'object' && !Array.isArray(p) ? p : {};
  }

  /** Port of resolvePricingConfig(). */
  function resolveConfig(map, rideType, hour) {
    let specificKey = '';
    let allKey = '';
    const want = String(rideType || '').toLowerCase();
    Object.keys(map).forEach(k => {
      if (specificKey === '' && k.toLowerCase() === want) specificKey = k;
      if (allKey === '' && k.toLowerCase() === 'all') allKey = k;
    });

    for (const key of [specificKey, allKey]) {
      if (key === '') continue;
      const periods  = map[key] || {};
      const dayCfg   = periods.day   ?? null;
      const nightCfg = periods.night ?? null;
      const bothCfg  = periods.both  ?? null;

      if (dayCfg !== null) {
        const dayStart = dayCfg.day_start_hour != null ? parseInt(dayCfg.day_start_hour, 10) : 8;
        const dayEnd   = dayCfg.day_end_hour   != null ? parseInt(dayCfg.day_end_hour, 10)   : 20;
        if (hour >= dayStart && hour < dayEnd) return dayCfg;
        if (nightCfg !== null) return nightCfg;
        if (bothCfg !== null) return bothCfg;
      } else if (nightCfg !== null) {
        return nightCfg;
      } else if (bothCfg !== null) {
        return bothCfg;
      } else {
        const first = Object.values(periods)[0];
        if (first) return first;
      }
    }
    return null;
  }

  /** Port of pricingDiscountIsLive(). */
  function discountIsLive(cfg) {
    if (!cfg.discount_enabled || !cfg.discount_type) return false;
    const now   = Date.now();
    const from  = cfg.discount_valid_from  ? Date.parse(cfg.discount_valid_from)  : NaN;
    const until = cfg.discount_valid_until ? Date.parse(cfg.discount_valid_until) : NaN;
    if (!Number.isNaN(from)  && now <= from)  return false;
    if (!Number.isNaN(until) && now >= until) return false;
    if (cfg.discount_max_uses != null &&
        parseInt(cfg.discount_uses_count || 0, 10) >= parseInt(cfg.discount_max_uses, 10)) return false;
    return true;
  }

  /** Port of calcFareDetails() — metered fare only. */
  function meteredFare(cfg, distanceKm, durationMin) {
    const surge = cfg.surge_enabled ? num(cfg.surge_multiplier, 1) : 1;
    let raw = (num(cfg.base_fare, 0) + num(cfg.booking_fee, 0)
      + distanceKm * num(cfg.per_km_rate, 0) + durationMin * num(cfg.per_min_rate, 0))
      * num(cfg.type_multiplier, 1) * surge;

    if (discountIsLive(cfg) && raw >= num(cfg.discount_min_fare, 0)) {
      const v = num(cfg.discount_value, 0);
      if (cfg.discount_type === 'percentage') raw -= raw * (v / 100);
      else if (cfg.discount_type === 'fixed') raw -= v;
    }
    return round2(Math.max(raw, num(cfg.minimum_fare, 0)));
  }

  /** Port of calcFareHardcodedFallback() — only when no pricing_config row applies. */
  function fallbackFare(distanceKm, durationMin, rideType, hour) {
    const day = hour >= 8 && hour < 20;
    const meter = 3.0 + (day ? 4.4 : 5.4) + distanceKm * (day ? 1.32 : 1.81) + durationMin * (day ? 0.20 : 0.30);
    const multipliers = {
      'Economy': 1.0, 'Economy XL': 1.2, 'Business': 1.0, 'Business Plus': 1.2,
      'Limousine': 2.0, 'Wheelchair accessible': 1.1, 'Wheelchair Taxi': 1.1,
      'Pets Taxi': 1.15, 'Courier / Parcel': 0.9, 'Parcel Delivery': 0.9,
    };
    return round2(meter * (multipliers[rideType] ?? 1.0));
  }

  /**
   * What the company is quoted — same as corporate_fare_quote():
   * metered [* 1.10 for Meet & Greet] + revenue-model fixed fee.
   */
  function quote(rideType, distanceKm, durationMin, opts) {
    opts = opts || {};
    const km  = Number(distanceKm) || 0;
    const min = Number(durationMin) || 0;
    const hour = Number.isInteger(opts.hour) ? opts.hour : dublinHour();
    const cfg = resolveConfig(pricing(), rideType, hour);
    let fare = cfg ? meteredFare(cfg, km, min) : fallbackFare(km, min, rideType, hour);
    if (opts.meetGreet) fare = round2(fare * MEET_GREET_PREMIUM);
    const fee = parseFloat(opts.fixedFee);
    return round2(fare + (Number.isFinite(fee) && fee > 0 ? fee : 0));
  }

  window.PCFare = {
    quote,
    setPricing(map) { if (map && typeof map === 'object') window.PC_PRICING = map; },
  };
})();
