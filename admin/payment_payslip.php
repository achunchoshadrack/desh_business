<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/company_helper.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);

$paymentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$paymentId || $paymentId < 1) {
    http_response_code(400);
    exit('A valid payment ID is required.');
}

$stmt = $pdo->prepare("
    SELECT p.*, w.name AS worker_name, w.position AS worker_position, w.salary AS worker_salary,
           u.username AS paid_by_name
    FROM payments p
    JOIN workers w ON p.worker_id = w.id
    LEFT JOIN users u ON p.paid_by = u.id
    WHERE p.id = ?
      AND COALESCE(p.description, '') NOT LIKE 'Payment approved%'
      AND COALESCE(p.description, '') NOT LIKE 'Payment for Sale%'
");
$stmt->execute([$paymentId]);
$payment = $stmt->fetch();

if (!$payment) {
    http_response_code(404);
    exit('Salary payment record not found.');
}

$mode = $_GET['mode'] ?? 'download';
$printMode = $mode === 'print';
$workingDays = (int) ($payment['total_working_days'] ?? 0);
$dailySalary = $workingDays > 0 ? (float) $payment['worker_salary'] / $workingDays : 0;
$salaryForDaysWorked = $dailySalary * (int) ($payment['days_worked'] ?? 0);
$company = getCompanyInfo($pdo);
$logoData = getCompanyLogoDataUri($company);

function payslipEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function payslipMoney($value): string
{
    return number_format((float) $value, 2) . ' XAF';
}

$html = '<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Payslip - Payment #' . (int) $payment['id'] . '</title>
    <style>
        @page { margin: 24px; }
        body { font-family: "DejaVu Sans", sans-serif; color: #18324b; font-size: 12px; }
        .payslip { max-width: 760px; margin: 0 auto; border: 1px solid #cbd5df; border-top: 5px solid #f27b21; padding: 24px; }
        .letterhead { display: table; width: 100%; padding-bottom: 14px; border-bottom: 3px solid #f27b21; }
        .letterhead > div { display: table-cell; vertical-align: middle; text-align: center; }
        .letterhead img { width: 65px; height: 65px; object-fit: contain; }
        .business-name { font-size: 20px; font-weight: bold; color: #f27b21; }
        .business-details { font-size: 10px; line-height: 1.5; margin-top: 5px; }
        h1 { color: #17324d; text-align: center; font-size: 20px; margin: 22px 0 16px; }
        .meta { width: 100%; margin-bottom: 18px; background: #f4f7fa; border-left: 3px solid #f27b21; }
        .meta td { padding: 8px; }
        table.details { width: 100%; border-collapse: collapse; }
        .details th, .details td { padding: 9px; border: 1px solid #cbd5df; text-align: left; }
        .details th { background: #17324d; color: #fff; }
        .details tbody tr:nth-child(even) { background: #f4f7fa; }
        .total td { color: #17324d; font-weight: bold; background: #fff1e5; border-top: 2px solid #f27b21; }
        .signature { margin-top: 44px; width: 100%; }
        .signature td { width: 50%; padding-top: 28px; }
        .signature-line { border-top: 1px solid #555; width: 80%; padding-top: 6px; }
        .footer { margin-top: 24px; text-align: center; color: #666; font-size: 10px; }
        @media print {
            body { margin: 0; }
            .receipt-preview-actions { display: none !important; }
            .payslip { border: 0; padding: 0; }
            .details th, .details tbody tr, .total td, .meta {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>
    <main class="payslip">
        <div class="letterhead">
            <img src="' . payslipEscape($logoData) . '" alt="Business logo">
            <div>
                <div class="business-name">GODS FIRM LTD</div>
                <div class="business-details">
                    Salary Payment<br>
                    Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials<br>
                    Located at Meta Quarters (behind crystal hotel)<br>
                    Tel +237 674 290 419 / 652 462 625 / 673 689 292
                </div>
            </div>
            <img src="' . payslipEscape($logoData) . '" alt="Business logo">
        </div>

        <h1>WORKER PAYSLIP</h1>
        <table class="meta">
            <tr>
                <td><strong>Payment Reference:</strong> #' . (int) $payment['id'] . '</td>
                <td><strong>Payment Date:</strong> ' . payslipEscape(date('Y-m-d', strtotime($payment['payment_date']))) . '</td>
            </tr>
            <tr>
                <td><strong>Worker:</strong> ' . payslipEscape($payment['worker_name']) . '</td>
                <td><strong>Position:</strong> ' . payslipEscape($payment['worker_position'] ?? 'N/A') . '</td>
            </tr>
            <tr>
                <td><strong>Payment Month:</strong> ' . payslipEscape($payment['payment_month'] ?? 'N/A') . '</td>
                <td><strong>Paid By:</strong> ' . payslipEscape($payment['paid_by_name'] ?? 'N/A') . '</td>
            </tr>
        </table>

        <table class="details">
            <thead><tr><th>Earnings and deductions</th><th>Amount</th></tr></thead>
            <tbody>
                <tr><td>Basic salary/payment amount</td><td>' . payslipMoney($payment['amount']) . '</td></tr>
                <tr><td>Working days in period</td><td>' . $workingDays . '</td></tr>
                <tr><td>Days worked</td><td>' . (int) ($payment['days_worked'] ?? 0) . '</td></tr>
                <tr><td>Calculated salary for days worked</td><td>' . payslipMoney($salaryForDaysWorked) . '</td></tr>
                <tr><td>Incentives</td><td>' . payslipMoney($payment['incentives'] ?? 0) . '</td></tr>
                <tr><td>Sanctions / fines</td><td>' . payslipMoney($payment['sanctions_fines'] ?? 0) . '</td></tr>
                <tr><td>Debts / advance</td><td>' . payslipMoney($payment['debts_advance'] ?? 0) . '</td></tr>
                <tr class="total"><td>Net payable salary</td><td>' . payslipMoney($payment['net_payable'] ?? $payment['amount']) . '</td></tr>
            </tbody>
        </table>

        <p><strong>Description:</strong> ' . payslipEscape($payment['description'] ?: 'Salary payment') . '</p>
        <table class="signature">
            <tr>
                <td><div class="signature-line">Worker signature</div></td>
                <td style="text-align: right;"><div class="signature-line" style="margin-left: auto;">Authorized signature</div></td>
            </tr>
        </table>
        <div class="footer">This is a computer-generated payslip.</div>
    </main>
' . ($printMode ? '<div class="receipt-preview-actions" style="position:fixed;top:12px;right:12px;z-index:1000;"><button type="button" onclick="window.print()" style="padding:8px 14px;border:0;border-radius:4px;background:#17a2b8;color:#fff;cursor:pointer;">Print Payslip</button></div>' : '') . '
</body>
</html>';

if ($printMode) {
    header('Content-Type: text/html; charset=UTF-8');
    echo $html;
    exit;
}

require_once '../vendor/autoload.php';

$options = new Dompdf\Options();
$options->set('isRemoteEnabled', false);
$options->set('defaultFont', 'DejaVu Sans');
$dompdf = new Dompdf\Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
$dompdf->stream('payslip_payment_' . (int) $payment['id'] . '.pdf', ['Attachment' => true]);
exit;
