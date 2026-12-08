<?php
session_start();
require_once __DIR__ . '/auth/supabase.php';
if (!isset($_SESSION['user'])) {
    header('Location: login.php');
    exit;
}

$user      = $_SESSION['user'];
$cid       = $user['cid'] ?? '';
$pageTitle = 'PowerCabs Bills';

$invoices = [];
try {
    $supabase = new SupabaseClient(true);
    $invoices = $supabase->selectWithOperators('corporate_invoices', [
        'cid'   => 'eq.' . $cid,
        'order' => 'created_at.desc',
    ], 'id,cid,company_name,company_email,company_address,po_number,date_from,date_to,rides,total_fare,notes,created_at,paid_at,paid_by_name,paid_by_email');
} catch (Throwable $e) {
    $invoices = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>PowerCabs Corporate – Bills</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"/>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"/>
  <link href="global.css" rel="stylesheet"/>
  <style>
    body { background:#f5f7fa; }

    .bills-hero {
      border-radius:14px;
      background: linear-gradient(135deg,#1a1a2e 0%,#16213e 100%);
      border:1px solid #e2e8f0;
      padding:24px 28px;
      margin-bottom:24px;
      position:relative;
      overflow:hidden;
    }
    .bills-hero::before {
      content:'';position:absolute;inset:0;
      background-image:
        linear-gradient(rgba(255,255,255,.025) 1px,transparent 1px),
        linear-gradient(90deg,rgba(255,255,255,.025) 1px,transparent 1px);
      background-size:32px 32px;pointer-events:none;
    }
    .bills-hero-inner {
      position:relative;z-index:1;
      display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;
    }

    .bills-card {
      background:#fff;
      border-radius:14px;
      border:1px solid #eeeff2;
      box-shadow:0 1px 4px rgba(15,23,42,.04);
    }
    .bills-card-header {
      display:flex;align-items:center;gap:12px;
      padding:16px 20px;
      border-bottom:1px solid #f1f5f9;
    }

    .inv-table { width:100%;border-collapse:collapse }
    .inv-table th {
      text-align:left;padding:10px 14px;
      font-size:var(--fs-th);font-weight:700;
      text-transform:uppercase;letter-spacing:.06em;
      color:#6b7280;background:#f9fafb;
      border-bottom:1px solid #e5e7eb;
    }
    .inv-table td {
      padding:12px 14px;border-bottom:1px solid #f3f4f6;
      font-size:var(--fs-td);vertical-align:middle;color:#111827;
    }
    .inv-table tbody tr:last-child td { border-bottom:none }
    .inv-table tbody tr:hover td { background:#fafafa }

    .mono { font-family:monospace;font-size:12px;color:#f37a20;font-weight:700 }

    .badge-paid   { background:#DCFCE7;color:#16a34a;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:600;display:inline-flex;align-items:center;gap:4px }
    .badge-unpaid { background:#FEF3C7;color:#d97706;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:600 }

    .btn-dl {
      background:#fff;color:#111827;border:1px solid #d1d5db;
      border-radius:7px;font-size:var(--fs-btn);font-weight:500;
      padding:6px 14px;display:inline-flex;align-items:center;gap:6px;
      cursor:pointer;transition:background .15s;line-height:1;
    }
    .btn-dl:hover { background:#f9fafb; }

    .btn-pay {
      background:#f37a20;color:#fff;border:1px solid #f37a20;
      border-radius:7px;font-size:var(--fs-btn);font-weight:500;
      padding:6px 14px;display:inline-flex;align-items:center;gap:6px;
      cursor:pointer;transition:background .15s;line-height:1;
    }
    .btn-pay:hover { background:#e06910; }
    .btn-pay:disabled,.btn-dl:disabled { opacity:.5;cursor:not-allowed }

    .empty-state { text-align:center;padding:56px 20px;color:#9ca3af }
    .empty-state i { font-size:38px;display:block;margin-bottom:12px;color:#d1d5db }

    .toast-container { position:fixed;bottom:24px;right:24px;z-index:9999;display:flex;flex-direction:column;gap:8px }
    .toast-msg {
      padding:11px 16px;border-radius:8px;font-size:13px;font-weight:500;
      min-width:240px;box-shadow:0 4px 16px rgba(0,0,0,.12);
      animation:slideUp .2s ease;
    }
    .toast-msg.success { background:#16a34a;color:#fff }
    .toast-msg.error   { background:#dc2626;color:#fff }
    @keyframes slideUp { from{transform:translateY(10px);opacity:0}to{transform:translateY(0);opacity:1} }
  </style>
</head>
<body>

<?php require 'modules/navbar.php'; ?>

<main class="main-content p-4">

  <!-- Hero -->
  <div class="bills-hero">
    <div class="bills-hero-inner">
      <div style="display:flex;align-items:center;gap:14px">
        <div style="width:42px;height:42px;border-radius:11px;background:rgba(243,122,32,.2);display:flex;align-items:center;justify-content:center;flex-shrink:0">
          <i class="bi bi-receipt-cutoff" style="color:#f37a20;font-size:19px"></i>
        </div>
        <div>
          <div style="color:#fff;font-size:1.1rem;font-weight:700;line-height:1.2">PowerCabs Bills</div>
          <div style="color:rgba(255,255,255,.55);font-size:13px;margin-top:2px">View invoices issued by PowerCabs, download PDFs, and mark payments.</div>
        </div>
      </div>
      <div style="font-size:13px;color:rgba(255,255,255,.5);display:flex;align-items:center;gap:6px">
        <i class="bi bi-building"></i>
        <?= htmlspecialchars($user['name'] ?? $cid) ?>
      </div>
    </div>
  </div>

  <!-- Invoices table -->
  <div class="bills-card">
    <div class="bills-card-header">
      <i class="bi bi-file-earmark-text" style="color:#f37a20;font-size:18px"></i>
      <div>
        <div style="font-size:var(--fs-card-heading);font-weight:600;color:#111827">Invoices</div>
        <div style="font-size:var(--fs-card-sub);color:#6b7280;margin-top:1px"><?= count($invoices) ?> invoice<?= count($invoices) !== 1 ? 's' : '' ?> from PowerCabs</div>
      </div>
    </div>

    <?php if (empty($invoices)): ?>
    <div class="empty-state">
      <i class="bi bi-receipt"></i>
      <div style="font-size:15px;font-weight:600;color:#374151;margin-bottom:4px">No invoices yet</div>
      <div style="font-size:13px">Invoices issued by PowerCabs will appear here.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
      <table class="inv-table">
        <thead>
          <tr>
            <th>Invoice No.</th>
            <th>Period</th>
            <th>PO Number</th>
            <th>Rides</th>
            <th>Amount (excl. VAT)</th>
            <th>Total incl. VAT</th>
            <th>Status</th>
            <th style="text-align:center">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($invoices as $inv):
            $rides    = is_string($inv['rides'] ?? null) ? (json_decode($inv['rides'], true) ?? []) : ($inv['rides'] ?? []);
            $total    = (float)($inv['total_fare'] ?? 0);
            $vat      = round($total * 0.23, 2);
            $totalVat = round($total + $vat, 2);
            $isPaid   = !empty($inv['paid_at']);
            $period   = '';
            if (!empty($inv['date_from'])) $period = $inv['date_from'];
            if (!empty($inv['date_to']))   $period .= ($period ? ' – ' : '') . $inv['date_to'];
            $invJson  = htmlspecialchars(json_encode([
                'invoice_no'    => $inv['id'],
                'cid'           => $inv['cid'],
                'company'       => $inv['company_name'],
                'email'         => $inv['company_email'] ?? '',
                'address'       => $inv['company_address'] ?? '',
                'po_number'     => $inv['po_number'] ?? '',
                'date_from'     => $inv['date_from'] ?? '',
                'date_to'       => $inv['date_to'] ?? '',
                'rows'          => $rides,
                'total'         => $total,
                'billing_model' => '',
                'total_credits' => 0,
            ]), ENT_QUOTES);
          ?>
          <tr>
            <td><span class="mono"><?= htmlspecialchars($inv['id']) ?></span></td>
            <td style="color:#6b7280"><?= htmlspecialchars($period ?: '—') ?></td>
            <td style="color:#6b7280"><?= htmlspecialchars($inv['po_number'] ?? '—') ?></td>
            <td style="color:#374151"><?= count($rides) ?></td>
            <td style="font-weight:600">€<?= number_format($total, 2) ?></td>
            <td style="font-weight:700;color:#f37a20">€<?= number_format($totalVat, 2) ?></td>
            <td>
              <?php if ($isPaid): ?>
              <span class="badge-paid"><i class="bi bi-check-circle-fill" style="font-size:11px"></i> Paid</span>
              <?php if (!empty($inv['paid_by_name'])): ?>
              <div style="font-size:11px;color:#9ca3af;margin-top:3px"><?= htmlspecialchars($inv['paid_by_name']) ?></div>
              <?php endif; ?>
              <?php else: ?>
              <span class="badge-unpaid">Awaiting Payment</span>
              <?php endif; ?>
            </td>
            <td>
              <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap">
                <button class="btn-dl" onclick="downloadInvoicePdf(<?= $invJson ?>)">
                  <i class="bi bi-file-earmark-pdf"></i> Download
                </button>
                <?php if (!$isPaid): ?>
                <button class="btn-pay" onclick="markPaid(<?= htmlspecialchars(json_encode($inv['id']), ENT_QUOTES) ?>, this)">
                  <i class="bi bi-check-circle"></i> Mark Paid
                </button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>

</main>

<div class="toast-container" id="toastContainer"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
/* Sidebar toggle */
const sidebarToggle = document.getElementById('sidebarToggle');
const sidebar       = document.querySelector('.sidebar');
if (sidebarToggle && sidebar) {
  sidebarToggle.addEventListener('click', () => sidebar.classList.toggle('active'));
}

/* Toast */
function showToast(msg, type = 'success') {
  const c = document.getElementById('toastContainer');
  const d = document.createElement('div');
  d.className = 'toast-msg ' + type;
  d.textContent = msg;
  c.appendChild(d);
  setTimeout(() => d.remove(), 4000);
}

/* PDF libs (lazy) */
let _pdfLoaded = false, _pdfQueue = [];
function loadPdfLibs(cb) {
  if (_pdfLoaded) { cb(); return; }
  _pdfQueue.push(cb);
  if (_pdfQueue.length > 1) return;
  let loaded = 0;
  function onLoad() { if (++loaded === 2) { _pdfLoaded = true; _pdfQueue.forEach(f => f()); _pdfQueue = []; } }
  const s1 = document.createElement('script');
  s1.src = 'https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js';
  s1.onload = onLoad;
  const s2 = document.createElement('script');
  s2.src = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js';
  s2.onload = onLoad;
  document.head.appendChild(s1);
  document.head.appendChild(s2);
}

function renderHtmlToPdf(html, areaId, filename, done) {
  loadPdfLibs(() => {
    const container = document.createElement('div');
    container.style.cssText = 'position:fixed;left:-10000px;top:0';
    container.innerHTML = html;
    document.body.appendChild(container);
    const el = container.querySelector('#' + areaId);
    html2canvas(el, { scale: 2, useCORS: true, backgroundColor: '#ffffff' }).then(canvas => {
      const { jsPDF } = window.jspdf;
      const pdf        = new jsPDF('p', 'pt', 'a4');
      const pageWidth  = pdf.internal.pageSize.getWidth();
      const pageHeight = pdf.internal.pageSize.getHeight();
      const pxPerPt    = canvas.width / pageWidth;
      const pageHPx    = pageHeight * pxPerPt;
      let rendered = 0, first = true;
      while (rendered < canvas.height) {
        const sliceH = Math.min(pageHPx, canvas.height - rendered);
        const pg = document.createElement('canvas');
        pg.width = canvas.width; pg.height = sliceH;
        pg.getContext('2d').drawImage(canvas, 0, rendered, canvas.width, sliceH, 0, 0, canvas.width, sliceH);
        if (!first) pdf.addPage();
        pdf.addImage(pg.toDataURL('image/png'), 'PNG', 0, 0, pageWidth, sliceH / pxPerPt);
        rendered += sliceH; first = false;
      }
      pdf.save(filename);
      document.body.removeChild(container);
      done && done();
    }).catch(() => {
      document.body.removeChild(container);
      showToast('Failed to generate PDF.', 'error');
      done && done();
    });
  });
}

function escHtml(s) {
  return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
function fmtDate(d) {
  if (!d) return '—';
  const dt = new Date(d);
  if (isNaN(dt)) return d;
  return dt.toLocaleDateString('en-IE', { day:'2-digit', month:'short', year:'numeric' });
}

function buildInvoiceHtml(data) {
  const period       = (data.date_from || data.date_to) ? `${data.date_from || 'Start'} to ${data.date_to || 'Today'}` : 'All time';
  const vat          = data.total * 0.23;
  const totalInclVat = data.total + vat;

  const rows = (data.rows || []).map(r => `
    <tr style="border-bottom:1px solid #E2E8F0">
      <td style="padding:7px 8px;font-size:11px">${escHtml(fmtDate(r.date))}</td>
      <td style="padding:7px 8px;font-size:11px;font-weight:500">${escHtml(r.employee || '—')}</td>
      <td style="padding:7px 8px;font-size:11px">${escHtml(r.vehicle_type || 'Economy')}</td>
      <td style="padding:7px 8px;font-size:11px">${escHtml(r.pickup || '—')}</td>
      <td style="padding:7px 8px;font-size:11px">${escHtml(r.dest || '—')}</td>
      <td style="padding:7px 8px;font-size:11px;text-align:right;font-weight:600">€${parseFloat(r.fare || 0).toFixed(2)}</td>
    </tr>`).join('');

  return `<div id="billInvoicePrintArea" style="font-family:'Segoe UI',Arial,sans-serif;color:#111827;padding:36px;background:#fff;width:760px">

    <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #F37A20;padding-bottom:20px;margin-bottom:24px">
      <div>
        <img src="assets/powercabs-logo-black.svg" alt="PowerCabs" style="height:48px;width:auto;display:block;margin-bottom:12px">
        <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#6b7280;margin-bottom:3px">From</div>
        <div style="font-size:11.5px;font-weight:700;color:#111827">POWERCABS IRELAND LIMITED</div>
        <div style="font-size:11px;color:#6b7280;line-height:1.75">
          Inchicore, Dublin<br>Tel: 01 2030 727<br>Email: Info@powercabs.ie<br>VAT: TAX 04301619NH
        </div>
      </div>
      <div style="text-align:right">
        <div style="font-size:18px;font-weight:800;color:#111827;letter-spacing:-.01em">CORPORATE INVOICE</div>
        <div style="font-size:12px;color:#6b7280;margin-top:6px">Invoice No: <b style="color:#f37a20">${escHtml(data.invoice_no)}</b></div>
        ${data.po_number ? `<div style="font-size:12px;color:#6b7280">PO Number: <b>${escHtml(data.po_number)}</b></div>` : ''}
        <div style="font-size:12px;color:#6b7280">Period: <b>${escHtml(period)}</b></div>
        <div style="font-size:11px;color:#9ca3af;margin-top:3px">Generated: ${escHtml(fmtDate(new Date().toISOString()))}</div>
      </div>
    </div>

    <div style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:14px 18px;margin-bottom:22px">
      <div style="font-size:10px;font-weight:700;color:#f37a20;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px">Billed To</div>
      <div style="font-size:14px;font-weight:700;color:#111827">${escHtml(data.company)}</div>
      ${data.address ? `<div style="font-size:12px;color:#6b7280;margin-top:3px">${escHtml(data.address)}</div>` : ''}
      ${data.email   ? `<div style="font-size:12px;color:#6b7280">${escHtml(data.email)}</div>` : ''}
      <div style="font-size:11px;color:#9ca3af;margin-top:3px">Account ID: ${escHtml(data.cid)}</div>
    </div>

    <table style="width:100%;border-collapse:collapse;margin-bottom:20px">
      <thead>
        <tr style="background:#f9fafb">
          <th style="text-align:left;padding:8px;border-bottom:2px solid #111827;color:#6b7280;font-size:10px;text-transform:uppercase">Date</th>
          <th style="text-align:left;padding:8px;border-bottom:2px solid #111827;color:#6b7280;font-size:10px;text-transform:uppercase">Employee</th>
          <th style="text-align:left;padding:8px;border-bottom:2px solid #111827;color:#6b7280;font-size:10px;text-transform:uppercase">Ride Type</th>
          <th style="text-align:left;padding:8px;border-bottom:2px solid #111827;color:#6b7280;font-size:10px;text-transform:uppercase">Pickup</th>
          <th style="text-align:left;padding:8px;border-bottom:2px solid #111827;color:#6b7280;font-size:10px;text-transform:uppercase">Destination</th>
          <th style="text-align:right;padding:8px;border-bottom:2px solid #111827;color:#6b7280;font-size:10px;text-transform:uppercase">Fare</th>
        </tr>
      </thead>
      <tbody>${rows || '<tr><td colspan="6" style="text-align:center;padding:20px;color:#9ca3af;font-size:12px">No ride details recorded</td></tr>'}</tbody>
    </table>

    <div style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;padding:16px 18px;margin-bottom:20px">
      <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#6b7280;margin-bottom:10px">Invoice Summary</div>
      <div style="display:flex;justify-content:space-between;font-size:13px;padding:4px 0;border-bottom:1px solid #e5e7eb">
        <span style="color:#6b7280">Subtotal (excl. VAT)</span><span style="font-weight:600">€${data.total.toFixed(2)}</span>
      </div>
      <div style="display:flex;justify-content:space-between;font-size:13px;padding:4px 0;border-bottom:1px solid #e5e7eb">
        <span style="color:#6b7280">VAT 23%</span><span style="font-weight:600">€${vat.toFixed(2)}</span>
      </div>
      <div style="display:flex;justify-content:space-between;font-size:16px;font-weight:800;padding:10px 0 0">
        <span style="color:#111827">Total incl. VAT</span><span style="color:#f37a20">€${totalInclVat.toFixed(2)}</span>
      </div>
    </div>

    <div style="text-align:center;border-top:1px solid #e5e7eb;padding-top:14px;font-size:11px;color:#9ca3af">
      Please remit payment per your agreed billing cycle with PowerCabs.<br>
      PowerCabs · powercabs.ie · info@powercabs.ie
    </div>
  </div>`;
}

function downloadInvoicePdf(inv) {
  const filename = `PowerCabs-Invoice-${inv.invoice_no}-${new Date().toISOString().slice(0,10)}.pdf`;
  renderHtmlToPdf(buildInvoiceHtml(inv), 'billInvoicePrintArea', filename);
}

/* Mark as Paid */
async function markPaid(invoiceId, btn) {
  if (!confirm('Mark invoice ' + invoiceId + ' as paid?\n\nPowerCabs will be notified by email.')) return;
  const orig = btn.innerHTML;
  btn.disabled = true;
  btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Processing…';
  try {
    const fd = new FormData();
    fd.append('invoice_id', invoiceId);
    const res  = await fetch('php/mark_invoice_paid.php', { method:'POST', body:fd });
    const data = await res.json();
    if (data.success) {
      showToast('Invoice marked as paid. PowerCabs has been notified.', 'success');
      setTimeout(() => location.reload(), 1600);
    } else {
      showToast(data.message || 'Failed to mark as paid.', 'error');
      btn.disabled = false;
      btn.innerHTML = orig;
    }
  } catch (err) {
    showToast('Network error: ' + err.message, 'error');
    btn.disabled = false;
    btn.innerHTML = orig;
  }
}
</script>
</body>
</html>
