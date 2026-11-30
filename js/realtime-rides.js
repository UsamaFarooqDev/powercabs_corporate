(() => {
  const BC_NAME = 'powercab-corporate-rides';
  const LS_KEY = 'powercab_corporate_rides_refresh';
  const RIDE_STATUS_KEY = 'powercab_corporate_ride_milestones_v2';

  const snapshotUrl = new URL('php/rides_snapshot.php', window.location.href).href;

  function readStoredRideStatuses() {
    try {
      const raw = sessionStorage.getItem(RIDE_STATUS_KEY);
      return raw ? JSON.parse(raw) : null;
    } catch (_) {
      return null;
    }
  }

  function writeStoredRideStatuses(map) {
    try {
      sessionStorage.setItem(RIDE_STATUS_KEY, JSON.stringify(map));
    } catch (_) {
      /* ignore */
    }
  }

  function escapeHtml(v) {
    return String(v == null ? '' : v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function rideLabel(ride) {
    const name = (ride && ride.employee) ? String(ride.employee).trim() : '';
    if (name) return `${name}'s`;
    const pickup = (ride && ride.pickup) ? String(ride.pickup).trim() : '';
    if (pickup) return `the ${pickup} pickup`;
    return 'your';
  }

  function capitalise(str) {
    return str ? str.charAt(0).toUpperCase() + str.slice(1) : str;
  }

  // Milestones that raise a toast, how long it stays on screen (ms) and its
  // text. A milestone counts as reached when its checkpoint exists OR the
  // ride's status says so (older driver-app builds don't always write
  // checkpoints).
  const MILESTONES = {
    accepted: {
      statuses: ['Assigned', 'Arrived', 'En Route', 'In Progress', 'Completed'],
      type: 'success', delay: 10000,
      text: (r, d) => `${d ? `Driver <strong>${escapeHtml(d)}</strong>` : 'A driver'} has been assigned to ${escapeHtml(rideLabel(r))} ride.`,
    },
    arrived: {
      statuses: ['Arrived', 'En Route', 'In Progress', 'Completed'],
      type: 'warning', delay: 10000,
      text: (r, d) => `${d ? `Driver <strong>${escapeHtml(d)}</strong>` : 'The driver'} has arrived at the pickup for ${escapeHtml(rideLabel(r))} ride.`,
    },
    completed: {
      statuses: ['Completed'],
      type: 'success', delay: 12000,
      text: (r) => `${escapeHtml(capitalise(rideLabel(r)))} ride has been completed.`,
    },
  };

  function reachedMilestones(ride) {
    const keys = new Set((ride.timeline || []).map((t) => t.key));
    return Object.keys(MILESTONES).filter((m) => keys.has(m) || MILESTONES[m].statuses.includes(ride.status || ''));
  }

  function notifyRideMilestones(rides) {
    const prev = readStoredRideStatuses();
    const next = {};
    (rides || []).forEach((r) => {
      if (r && r.id != null) next[String(r.id)] = reachedMilestones(r);
    });

    // Only notify after an initial snapshot has been seen, so opening the
    // page doesn't replay toasts for rides that were already assigned/finished.
    if (prev && typeof showToast === 'function') {
      (rides || []).forEach((r) => {
        if (!r || r.id == null) return;
        const key = String(r.id);
        const before = Array.isArray(prev[key]) ? prev[key] : [];
        next[key].filter((m) => !before.includes(m)).forEach((m) => {
          const cfg = MILESTONES[m];
          showToast(cfg.text(r, r.driver_name || ''), cfg.type, { delay: cfg.delay });
          // Keep the bottom-left record for "assigned" so it survives a reload.
          if (m === 'accepted' && typeof window.showPersistentNotification === 'function') {
            window.showPersistentNotification({
              id: 'ride-assigned-' + key,
              title: 'Driver Assigned',
              message: `${r.driver_name ? 'Driver ' + r.driver_name : 'A driver'} has been assigned to ${rideLabel(r)} ride.`,
              type: 'success'
            });
          }
        });
      });
    }

    writeStoredRideStatuses(next);
  }

  function statusClass(status) {
    if (['In Progress', 'Assigned', 'En Route', 'Arrived'].includes(status)) return 'text-warning';
    if (status === 'Completed') return 'text-success';
    if (status === 'Cancelled') return 'text-danger';
    return '';
  }

  function pad(n) { return n < 10 ? '0' + n : '' + n; }

  function formatPickupDateTime(raw) {
    if (!raw) return '';
    const m = String(raw).match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/);
    if (!m) return String(raw);
    const [, y, mo, da, hh, mi] = m;
    const date = `${da}-${mo}-${y.slice(-2)}`;
    let h = parseInt(hh, 10);
    const ampm = h >= 12 ? 'PM' : 'AM';
    h = h % 12 || 12;
    const time = `${pad(h)}:${mi} ${ampm}`;
    return `<div style="color:#111827;line-height:1.2;">${date}</div>`
         + `<div style="font-size:12px;color:#6b7280;line-height:1.2;margin-top:2px;">${time}</div>`;
  }

  function categoryBadge(category) {
    if (category === 'Meet & Greet') {
      return `<span style="font-size:11px;font-weight:600;color:#7c3aed;background:#f5f3ff;border-radius:6px;padding:2px 7px;white-space:nowrap">M&amp;G</span>`;
    }
    return `<span style="font-size:11px;font-weight:600;color:#0369a1;background:#e0f2fe;border-radius:6px;padding:2px 7px;white-space:nowrap">Corporate</span>`;
  }

  function rideRowHtml(ride) {
    const extra = (typeof window.rideRowExtraCells === 'function')
      ? (window.rideRowExtraCells(ride) || '')
      : '';
    return `
      <tr style='border-bottom: 1px solid #e5e5e5;'>
        <td class='py-3' style='font-size: 14px;'>${ride.employee || ''}</td>
        <td class='py-3' style='font-size: 14px;'>${ride.pickup || ''}</td>
        <td class='py-3' style='font-size: 14px;'>${ride.destination || ''}</td>
        <td class='py-3' style='font-size: 14px; white-space: nowrap;'>${formatPickupDateTime(ride.pickupTime)}</td>
        <td class='py-3' style='font-size: 14px;'>${ride.vehicle_number || 'N/A'}</td>
        <td class='py-3' style='font-size: 14px;'>€${ride.fare || 0}</td>
        <td class='py-3' style='font-size: 14px;'>${categoryBadge(ride.category || 'Corporate')}</td>
        <td class='py-3' style='font-size: 14px;'><span class="${statusClass(ride.status || '')}">${ride.status || ''}</span></td>
        <td class='py-3'>${window.pcRideDetailsButtonHtml ? window.pcRideDetailsButtonHtml(ride) : ''}</td>
        ${extra}
      </tr>
    `;
  }

  function setStats(stats) {
    const totalNode = document.getElementById('total-rides');
    const pendingNode = document.getElementById('pending-rides');
    const expenseNode = document.getElementById('total-expense');
    if (totalNode && typeof stats.totalRides !== 'undefined') totalNode.textContent = stats.totalRides;
    if (pendingNode && typeof stats.pendingRides !== 'undefined') pendingNode.textContent = stats.pendingRides;
    if (expenseNode && typeof stats.expense !== 'undefined') expenseNode.textContent = stats.expense;
  }

  function renderRides(rides) {
    const bodyEl = document.getElementById('rides-body');
    if (!bodyEl) return;

    let savedPage = 0;
    let savedSearch = '';
    if (window.ridesDataTable) {
      try {
        const info = window.ridesDataTable.page.info();
        savedPage = info.page;
        savedSearch = window.ridesDataTable.search();
      } catch (_) {
        /* ignore */
      }
      try {
        window.ridesDataTable.destroy();
      } catch (_) {
        /* ignore */
      }
      window.ridesDataTable = null;
    }

    const rows = (rides || []).map(rideRowHtml);
    bodyEl.innerHTML = rows.join('');

    if (typeof window.initRidesDataTable === 'function') {
      window.initRidesDataTable();
    }

    if (window.ridesDataTable) {
      try {
        if (savedSearch) {
          window.ridesDataTable.search(savedSearch);
          const ridesSearch = document.getElementById('ridesSearch');
          if (ridesSearch) ridesSearch.value = savedSearch;
        }
        const info = window.ridesDataTable.page.info();
        const maxPage = Math.max(0, info.pages - 1);
        const targetPage = Math.min(savedPage, maxPage);
        window.ridesDataTable.page(targetPage).draw(false);
      } catch (_) {
        /* ignore */
      }
    }
  }

  // ── Single-flight refresh: never run two fetches in parallel ──
  let refreshDebounceTimer = null;
  let refreshInFlight = false;
  let refreshPending = false;          // a request came in while one was running
  let lastRefreshAt = 0;
  const MIN_REFRESH_GAP_MS = 4000;     // throttle floor — never fetch more often than this

  function doFetchSnapshot() {
    if (refreshInFlight) { refreshPending = true; return; }
    refreshInFlight = true;
    lastRefreshAt = Date.now();
    fetch(snapshotUrl, { credentials: 'same-origin', cache: 'no-store' })
      .then((res) => {
        if (!res.ok) {
          console.warn('[RealtimeRides] snapshot HTTP', res.status, res.statusText);
          return null;
        }
        const ct = res.headers.get('Content-Type') || '';
        if (!ct.includes('application/json')) {
          console.warn('[RealtimeRides] snapshot not JSON, got', ct);
          return null;
        }
        return res.json();
      })
      .then((data) => {
        if (!data || !data.success) return;
        try {
          notifyRideMilestones(data.rides || []);
          rememberRideSignatures(data.rides || []);
          renderRides(data.rides || []);
          // Keeps an open Ride details modal live (modules/ride-details-modal.php).
          if (typeof window.pcRideDetailsUpdate === 'function') window.pcRideDetailsUpdate(data.rides || []);
          setStats(data.stats || {});
        } catch (e) {
          console.error('[RealtimeRides] render error:', e);
        }
      })
      .catch((err) => { console.error('[RealtimeRides] refresh failed:', err); })
      .finally(() => {
        refreshInFlight = false;
        if (refreshPending) {
          refreshPending = false;
          // honour the throttle floor between coalesced refreshes
          const wait = Math.max(0, MIN_REFRESH_GAP_MS - (Date.now() - lastRefreshAt));
          setTimeout(doFetchSnapshot, wait);
        }
      });
  }

  // ── Change detection for Realtime events ──
  // The driver app updates driver_lat/lng on an active ride every few
  // seconds. Those GPS pings change nothing this table shows, so they must
  // not trigger a snapshot fetch; status / driver / cab / checkpoint changes
  // must, immediately.
  const rideSignatures = new Map();
  let hasActiveRide = false;
  const STATUS_TO_RAW = { 'En Route': 'enroute', 'In Progress': 'in_progress' };
  function makeSignature(statusRaw, driverId, vehicle, cpKeys) {
    return [String(statusRaw || '').toLowerCase(), driverId || '', vehicle || '', cpKeys.slice().sort().join(',')].join('|');
  }
  function signatureOfRow(row) {
    let cps = row.checkpoints;
    if (typeof cps === 'string') { try { cps = JSON.parse(cps); } catch (_) { cps = null; } }
    const keys = cps && typeof cps === 'object' && !Array.isArray(cps)
      ? Object.keys(cps).filter((k) => cps[k] && cps[k].at)
      : [];
    return makeSignature(row.status, row.driver_id, row.vehicle_number, keys);
  }
  function rememberRideSignatures(rides) {
    rideSignatures.clear();
    hasActiveRide = false;
    (rides || []).forEach((r) => {
      const keys = (r.timeline || []).filter((t) => t.at).map((t) => t.key);
      const statusRaw = STATUS_TO_RAW[r.status] || r.status;
      const vehicle = r.vehicle_number === 'N/A' ? '' : r.vehicle_number;
      rideSignatures.set(String(r.id), makeSignature(statusRaw, r.driver_id, vehicle, keys));
      if (['Assigned', 'Arrived', 'En Route', 'In Progress'].includes(r.status)) hasActiveRide = true;
    });
  }
  function onRealtimeChange(payload) {
    const row = payload && payload.new;
    if (payload && payload.eventType === 'UPDATE' && row && row.id != null && 'status' in row) {
      const known = rideSignatures.get(String(row.id));
      if (known !== undefined && known === signatureOfRow(row)) return; // GPS-only update
    }
    refreshRides();
  }

  function refreshRides() {
    if (refreshDebounceTimer) clearTimeout(refreshDebounceTimer);
    refreshDebounceTimer = setTimeout(() => {
      refreshDebounceTimer = null;
      // Throttle: enforce a minimum gap between sequential fetches
      const since = Date.now() - lastRefreshAt;
      if (since < MIN_REFRESH_GAP_MS && !refreshInFlight) {
        setTimeout(doFetchSnapshot, MIN_REFRESH_GAP_MS - since);
      } else {
        doFetchSnapshot();
      }
    }, 250);
  }

  window.refreshCorporateRidesDashboard = refreshRides;

  const hasRidesTable = !!document.getElementById('rides-body');
  const hasDashboardStats = !!document.getElementById('total-rides');
  if (hasRidesTable || hasDashboardStats) {
    const pollCfg = window.RIDES_REALTIME_CONFIG || {};
    const rawPoll = pollCfg.pollIntervalMs;
    // Default poll interval bumped from 10s → 60s. The realtime channel
    // (below) handles immediate updates; polling is just a safety net.
    let pollMs = 60000;
    if (rawPoll === 0 || rawPoll === false) {
      pollMs = 0;
    } else if (typeof rawPoll === 'number' && rawPoll >= 15000) {
      pollMs = rawPoll;
    }
    if (pollMs > 0) {
      // Safety net only (Realtime is the primary trigger). Tighter while a
      // driver is on a ride, so timeline steps never lag far behind.
      const ACTIVE_POLL_MS = 15000;
      let lastPollAt = Date.now();
      setInterval(() => {
        if (document.visibilityState === 'hidden') return;
        const due = hasActiveRide ? Math.min(ACTIVE_POLL_MS, pollMs) : pollMs;
        if (Date.now() - lastPollAt < due) return;
        lastPollAt = Date.now();
        refreshRides();
      }, 5000);
      // Catch up straight away when the tab comes back into view.
      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refreshRides();
      });
    }

    try {
      const bc = new BroadcastChannel(BC_NAME);
      bc.onmessage = () => refreshRides();
    } catch (_) {}

    window.addEventListener('storage', (e) => {
      if (e.key === LS_KEY) refreshRides();
    });

    window.addEventListener('pageshow', (e) => {
      if (e.persisted) refreshRides();
    });
  }

  // ── Supabase Realtime (single-subscribe guard) ──
  const cfg = window.RIDES_REALTIME_CONFIG || {};
  const supabaseNs = typeof window.supabase !== 'undefined' ? window.supabase : null;
  if (cfg.supabaseUrl && cfg.supabaseAnonKey && cfg.cid && supabaseNs && typeof supabaseNs.createClient === 'function'
      && !window.__corpRidesRealtimeStarted) {
    window.__corpRidesRealtimeStarted = true;

    let firstSubscribed = true;
    try {
      const supabaseClient = supabaseNs.createClient(cfg.supabaseUrl, cfg.supabaseAnonKey);
      supabaseClient
        .channel(`corporate-rides-${cfg.cid}`)
        .on(
          'postgres_changes',
          {
            event: '*',
            schema: 'public',
            table: 'rides',
            // Only this company's rides (was: every ride on the platform).
            filter: `cid=eq.${cfg.cid}`,
          },
          onRealtimeChange
        )
        .subscribe((status) => {
          if (status === 'SUBSCRIBED' && firstSubscribed) {
            firstSubscribed = false;          // refresh once on first connect
            refreshRides();
          } else if (status === 'CHANNEL_ERROR' || status === 'TIMED_OUT' || status === 'CLOSED') {
            console.warn('[RealtimeRides] channel state:', status);
          }
        });
    } catch (e) {
      console.warn('[RealtimeRides] supabase init skipped:', e && e.message);
    }
  }
})();
