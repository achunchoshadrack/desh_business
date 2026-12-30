<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/company_helper.php';
require_once 'includes/sales_payment_schema.php';
require_once 'vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

if (!isset($_SESSION['user_id'])) {
    $return_url = urlencode($_SERVER['REQUEST_URI']);
    header('Location: login.php?return=' . $return_url);
    exit;
}
requireActiveSoftwareLicense($pdo);
ensureSalesPaymentSchema($pdo);

if (!isset($_GET['sale_id']) || !is_numeric($_GET['sale_id'])) {
    http_response_code(400);
    exit('Invalid sale ID.');
}

$is_preview = isset($_GET['preview']) && $_GET['preview'] === '1';
$sale_id = (int) $_GET['sale_id'];

$sale_query = $pdo->prepare("
    SELECT s.*, u.username AS customer_name, p.name AS product_name
    FROM sales s
    JOIN users u ON s.customer_id = u.id
    JOIN products p ON s.product_id = p.id
    WHERE s.id = ?
");
$sale_query->execute([$sale_id]);
$sale = $sale_query->fetch();

if (!$sale) {
    http_response_code(404);
    exit('Sale not found.');
}

$saleOrderId = (int) ($sale['sale_order_id'] ?: $sale['id']);
$items_query = $pdo->prepare("
    SELECT s.*, p.name AS product_name
    FROM sales s
    JOIN products p ON s.product_id = p.id
    WHERE COALESCE(s.sale_order_id, s.id) = ?
    ORDER BY s.id
");
$items_query->execute([$saleOrderId]);
$receiptItems = $items_query->fetchAll();
$saleTotal = 0;
$amountPaid = 0;
$amountOwed = 0;
foreach ($receiptItems as &$receiptItem) {
    $itemTotal = (float) $receiptItem['quantity'] * (float) $receiptItem['sale_price'];
    $itemPaid = (float) ($receiptItem['amount_paid'] ?? 0);
    $itemReceived = (int) ($receiptItem['qty_received'] ?? 0);
    if ($itemReceived === 0 && ($receiptItem['delivery_status'] ?? '') === 'delivered') {
        $itemReceived = (int) $receiptItem['quantity'];
    }
    $receiptItem['quantity_received'] = min(max($itemReceived, 0), (int) $receiptItem['quantity']);
    $saleTotal += $itemTotal;
    $amountPaid += $itemPaid;
    $amountOwed += max(0, $itemTotal + (float) ($receiptItem['debts'] ?? 0) - $itemPaid - (float) ($receiptItem['discount'] ?? 0));
}
unset($receiptItem);

$old_debt_query = $pdo->prepare("
    SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)), 0)
    FROM sales
    WHERE customer_id = ?
    AND (sale_date < ? OR (sale_date = ? AND id < ?))
");
$old_debt_query->execute([
    $sale['customer_id'],
    $sale['sale_date'],
    $sale['sale_date'],
    $saleOrderId
]);
$oldDebt = (float) $old_debt_query->fetchColumn();
$grandTotal = $saleTotal + $oldDebt;

$company = getCompanyInfo($pdo);
$logoSrc = getCompanyLogoDataUri($company);
$escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$receiptNumber = str_pad((string) $saleOrderId, 6, '0', STR_PAD_LEFT);
$customerName = $escape($sale['customer_name']);
$createdByName = $escape($sale['created_by_name'] ?? 'Unknown');
$saleDate = date('d/m/Y', strtotime($sale['sale_date']));

function receiptNumberToWords(int $number): string
{
    $ones = [
        0 => 'Zero', 1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four',
        5 => 'Five', 6 => 'Six', 7 => 'Seven', 8 => 'Eight', 9 => 'Nine',
        10 => 'Ten', 11 => 'Eleven', 12 => 'Twelve', 13 => 'Thirteen',
        14 => 'Fourteen', 15 => 'Fifteen', 16 => 'Sixteen', 17 => 'Seventeen',
        18 => 'Eighteen', 19 => 'Nineteen'
    ];
    $tens = [
        2 => 'Twenty', 3 => 'Thirty', 4 => 'Forty', 5 => 'Fifty',
        6 => 'Sixty', 7 => 'Seventy', 8 => 'Eighty', 9 => 'Ninety'
    ];

    if ($number < 20) {
        return $ones[$number];
    }
    if ($number < 100) {
        return $tens[intdiv($number, 10)] . ($number % 10 ? ' ' . $ones[$number % 10] : '');
    }
    if ($number < 1000) {
        return $ones[intdiv($number, 100)] . ' Hundred'
            . ($number % 100 ? ' ' . receiptNumberToWords($number % 100) : '');
    }

    foreach ([1000000000 => 'Billion', 1000000 => 'Million', 1000 => 'Thousand'] as $value => $unit) {
        if ($number >= $value) {
            return receiptNumberToWords(intdiv($number, $value)) . ' ' . $unit
                . ($number % $value ? ' ' . receiptNumberToWords($number % $value) : '');
        }
    }

    return (string) $number;
}

$totalCents = (int) round($grandTotal * 100);
$amountInWords = receiptNumberToWords(intdiv($totalCents, 100)) . ' XAF';
if ($totalCents % 100 !== 0) {
    $amountInWords .= ' and ' . str_pad((string) ($totalCents % 100), 2, '0', STR_PAD_LEFT) . '/100';
}
$amountInWords .= ' Only';

ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice #<?= $escape($receiptNumber) ?></title>
    <style>
        @page { size: A4 portrait; margin: 4mm; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #18324b;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 8pt;
        }
        .invoice { width: 100%; }
        .invoice-copy {
            padding: 1mm 1.5mm;
            page-break-inside: avoid;
        }
        .invoice-copy.next-page { border-top: 1px dashed #f27b21; }
        .heading {
            position: relative;
            min-height: 27mm;
            padding: 1mm 19mm 2mm;
            text-align: center;
        }
        .logo {
            position: absolute;
            top: 2mm;
            width: 16mm;
            height: 16mm;
            object-fit: contain;
        }
        .logo.left { left: 0; }
        .logo.right { right: 0; }
        .business-name { margin: 0 0 1mm; color: #17324d; font-size: 12pt; font-weight: bold; }
        .title {
            margin: 0 0 3mm;
            color: #17324d;
            font-size: 14pt;
            font-weight: normal;
        }
        .business-description { margin: 0 0 1mm; font-size: 8.5pt; }
        .business-address { margin: 0; font-size: 8pt; font-style: italic; line-height: 1.15; }
        .rule { height: 1.5mm; margin: 1mm 0; background: #f27b21; }
        table { width: 100%; border-collapse: collapse; }
        .metadata td { width: 33.333%; padding: 1mm; vertical-align: middle; }
        .metadata .label { display: block; margin-bottom: .5mm; color: #17324d; font-size: 6.5pt; font-weight: bold; }
        .metadata .value { display: block; padding: 1mm; border: 1px solid #f3c79f; background: #fff7f0; text-align: center; font-size: 8pt; }
        .customer { padding: 1mm 3mm; font-size: 9pt; }
        .customer-name { display: inline-block; min-width: 70%; padding: 0 2mm 1mm; border-bottom: 1px solid #000; text-align: center; }
        .items { margin-top: 1mm; table-layout: fixed; }
        .items th {
            padding: 2mm 1mm;
            border: 1px solid #17324d;
            background: #17324d;
            color: #fff;
            font-size: 6.5pt;
            text-align: left;
        }
        .items td { height: 8mm; padding: 1.5mm 1mm; border: 1px solid #cbd5df; font-size: 7pt; overflow-wrap: anywhere; }
        .items tbody tr { background: #f7f9fb; }
        .items .quantity { width: 14%; }
        .items .received { width: 15%; }
        .items .description { width: 31%; }
        .items .unit-price { width: 20%; }
        .items .total-price { width: 20%; }
        .totals td { padding: 1.5mm; border-bottom: 1px solid #cbd5df; font-size: 10pt; }
        .totals .label { text-align: center; font-weight: bold; }
        .totals .amount { width: 30%; text-align: right; }
        .totals .grand td { padding-top: 2mm; padding-bottom: 2mm; border-top: 2px solid #f27b21; background: #fff1e5; color: #17324d; font-size: 11pt; font-weight: bold; }
        .terms-title { margin: 1.5mm 0; text-align: center; font-size: 8pt; font-weight: bold; font-style: italic; }
        .amount-words { padding: 0 2mm 1mm; font-size: 7.5pt; }
        .amount-words-line { display: inline; border-bottom: 1px solid #000; }
        .terms { margin: 1mm 2mm; text-align: center; font-size: 6.5pt; font-weight: bold; font-style: italic; line-height: 1.2; }
        .signatures { width: 100%; margin-top: 2mm; }
        .signatures td { width: 40%; padding: 0 2mm; text-align: center; font-size: 8pt; font-weight: bold; }
        .signatures td.verified { width: 20%; font-weight: normal; }
        .signature-line { height: 7mm; margin-top: 2mm; border-bottom: 2px solid #17324d; }
        @media screen {
            body { padding: 16px; background: #e8e8e8; }
            .invoice { max-width: 190mm; margin: 0 auto; padding: 4mm; background: #fff; }
            .invoice-copy { min-height: 143mm; }
            .invoice-copy.next-page { margin-top: 4mm; }
        }
        @media print {
            body { padding: 0; }
            .receipt-preview-actions { display: none !important; }
            .invoice { max-width: none; }
            .invoice-copy {
                min-height: 0;
                padding-top: 0;
                padding-bottom: 1mm;
                page-break-inside: avoid;
            }
            .heading { min-height: 23mm; }
            .title { margin-bottom: 2mm; font-size: 12pt; }
            .business-description { margin-bottom: .5mm; font-size: 8pt; }
            .business-address { font-size: 7.5pt; }
            .rule { height: 1mm; margin: .5mm 0; }
            .metadata td { padding: .5mm; }
            .metadata .value { padding: .5mm; font-size: 7.5pt; }
            .customer { padding: .5mm 2mm; font-size: 8pt; }
            .items { margin-top: .5mm; }
            .items th { padding: 1mm; }
            .items td { height: 5mm; padding: .75mm; }
            .totals td { padding: .75mm; font-size: 9pt; }
            .totals .grand td { padding-top: 1mm; padding-bottom: 1mm; font-size: 10pt; }
            .terms-title { margin: 1mm 0; font-size: 7.5pt; }
            .amount-words { padding: 0 1mm .5mm; font-size: 7pt; }
            .terms { margin: .5mm 1mm; font-size: 6pt; line-height: 1.1; }
            .signatures { margin-top: 1mm; }
            .signatures td { font-size: 7.5pt; }
            .signature-line { height: 5mm; margin-top: 1mm; }
            .rule, .items th, .metadata .value, .totals .grand td {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>
<?php for ($copy = 0; $copy < 2; $copy++): ?>
<main class="invoice invoice-copy<?= $copy === 1 ? ' next-page' : '' ?>">
    <header class="heading">
        <img class="logo left" src="<?= $logoSrc ?>" alt="GF logo">
        <img class="logo right" src="<?= $logoSrc ?>" alt="GF logo">
        <p class="business-name">GODS FIRM LTD</p>
        <p class="title">INVOICE/FACTURE</p>
        <p class="business-description">Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials</p>
        <p class="business-address">Located at Meta Quarters (behind crystal hotel)<br>Tel +237 674 290 419 / 652 462 625 / 673 689 292</p>
    </header>
    <div class="rule"></div>
    <table class="metadata">
        <tr>
            <td><span class="label">CREDIT AMOUNT</span><span class="value"><?= number_format($amountOwed, 2) ?></span></td>
            <td><span class="label">CASH AMOUNT</span><span class="value"><?= number_format($amountPaid, 2) ?></span></td>
            <td><span class="label">OLD DEBT</span><span class="value"><?= number_format($oldDebt, 2) ?></span></td>
        </tr>
        <tr>
            <td><span class="label">INVOICE NUMBER</span><span class="value"><?= $escape($receiptNumber) ?></span></td>
            <td colspan="2"><span class="label">PAYMENT DATE</span><span class="value"><?= $escape($saleDate) ?></span></td>
        </tr>
    </table>
    <div class="customer">Name: <span class="customer-name"><?= $customerName ?></span> &nbsp; Created By: <?= $createdByName ?></div>
    <table class="items">
        <thead>
            <tr>
                <th class="quantity">Quantity Ordered</th>
                <th class="received">Quantity Received</th>
                <th class="description">Description</th>
                <th class="unit-price">Unit_Price</th>
                <th class="total-price">Total_Price</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($receiptItems as $item): ?>
            <tr>
                <td><?= (int) $item['quantity'] ?></td>
                <td><?= number_format($item['quantity_received'], 2) ?></td>
                <td><?= $escape($item['product_name']) ?></td>
                <td><?= number_format((float) $item['sale_price'], 2) ?></td>
                <td><?= number_format((float) $item['quantity'] * (float) $item['sale_price'], 2) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <table class="totals">
        <tr>
            <td class="label">TOTAL:</td>
            <td class="amount"><?= number_format($saleTotal, 2) ?></td>
        </tr>
        <tr class="grand">
            <td class="label">GRAND TOTAL:</td>
            <td class="amount"><?= number_format($grandTotal, 2) ?></td>
        </tr>
    </table>
    <p class="terms-title">receive goods in good condition, no refund of money after payment</p>
    <div class="amount-words">Amount In Word: <span class="amount-words-line"><?= $escape($amountInWords) ?></span></div>
    <p class="terms">Goods paid for but not collected on the day of payment have until five days after payment at the warehouse to be collected (Except Stated otherwise), after this, the customer may incur extra charges both for warehouse and pay extra if an increase in cost price. Goods to be returned must be in perfect condition to avoid rejection</p>
    <table class="signatures">
        <tr>
            <td>Sign. Manager<div class="signature-line"></div></td>
            <td class="verified">verified</td>
            <td>Sign. Customer<div class="signature-line"></div></td>
        </tr>
    </table>
</main>
<?php endfor; ?>
    <?php if ($is_preview): ?>
    <div class="receipt-preview-actions" style="position:fixed;top:12px;right:12px;z-index:1000;">
        <button type="button" onclick="window.print()" style="padding:8px 14px;border:0;border-radius:4px;background:#17a2b8;color:#fff;cursor:pointer;">Print Receipt</button>
    </div>
    <?php endif; ?>
</body>
</html>
<?php
$receipt_html = ob_get_clean();

if ($is_preview) {
    echo $receipt_html;
    exit;
}

$options = new Options();
$options->setDefaultMediaType('print');
$options->set('isRemoteEnabled', true);
$options->set('isHtml5ParserEnabled', true);
$options->set('defaultFont', 'DejaVu Sans');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($receipt_html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$filename = 'receipt_sale_' . $saleOrderId . '_' . date('Y-m-d') . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');
echo $dompdf->output();
exit;
