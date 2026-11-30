<?php
/**
 * Shared "Ride details" modal for the dashboard and ride history tables.
 * Include AFTER bootstrap.bundle.js, with the page's normalised rides in $rides
 * (corporate_fetch_rides()). Exposes:
 *   window.pcRideDetailsButtonHtml(ride) → '<button …>'
 *   window.pcRideDetailsUpdate(rides)    → called by js/realtime-rides.js after
 *                                          every snapshot; refreshes the store and
 *                                          re-renders the modal if it is open.
 * Any .btn-ride-details[data-ride-id] opens the modal (delegated, so rows
 * re-rendered by realtime-rides.js keep working).
 *
 * The timeline comes from corporate_ride_timeline() (rides.checkpoints, true
 * UTC → Irish wall-clock "Y-m-dTH:i:s"), in the order the steps happened.
 */
$pcRideStore = [];
foreach (($rides ?? []) as $r) {
    if (!isset($r['id'])) continue;
    $pcRideStore[(string)$r['id']] = [
        'id'          => (string)$r['id'],
        'employee'    => $r['employee'] ?? '',
        'party'       => $r['party'] ?? '',
        'pickup'      => $r['pickup'] ?? '',
        'destination' => $r['destination'] ?? '',
        'pickupTime'  => $r['pickupTime'] ?? '',
        'status'      => $r['status'] ?? '',
        'category'    => $r['category'] ?? '',
        'timeline'    => $r['timeline'] ?? [],
    ];
}
?>
<style>
  .btn-ride-details {
    display: inline-flex; align-items: center; gap: 4px;
    font-size: 12px; font-weight: 600; line-height: 1;
    padding: 6px 10px; border-radius: 8px; white-space: nowrap;
    color: #0f172a; background: #fff; border: 1px solid #e2e8f0;
    transition: background .15s, border-color .15s;
  }
  .btn-ride-details:hover { background: #fff7ed; border-color: #f37a20; color: #c2410c; }
  .btn-ride-details i { font-size: 13px; }
  .btn-ride-details .rd-dot {
    width: 7px; height: 7px; border-radius: 50%; background: #f37a20;
    box-shadow: 0 0 0 0 rgba(243,122,32,.6); animation: rdPulse 1.6s infinite;
  }
  @keyframes rdPulse { 70% { box-shadow: 0 0 0 6px rgba(243,122,32,0); } 100% { box-shadow: 0 0 0 0 rgba(243,122,32,0); } }

  #rideDetailsModal .modal-content { border: 0; border-radius: 16px; }
  #rideDetailsModal .rd-summary {
    background: #f8fafc; border: 1px solid #eef2f7; border-radius: 12px; padding: 12px 14px;
  }
  #rideDetailsModal .rd-who { font-size: 16px; font-weight: 700; color: #0f172a; }
  #rideDetailsModal .rd-party { font-size: 12px; color: #64748b; margin-left: 4px; font-weight: 500; }
  #rideDetailsModal .rd-tags { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
  #rideDetailsModal .rd-tag {
    font-size: 11px; font-weight: 600; border-radius: 6px; padding: 2px 8px;
    background: #e0f2fe; color: #0369a1;
  }
  #rideDetailsModal .rd-tag.mg { background: #f5f3ff; color: #7c3aed; }
  #rideDetailsModal .rd-tag.st { background: #fff7ed; color: #c2410c; }
  #rideDetailsModal .rd-route { margin-top: 10px; font-size: 13px; color: #334155; }
  #rideDetailsModal .rd-route div { display: flex; gap: 8px; align-items: flex-start; margin-top: 4px; }
  #rideDetailsModal .rd-route i { margin-top: 2px; }
  #rideDetailsModal .rd-section {
    font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em;
    color: #64748b; margin: 18px 0 10px; display: flex; justify-content: space-between; align-items: center;
  }
  #rideDetailsModal .rd-live { font-size: 11px; color: #16a34a; text-transform: none; letter-spacing: 0; font-weight: 600; }
  #rideDetailsModal .rd-live::before {
    content: ""; display: inline-block; width: 7px; height: 7px; border-radius: 50%;
    background: #16a34a; margin-right: 5px; vertical-align: 1px;
  }

  /* Timeline */
  .rd-tl { list-style: none; margin: 0; padding: 0 0 0 22px; position: relative; }
  .rd-tl::before {
    content: ""; position: absolute; left: 7px; top: 8px; bottom: 8px;
    width: 2px; background: #e5e7eb; border-radius: 2px;
  }
  .rd-tl li { position: relative; padding: 0 0 14px; }
  .rd-tl li:last-child { padding-bottom: 0; }
  .rd-tl li::before {
    content: ""; position: absolute; left: -22px; top: 3px;
    width: 16px; height: 16px; border-radius: 50%; background: #fff; border: 3px solid #9ca3af;
  }
  .rd-tl .rd-step { font-size: 14px; font-weight: 600; color: #0f172a; }
  .rd-tl .rd-time { font-size: 12.5px; color: #64748b; margin-top: 1px; }
  .rd-tl .rd-time.na { font-style: italic; color: #94a3b8; }
  .rd-tl .s-accepted::before  { border-color: #2563eb; }
  .rd-tl .s-arrived::before   { border-color: #f37a20; }
  .rd-tl .s-started::before   { border-color: #d97706; background: #fef3c7; }
  .rd-tl .s-completed::before { border-color: #16a34a; background: #16a34a; }
  .rd-tl .s-cancelled::before { border-color: #dc2626; background: #dc2626; }
  .rd-tl .s-next::before      { border-style: dashed; border-color: #cbd5e1; }
  .rd-tl .s-next .rd-step     { color: #94a3b8; font-weight: 500; }
  #rideDetailsModal .rd-empty { text-align: center; color: #64748b; padding: 14px 8px; font-size: 13.5px; }
</style>

<div class="modal fade" id="rideDetailsModal" tabindex="-1" aria-labelledby="rideDetailsTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width:460px">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <h6 class="modal-title fw-bold" id="rideDetailsTitle"><i class="bi bi-clock-history me-1" style="color:#f37a20"></i> Ride Details</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4 pt-3" id="rideDetailsBody"></div>
    </div>
  </div>
</div>

<script>
(function () {
  // Rides as rendered by PHP; js/realtime-rides.js keeps it current.
  const store = new Map(Object.entries(<?= json_encode((object)$pcRideStore, JSON_HEX_TAG | JSON_HEX_AMP) ?>));
  const ACTIVE = ['Assigned', 'Arrived', 'En Route', 'In Progress'];
  const STEP_ORDER = ['accepted', 'arrived', 'started', 'completed'];
  const STEP_LABEL = {
    accepted: 'Driver assigned', arrived: 'Driver arrived',
    started: 'Ride started · en route', completed: 'Ride completed',
  };
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  /** "Y-m-dTH:i:s" (already Irish wall-clock) → "30 Nov 2026, 10:24 AM". */
  function fmt(local) {
    const m = String(local || '').match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/);
    if (!m) return '';
    let h = parseInt(m[4], 10);
    const ampm = h >= 12 ? 'PM' : 'AM';
    h = h % 12 || 12;
    return `${m[3]} ${MONTHS[parseInt(m[2], 10) - 1]} ${m[1]}, ${String(h).padStart(2, '0')}:${m[5]} ${ampm}`;
  }

  window.pcRideDetailsButtonHtml = function (ride) {
    if (!ride || ride.id == null) return '';
    const live = ACTIVE.includes(ride.status || '') ? '<span class="rd-dot" title="Ride in progress"></span>' : '';
    return `<button type="button" class="btn-ride-details" data-ride-id="${esc(ride.id)}" title="View ride timeline">`
         + `<i class="bi bi-clock-history"></i> Ride details ${live}</button>`;
  };

  const modalEl = document.getElementById('rideDetailsModal');
  const bodyEl  = document.getElementById('rideDetailsBody');
  if (!modalEl || typeof bootstrap === 'undefined') return;
  const modal = new bootstrap.Modal(modalEl);
  let openId = null;

  function timelineHtml(ride) {
    const items = ride.timeline || [];
    const status = ride.status || '';
    if (!items.length) {
      const waiting = ['Pending', 'Searching', 'Scheduled'].includes(status);
      return `<div class="rd-empty"><i class="bi bi-hourglass-split me-1"></i>`
           + (waiting ? 'Waiting for a driver to accept this ride.' : 'No ride updates recorded yet.') + `</div>`;
    }
    const done = new Set(items.map(i => i.key));
    let html = items.map(it => {
      const when = fmt(it.at);
      return `<li class="s-${esc(it.key)}"><div class="rd-step">${esc(it.label)}</div>`
           + (when ? `<div class="rd-time">${when}</div>` : `<div class="rd-time na">Time not recorded</div>`)
           + `</li>`;
    }).join('');
    // While the ride is in progress, show the steps still to come (greyed).
    if (ACTIVE.includes(status) && !done.has('cancelled')) {
      html += STEP_ORDER.filter(k => !done.has(k))
        .map(k => `<li class="s-next"><div class="rd-step">${STEP_LABEL[k]}</div></li>`).join('');
    }
    return `<ol class="rd-tl">${html}</ol>`;
  }

  function render(ride) {
    const isMg = ride.category === 'Meet & Greet';
    const pickupWhen = fmt(ride.pickupTime);
    const live = ACTIVE.includes(ride.status || '');
    bodyEl.innerHTML = `
      <div class="rd-summary">
        <div class="rd-who">${esc(ride.employee || 'Passenger')}${ride.party ? `<span class="rd-party">· ${esc(ride.party)}</span>` : ''}</div>
        <div class="rd-tags">
          <span class="rd-tag ${isMg ? 'mg' : ''}">${isMg ? 'Meet &amp; Greet' : 'Corporate'}</span>
          ${ride.status ? `<span class="rd-tag st">${esc(ride.status)}</span>` : ''}
          ${ride.driver_name ? `<span class="rd-tag" style="background:#f1f5f9;color:#334155"><i class="bi bi-person-badge me-1"></i>${esc(ride.driver_name)}</span>` : ''}
        </div>
        <div class="rd-route">
          <div><i class="bi bi-geo-alt-fill" style="color:#16a34a"></i><span>${esc(ride.pickup || '—')}</span></div>
          <div><i class="bi bi-flag-fill" style="color:#dc2626"></i><span>${esc(ride.destination || '—')}</span></div>
          ${pickupWhen ? `<div><i class="bi bi-calendar-event" style="color:#64748b"></i><span>Pickup: ${pickupWhen}</span></div>` : ''}
        </div>
      </div>
      <div class="rd-section"><span>Ride timeline (Irish time)</span>${live ? '<span class="rd-live">Updating live</span>' : ''}</div>
      ${timelineHtml(ride)}`;
  }

  function open(rideId) {
    const ride = store.get(String(rideId));
    openId = String(rideId);
    if (ride) render(ride);
    else bodyEl.innerHTML = '<div class="rd-empty"><i class="bi bi-info-circle me-1"></i>Ride details are not available. Please refresh the page.</div>';
    modal.show();
  }

  modalEl.addEventListener('hidden.bs.modal', () => { openId = null; });

  // Called by js/realtime-rides.js with every fresh snapshot.
  window.pcRideDetailsUpdate = function (rides) {
    (rides || []).forEach(r => { if (r && r.id != null) store.set(String(r.id), r); });
    if (openId && store.has(openId)) render(store.get(openId));
  };

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.btn-ride-details[data-ride-id]');
    if (!btn) return;
    e.preventDefault();
    open(btn.dataset.rideId);
  });
})();
</script>
