<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/company_helper.php';

// Include Dompdf autoloader
require_once 'vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    $return_url = urlencode($_SERVER['REQUEST_URI']);
    header('Location: login.php?return=' . $return_url);
    exit;
}
requireActiveSoftwareLicense($pdo);

$purchaseOrderColumn = $pdo->query("
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'purchases'
      AND COLUMN_NAME = 'purchase_order_id'
")->fetchColumn();
if (!(int) $purchaseOrderColumn) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN purchase_order_id INT NULL AFTER id');
}

$purchaseColumns = $pdo->query('SHOW COLUMNS FROM purchases')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('qty_received', $purchaseColumns, true)) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN qty_received INT NOT NULL DEFAULT 0');
    $pdo->exec('UPDATE purchases SET qty_received = quantity');
}
if (!in_array('amount_paid', $purchaseColumns, true)) {
    $pdo->exec('ALTER TABLE purchases ADD COLUMN amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00');
}

if (!isset($_GET['purchase_id']) || !is_numeric($_GET['purchase_id'])) {
    die('Invalid purchase ID');
}

// Check if this is a preview request
$is_preview = isset($_GET['preview']) && $_GET['preview'] == '1';

$purchase_id = intval($_GET['purchase_id']);

// Resolve any selected line to its order, then load every product in that order.
$purchase = $pdo->prepare("
    SELECT p.*, COALESCE(p.purchase_order_id, p.id) AS purchase_number,
           s.name AS supplier_name, s.contact_info, s.address
    FROM purchases p
    JOIN suppliers s ON p.supplier_id = s.id
    WHERE p.id = ?
");
$purchase->execute([$purchase_id]);
$purchase = $purchase->fetch();

if (!$purchase) {
    die('Purchase record not found');
}

$purchaseOrderId = (int) $purchase['purchase_number'];
$purchaseItemsQuery = $pdo->prepare("
    SELECT p.quantity, p.qty_received, p.amount_paid, p.purchase_price, pr.name AS product_name
    FROM purchases p
    JOIN products pr ON p.product_id = pr.id
    WHERE COALESCE(p.purchase_order_id, p.id) = ?
    ORDER BY p.id
");
$purchaseItemsQuery->execute([$purchaseOrderId]);
$purchaseItems = $purchaseItemsQuery->fetchAll();

$totalAmount = 0;
$totalQuantity = 0;
$totalReceived = 0;
$totalNotReceived = 0;
$totalPaid = 0;
$totalOwed = 0;
foreach ($purchaseItems as &$purchaseItem) {
    $quantity = (int) $purchaseItem['quantity'];
    $quantityReceived = (int) $purchaseItem['qty_received'];
    $rowTotal = round($quantity * (float) $purchaseItem['purchase_price'], 2);
    $amountPaid = (float) $purchaseItem['amount_paid'];
    $purchaseItem['qty_not_received'] = max($quantity - $quantityReceived, 0);
    $purchaseItem['amount_owed'] = max(round($rowTotal - $amountPaid, 2), 0);
    $totalAmount += $rowTotal;
    $totalQuantity += $quantity;
    $totalReceived += $quantityReceived;
    $totalNotReceived += $purchaseItem['qty_not_received'];
    $totalPaid += $amountPaid;
    $totalOwed += $purchaseItem['amount_owed'];
}
unset($purchaseItem);
$escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$receiptNumber = str_pad((string) $purchaseOrderId, 6, '0', STR_PAD_LEFT);
$purchaseDate = date('d/m/Y', strtotime($purchase['purchase_date']));
$supplierName = $escape($purchase['supplier_name']);
$supplierContact = trim((string) ($purchase['contact_info'] ?? ''));
$supplierAddress = trim((string) ($purchase['address'] ?? ''));

$company = getCompanyInfo($pdo);
$logoSrc = getCompanyLogoDataUri($company);

ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Purchase Receipt #<?= $escape($receiptNumber) ?></title>
    <style>
        @page { size: A4 portrait; margin: 8mm; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #18324b;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 9pt;
        }
        .receipt {
            width: 100%;
            padding: 2mm;
            page-break-inside: avoid;
        }
        .heading {
            position: relative;
            min-height: 38mm;
            padding: 1mm 20mm 2mm;
            text-align: center;
        }
        .logo {
            position: absolute;
            top: 2mm;
            width: 17mm;
            height: 17mm;
            object-fit: contain;
        }
        .logo.left { left: 0; }
        .logo.right { right: 0; }
        .business-name { margin: 0 0 1mm; color: #17324d; font-size: 12pt; font-weight: bold; }
        .title {
            margin: 0 0 3mm;
            color: #17324d;
            font-size: 15pt;
            font-weight: normal;
        }
        .business-description { margin: 0 0 1mm; font-size: 8.5pt; }
        .business-address { margin: 0; font-size: 8pt; font-style: italic; line-height: 1.3; }
        .rule { height: 1.5mm; margin: 1mm 0 3mm; background: #f27b21; }
        table { width: 100%; border-collapse: collapse; }
        .metadata td { width: 50%; padding: 1mm; vertical-align: middle; }
        .metadata .label {
            display: block;
            margin-bottom: .5mm;
            color: #17324d;
            font-size: 7pt;
            font-weight: bold;
        }
        .metadata .value {
            display: block;
            min-height: 9mm;
            padding: 2mm;
            border: 1px solid #f3c79f;
            background: #fff7f0;
            text-align: center;
            overflow-wrap: anywhere;
        }
        .supplier {
            margin: 3mm 1mm;
            padding: 2mm 3mm;
            border-left: 1.5mm solid #f27b21;
            background: #fff7f0;
            line-height: 1.5;
        }
        .supplier strong { color: #17324d; }
        .section-title {
            margin: 4mm 1mm 2mm;
            color: #17324d;
            font-size: 9pt;
        }
        .items { table-layout: fixed; }
        .items th {
            padding: 2.5mm 2mm;
            border: 1px solid #17324d;
            background: #17324d;
            color: #fff;
            font-size: 8pt;
            text-align: left;
        }
        .items td {
            height: 10mm;
            padding: 1.5mm 1mm;
            border: 1px solid #cbd5df;
            font-size: 7.5pt;
            overflow-wrap: anywhere;
        }
        .items tbody tr { background: #f7f9fb; }
        .items .quantity { width: 7%; }
        .items .qty-received { width: 9%; }
        .items .qty-not-received { width: 10%; }
        .items .description { width: 22%; text-align: left; }
        .items .unit-price { width: 12%; }
        .items .total-price { width: 14%; }
        .items .amount-paid { width: 13%; }
        .items .amount-owed { width: 13%; }
        .totals { margin-top: 3mm; }
        .totals td {
            padding: 2mm;
            border-bottom: 1px solid #cbd5df;
            font-size: 10pt;
        }
        .totals .label { text-align: right; font-weight: bold; }
        .totals .amount { width: 30%; text-align: right; }
        .totals .grand td {
            padding-top: 3mm;
            padding-bottom: 3mm;
            border-top: 2px solid #f27b21;
            background: #fff1e5;
            color: #17324d;
            font-size: 12pt;
            font-weight: bold;
        }
        .note {
            margin: 4mm 1mm 0;
            color: #526579;
            font-size: 8pt;
            text-align: center;
        }
        .signatures { margin-top: 12mm; }
        .signatures td {
            width: 50%;
            padding: 0 10mm;
            color: #17324d;
            font-size: 8pt;
            font-weight: bold;
            text-align: center;
        }
        .signature-line { height: 12mm; margin-bottom: 2mm; border-bottom: 1px solid #17324d; }
        .rule, .metadata .value, .items th, .totals .grand td {
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        @media screen {
            body { padding: 20px; background: #e8e8e8; }
            .receipt {
                max-width: 190mm;
                min-height: 260mm;
                margin: 0 auto;
                padding: 8mm;
                background: #fff;
                box-shadow: 0 2px 12px rgba(23, 50, 77, .16);
            }
        }
        @media print {
            body { padding: 0; }
            .receipt { padding: 0; }
            .receipt-preview-actions { display: none; }
        }
        .receipt-preview-actions {
            max-width: 190mm;
            margin: 0 auto 12px;
            text-align: right;
        }
        .receipt-preview-actions button {
            border: 0;
            border-radius: 4px;
            padding: 8px 14px;
            background: #17a2b8;
            color: #fff;
            cursor: pointer;
        }
    </style>
</head>
<body>
<?php if ($is_preview): ?>
<div class="receipt-preview-actions">
    <button type="button" onclick="window.print()">Print Receipt</button>
</div>
<?php endif; ?>
<main class="receipt">
    <header class="heading">
        <?php if ($logoSrc !== ''): ?>
            <img class="logo left" src="<?= $logoSrc ?>" alt="Company logo">
            <img class="logo right" src="<?= $logoSrc ?>" alt="Company logo">
        <?php endif; ?>
        <p class="business-name">GODS FIRM LTD</p>
        <p class="title">PURCHASE RECEIPT</p>
        <p class="business-description">Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials</p>
        <p class="business-address">Located at Meta Quarters (behind crystal hotel)<br>Tel +237 674 290 419 / 652 462 625 / 673 689 292</p>
    </header>
    <div class="rule"></div>
    <table class="metadata">
        <tr>
            <td><span class="label">PURCHASE RECEIPT NUMBER</span><span class="value">#<?= $escape($receiptNumber) ?></span></td>
            <td><span class="label">PURCHASE DATE</span><span class="value"><?= $escape($purchaseDate) ?></span></td>
        </tr>
        <tr>
            <td><span class="label">SUPPLIER</span><span class="value"><?= $supplierName ?></span></td>
            <td><span class="label">TOTAL QUANTITY</span><span class="value"><?= $totalQuantity ?> units</span></td>
        </tr>
    </table>
    <?php if ($supplierContact !== '' || $supplierAddress !== ''): ?>
        <div class="supplier">
            <?php if ($supplierContact !== ''): ?><div><strong>Supplier Contact:</strong> <?= $escape($supplierContact) ?></div><?php endif; ?>
            <?php if ($supplierAddress !== ''): ?><div><strong>Supplier Address:</strong> <?= nl2br($escape($supplierAddress)) ?></div><?php endif; ?>
        </div>
    <?php endif; ?>
    <h2 class="section-title">Purchased Items</h2>
    <table class="items">
        <thead>
            <tr>
                <th class="quantity">Quantity</th>
                <th class="qty-received">Qty Received</th>
                <th class="qty-not-received">Qty not Received</th>
                <th class="description">Description</th>
                <th class="unit-price">Unit Price (XAF)</th>
                <th class="total-price">Total Price (XAF)</th>
                <th class="amount-paid">Amount Paid (XAF)</th>
                <th class="amount-owed">Amount Owed (XAF)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($purchaseItems as $purchaseItem): ?>
            <tr>
                <td><?= (int) $purchaseItem['quantity'] ?></td>
                <td><?= (int) $purchaseItem['qty_received'] ?></td>
                <td><?= (int) $purchaseItem['qty_not_received'] ?></td>
                <td><?= $escape($purchaseItem['product_name']) ?></td>
                <td><?= number_format((float) $purchaseItem['purchase_price'], 2) ?></td>
                <td><?= number_format((float) $purchaseItem['quantity'] * (float) $purchaseItem['purchase_price'], 2) ?></td>
                <td><?= number_format((float) $purchaseItem['amount_paid'], 2) ?></td>
                <td><?= number_format((float) $purchaseItem['amount_owed'], 2) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <table class="totals">
        <tr class="grand">
            <td class="label">TOTAL PURCHASE AMOUNT</td>
            <td class="amount"><?= number_format($totalAmount, 2) ?> XAF</td>
        </tr>
        <tr>
            <td class="label">TOTAL AMOUNT PAID</td>
            <td class="amount"><?= number_format($totalPaid, 2) ?> XAF</td>
        </tr>
        <tr>
            <td class="label">TOTAL AMOUNT OWED</td>
            <td class="amount"><?= number_format($totalOwed, 2) ?> XAF</td>
        </tr>
        <tr>
            <td class="label">TOTAL QTY RECEIVED</td>
            <td class="amount"><?= $totalReceived ?> units</td>
        </tr>
        <tr>
            <td class="label">TOTAL QTY NOT RECEIVED</td>
            <td class="amount"><?= $totalNotReceived ?> units</td>
        </tr>
    </table>
    <p class="note">This is a computer-generated purchase receipt. Only the received quantity has been added to inventory.</p>
    <table class="signatures">
        <tr>
            <td><div class="signature-line"></div>Authorized By</td>
            <td><div class="signature-line"></div>Supplier</td>
        </tr>
    </table>
</main>
</body>
</html>
<?php
$receipt_html = ob_get_clean();

// Check if this is a preview request
if ($is_preview) {
    echo $receipt_html;
    exit;
}

// Generate PDF
$options = new Options();
$options->setDefaultMediaType('print');
$options->set('isRemoteEnabled', true);
$options->set('isHtml5ParserEnabled', true);
$options->set('defaultFont', 'DejaVu Sans');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($receipt_html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$filename = 'purchase_receipt_' . $purchaseOrderId . '_' . date('Y-m-d') . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

echo $dompdf->output();
exit;
?>