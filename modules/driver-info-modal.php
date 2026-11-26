<?php
/**
 * Shared "Driver info" modal for the dashboard and ride history tables.
 * Include AFTER bootstrap.bundle.js. Exposes:
 *   window.pcRideHasDriverInfo(status)   → bool
 *   window.pcDriverInfoButtonHtml(ride)  → '<button …>' or ''
 * Any element with .btn-driver-info[data-ride-id] opens the modal
 * (delegated, so rows re-rendered by realtime-rides.js keep working).
 * Data comes from php/driver_info.php.
 */
?>
<style>
  .btn-driver-info {
    display: inline-flex; align-items: center; gap: 4px;
    font-size: 12px; font-weight: 600; line-height: 1;
    padding: 6px 10px; border-radius: 8px; white-space: nowrap;
    color: #0f172a; background: #fff; border: 1px solid #e2e8f0;
    transition: background .15s, border-color .15s;
  }
  .btn-driver-info:hover { background: #fff7ed; border-color: #f37a20; color: #c2410c; }
  .btn-driver-info i { font-size: 13px; }

  #driverInfoModal .modal-content { border: 0; border-radius: 16px; }
  #driverInfoModal .di-head { display: flex; align-items: center; gap: 14px; }
  #driverInfoModal .di-avatar {
    width: 64px; height: 64px; border-radius: 50%; flex: 0 0 64px;
    background: #fff7ed; color: #f37a20; display: flex; align-items: center; justify-content: center;
    font-size: 28px; overflow: hidden; border: 2px solid #fed7aa;
  }
  #driverInfoModal .di-avatar img { width: 100%; height: 100%; object-fit: cover; }
  #driverInfoModal .di-name { font-size: 18px; font-weight: 700; color: #0f172a; }
  #driverInfoModal .di-status {
    display: inline-block; margin-top: 4px; font-size: 11px; font-weight: 600;
    color: #15803d; background: #dcfce7; border-radius: 6px; padding: 2px 8px; text-transform: capitalize;
  }
  #driverInfoModal .di-grid {
    display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 18px;
  }
  #driverInfoModal .di-item {
    background: #f8fafc; border: 1px solid #eef2f7; border-radius: 10px; padding: 10px 12px; min-width: 0;
  }
  #driverInfoModal .di-item.full { grid-column: 1 / -1; }
  #driverInfoModal .di-lbl { font-size: 11px; color: #64748b; text-transform: uppercase; letter-spacing: .04em; }
  #driverInfoModal .di-val { font-size: 14px; font-weight: 600; color: #0f172a; word-break: break-word; }
  #driverInfoModal .di-val a { color: #c2410c; text-decoration: none; }
  #driverInfoModal .di-swatch {
    display: inline-block; width: 12px; height: 12px; border-radius: 50%;
    border: 1px solid rgba(0,0,0,.15); vertical-align: -1px; margin-right: 6px;
  }
  #driverInfoModal .di-msg { text-align: center; color: #64748b; padding: 24px 8px; font-size: 14px; }
</style>

<div class="modal fade" id="driverInfoModal" tabindex="-1" aria-labelledby="driverInfoTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width:440px">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <h6 class="modal-title fw-bold" id="driverInfoTitle"><i class="bi bi-person-badge me-1" style="color:#f37a20"></i> Driver Details</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4 pt-3" id="driverInfoBody"></div>
    </div>
  </div>
</div>

<script>
(function () {
  const DRIVER_STATUSES = ['assigned', 'en route', 'enroute', 'arrived', 'in progress', 'dropoff requested', 'completed'];

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  window.pcRideHasDriverInfo = function (status) {
    return DRIVER_STATUSES.includes(String(status || '').toLowerCase().trim());
  };

  window.pcDriverInfoButtonHtml = function (ride) {
    if (!ride || !window.pcRideHasDriverInfo(ride.status)) return '';
    return `<button type="button" class="btn-driver-info" data-ride-id="${esc(ride.id)}" title="View driver &amp; vehicle details">`
         + `<i class="bi bi-person-badge"></i> Driver</button>`;
  };

  const modalEl = document.getElementById('driverInfoModal');
  const bodyEl  = document.getElementById('driverInfoBody');
  if (!modalEl || typeof bootstrap === 'undefined') return;
  const modal = new bootstrap.Modal(modalEl);
  let reqSeq = 0;

  function item(label, valueHtml, full) {
    if (!valueHtml) return '';
    return `<div class="di-item${full ? ' full' : ''}"><div class="di-lbl">${label}</div><div class="di-val">${valueHtml}</div></div>`;
  }

  function render(d, status) {
    const vehicle = [d.vehicle_make, d.vehicle_model].filter(Boolean).join(' ');
    const color = /^#[0-9a-fA-F]{3,8}$/.test(d.color || '')
      ? `<span class="di-swatch" style="background:${d.color}"></span>${esc(d.color.toUpperCase())}`
      : esc(d.color);
    const phone = d.phone
      ? `<a href="tel:${esc(String(d.phone).replace(/[^\d+]/g, ''))}"><i class="bi bi-telephone-fill me-1"></i>${esc(d.phone)}</a>`
      : '';
    const avatar = d.photo
      ? `<img src="${esc(d.photo)}" alt="" onerror="this.replaceWith(Object.assign(document.createElement('i'),{className:'bi bi-person-fill'}))">`
      : `<i class="bi bi-person-fill"></i>`;

    const grid = [
      item('Vehicle', esc(vehicle), true),
      item('Registration', esc(d.plate)),
      item('Colour', color),
      item('Seats', esc(d.seats)),
      item('Phone', phone),
    ].join('');

    bodyEl.innerHTML = `
      <div class="di-head">
        <div class="di-avatar">${avatar}</div>
        <div>
          <div class="di-name">${esc(d.name || 'Driver')}</div>
          <span class="di-status">${esc(String(status || '').replace(/_/g, ' '))}</span>
        </div>
      </div>
      <div class="di-grid">${grid || '<div class="di-item full"><div class="di-val">No vehicle details on file.</div></div>'}</div>`;
  }

  function open(rideId) {
    const seq = ++reqSeq;
    bodyEl.innerHTML = '<div class="di-msg"><span class="spinner-border spinner-border-sm me-2"></span>Loading driver details…</div>';
    modal.show();
    fetch('php/driver_info.php?ride_id=' + encodeURIComponent(rideId), { credentials: 'same-origin' })
      .then(r => r.json())
      .then(data => {
        if (seq !== reqSeq) return;
        if (data && data.success && data.driver) render(data.driver, data.ride_status);
        else bodyEl.innerHTML = `<div class="di-msg"><i class="bi bi-info-circle me-1"></i>${esc((data && data.message) || 'Driver details are not available.')}</div>`;
      })
      .catch(() => {
        if (seq !== reqSeq) return;
        bodyEl.innerHTML = '<div class="di-msg"><i class="bi bi-wifi-off me-1"></i>Network error. Please try again.</div>';
      });
  }

  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.btn-driver-info[data-ride-id]');
    if (!btn) return;
    e.preventDefault();
    open(btn.dataset.rideId);
  });
})();
</script>
