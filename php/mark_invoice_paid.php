<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
}

$invoiceId = trim($_POST['invoice_id'] ?? '');
if ($invoiceId === '') {
    echo json_encode(['success' => false, 'message' => 'Missing invoice ID.']);
    exit;
}

$user = $_SESSION['user'];
$cid  = $user['cid'] ?? '';
if ($cid === '') {
    echo json_encode(['success' => false, 'message' => 'No company account linked.']);
    exit;
}

require_once __DIR__ . '/../auth/supabase.php';

try {
    $supabase = new SupabaseClient(true);

    // Fetch invoice and verify it belongs to this company
    $rows = $supabase->selectWithOperators('corporate_invoices', [
        'id'  => 'eq.' . $invoiceId,
        'cid' => 'eq.' . $cid,
    ], 'id,cid,company_name,company_email,total_fare,paid_at');

    if (empty($rows)) {
        echo json_encode(['success' => false, 'message' => 'Invoice not found or access denied.']);
        exit;
    }

    $invoice = $rows[0];
    if (!empty($invoice['paid_at'])) {
        echo json_encode(['success' => false, 'message' => 'Invoice is already marked as paid.']);
        exit;
    }

    $paidByName  = trim((string)($user['name']  ?? ''));
    $paidByEmail = trim((string)($user['email'] ?? ''));
    $now         = date('c');

    // Update paid status in Supabase
    $supabase->update('corporate_invoices', ['id' => $invoiceId], [
        'paid_at'       => $now,
        'paid_by_name'  => $paidByName,
        'paid_by_email' => $paidByEmail,
    ]);

} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    exit;
}

// Send notification email to info@powercabs.ie
require_once __DIR__ . '/../auth/config.php';
require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

$companyName = $invoice['company_name'] ?? $cid;
$total       = number_format((float)($invoice['total_fare'] ?? 0), 2);
$vat         = number_format((float)($invoice['total_fare'] ?? 0) * 0.23, 2);
$totalVat    = number_format((float)($invoice['total_fare'] ?? 0) * 1.23, 2);

$emailSent = false;
try {
    $host     = defined('MAIL_HOST')         ? MAIL_HOST         : '';
    $user_m   = defined('MAIL_USERNAME')     ? MAIL_USERNAME     : '';
    $pass_m   = defined('MAIL_PASSWORD')     ? MAIL_PASSWORD     : '';
    $fromAddr = defined('MAIL_FROM_ADDRESS') ? MAIL_FROM_ADDRESS : $user_m;
    $fromName = defined('MAIL_FROM_NAME')    ? MAIL_FROM_NAME    : 'PowerCabs';
    $port     = defined('MAIL_SMTP_PORT')    ? (int)MAIL_SMTP_PORT : 587;

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host       = $host;
    $mail->SMTPAuth   = true;
    $mail->Username   = $user_m;
    $mail->Password   = $pass_m;
    $mail->SMTPSecure = $port === 465 ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = $port;
    $mail->CharSet    = 'UTF-8';
    $mail->SMTPDebug  = 0;

    $mail->setFrom($fromAddr, $fromName);
    $mail->addAddress('info@powercabs.ie', 'PowerCabs');

    $safeCompany    = htmlspecialchars($companyName,  ENT_QUOTES, 'UTF-8');
    $safeInvoiceId  = htmlspecialchars($invoiceId,    ENT_QUOTES, 'UTF-8');
    $safePaidBy     = htmlspecialchars($paidByName,   ENT_QUOTES, 'UTF-8');
    $safePaidEmail  = htmlspecialchars($paidByEmail,  ENT_QUOTES, 'UTF-8');
    $safeNow        = htmlspecialchars(date('d M Y H:i'), ENT_QUOTES, 'UTF-8');

    $mail->isHTML(true);
    $mail->Subject = "Invoice Paid: {$companyName} — {$invoiceId}";
    $mail->Body    = <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"/></head>
<body style="font-family:Arial,sans-serif;background:#f4f4f4;margin:0;padding:0">
  <div style="max-width:600px;margin:30px auto;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.08)">
    <div style="background:#1a1a2e;padding:24px 28px;display:flex;align-items:center;gap:12px">
      <div style="width:8px;height:36px;background:#f37a20;border-radius:4px"></div>
      <div>
        <div style="color:#fff;font-size:18px;font-weight:700">Invoice Payment Received</div>
        <div style="color:rgba(255,255,255,.6);font-size:12px;margin-top:2px">PowerCabs Corporate Billing</div>
      </div>
    </div>
    <div style="padding:28px">
      <p style="margin:0 0 20px;color:#0f172a;font-size:14px">
        A corporate invoice has been marked as <strong style="color:#16a34a">PAID</strong>.
      </p>
      <table style="width:100%;border-collapse:collapse;margin-bottom:20px">
        <tr style="border-bottom:1px solid #e2e8f0">
          <td style="padding:10px 0;color:#64748b;font-size:13px;width:140px">Company</td>
          <td style="padding:10px 0;font-size:13px;font-weight:600;color:#0f172a">{$safeCompany}</td>
        </tr>
        <tr style="border-bottom:1px solid #e2e8f0">
          <td style="padding:10px 0;color:#64748b;font-size:13px">Invoice No.</td>
          <td style="padding:10px 0;font-size:13px;font-weight:600;color:#f37a20;font-family:monospace">{$safeInvoiceId}</td>
        </tr>
        <tr style="border-bottom:1px solid #e2e8f0">
          <td style="padding:10px 0;color:#64748b;font-size:13px">Amount (excl. VAT)</td>
          <td style="padding:10px 0;font-size:13px;font-weight:600">€{$total}</td>
        </tr>
        <tr style="border-bottom:1px solid #e2e8f0">
          <td style="padding:10px 0;color:#64748b;font-size:13px">VAT 23%</td>
          <td style="padding:10px 0;font-size:13px;font-weight:600">€{$vat}</td>
        </tr>
        <tr style="border-bottom:2px solid #1a1a2e">
          <td style="padding:10px 0;color:#0f172a;font-size:14px;font-weight:700">Total incl. VAT</td>
          <td style="padding:10px 0;font-size:14px;font-weight:700;color:#f37a20">€{$totalVat}</td>
        </tr>
        <tr style="border-bottom:1px solid #e2e8f0">
          <td style="padding:10px 0;color:#64748b;font-size:13px">Paid By</td>
          <td style="padding:10px 0;font-size:13px">{$safePaidBy} &lt;{$safePaidEmail}&gt;</td>
        </tr>
        <tr>
          <td style="padding:10px 0;color:#64748b;font-size:13px">Paid At</td>
          <td style="padding:10px 0;font-size:13px">{$safeNow} (Dublin)</td>
        </tr>
      </table>
      <p style="margin:0;color:#64748b;font-size:12px">
        You can view the full invoice in the PowerCabs Gateway admin panel under Finance &rsaquo; Generated Invoices.
      </p>
    </div>
    <div style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:16px 28px;text-align:center;color:#94a3b8;font-size:11px">
      &copy; PowerCabs Ireland Limited &middot; powercabs.ie
    </div>
  </div>
</body>
</html>
HTML;

    $mail->AltBody = "Invoice {$invoiceId} for {$companyName} has been marked as PAID.\n"
        . "Amount (excl. VAT): €{$total}\nVAT 23%: €{$vat}\nTotal incl. VAT: €{$totalVat}\n"
        . "Paid by: {$paidByName} <{$paidByEmail}>\nAt: {$safeNow}\n";

    $mail->send();
    $emailSent = true;
} catch (Throwable $e) {
    // Email failure is non-fatal — payment is already recorded
    error_log('mark_invoice_paid: email failed: ' . $e->getMessage());
}

echo json_encode([
    'success'    => true,
    'email_sent' => $emailSent,
]);
