<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db = branch_db();
require_once __DIR__ . '/../includes/company_helper.php';
require_once __DIR__ . '/../includes/db_connect.php';

require_once __DIR__ . '/../vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$purchaseId = filter_var($_GET['purchase_id'] ?? null, FILTER_VALIDATE_INT);
if (!$purchaseId || $purchaseId < 1) {
    http_response_code(400);
    exit('Invalid purchase ID.');
}

$selected = $db->prepare("SELECT COALESCE(purchase_order_id, id) AS purchase_number FROM purchases WHERE id = ?");
$selected->execute([$purchaseId]);
$selectedPurchase = $selected->fetch();
if (!$selectedPurchase) {
    http_response_code(404);
    exit('Purchase record not found.');
}
$purchaseNumber = (int) $selectedPurchase['purchase_number'];

$stmt = $db->prepare("
    SELECT pu.*, s.name AS supplier_name, s.contact_info, s.address, pr.name AS product_name
    FROM purchases pu
    LEFT JOIN suppliers s ON s.id = pu.supplier_id
    LEFT JOIN products pr ON pr.id = pu.product_id
    WHERE COALESCE(pu.purchase_order_id, pu.id) = ?
    ORDER BY pu.id
");
$stmt->execute([$purchaseNumber]);
$items = $stmt->fetchAll();
if (!$items) {
    http_response_code(404);
    exit('Purchase record not found.');
}

$escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$first = $items[0];
$totalAmount = 0.0;
$totalPaid = 0.0;
$totalQuantity = 0;
$totalReceived = 0;
foreach ($items as &$item) {
    $itemTotal = round((int) $item['quantity'] * (float) $item['purchase_price'], 2);
    $totalAmount += $itemTotal;
    $totalPaid += (float) $item['amount_paid'];
    $totalQuantity += (int) $item['quantity'];
    $totalReceived += (int) $item['qty_received'];
}
unset($item);
$totalOwed = max(0, $totalAmount - $totalPaid);
$receiptNumber = str_pad((string) $purchaseNumber, 6, '0', STR_PAD_LEFT);
$branchName = $_SESSION['branch_name'] ?? 'Branch';
$company = getCompanyInfo($pdo);
$logoPath = getCompanyLogoPath($company);
$logoFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $logoPath);
$logoSrc = '';
if (is_file($logoFile)) {
    $logoData = base64_encode((string) file_get_contents($logoFile));
    $logoExtension = strtolower(pathinfo($logoFile, PATHINFO_EXTENSION));
    $mime = $logoExtension === 'svg' ? 'image/svg+xml' : 'image/' . ($logoExtension === 'jpg' ? 'jpeg' : $logoExtension);
    $logoSrc = 'data:' . $mime . ';base64,' . $logoData;
}

ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Purchase Receipt #<?php echo $escape($receiptNumber); ?></title>
    <style>
        @page { size:A4 portrait; margin:8mm; }
        * { box-sizing:border-box; }
        body { margin:0; color:#18324b; font-family:"DejaVu Sans",sans-serif; font-size:9pt; }
        .receipt { width:100%; padding:2mm; }
        .heading { position:relative; min-height:38mm; padding:1mm 20mm 2mm; text-align:center; }
        .logo { position:absolute; top:2mm; width:17mm; height:17mm; object-fit:contain; }
        .logo.left { left:0; } .logo.right { right:0; }
        .business-name { margin:0 0 1mm; color:#17324d; font-size:12pt; font-weight:bold; }
        .title { margin:0 0 3mm; color:#17324d; font-size:15pt; }
        .business-description { margin:0 0 1mm; font-size:8.5pt; }
        .business-address { margin:0; font-size:8pt; font-style:italic; line-height:1.3; }
        .rule { height:1.5mm; margin:1mm 0 3mm; background:#f27b21; }
        table { width:100%; border-collapse:collapse; }
        .metadata td { width:50%; padding:1mm; vertical-align:middle; }
        .metadata .label { display:block; margin-bottom:.5mm; color:#17324d; font-size:7pt; font-weight:bold; }
        .metadata .value { display:block; min-height:9mm; padding:2mm; border:1px solid #f3c79f; background:#fff7f0; text-align:center; }
        .supplier { margin:3mm 1mm; padding:2mm 3mm; border-left:1.5mm solid #f27b21; background:#fff7f0; line-height:1.5; }
        .supplier strong { color:#17324d; }
        .section-title { margin:4mm 1mm 2mm; color:#17324d; font-size:9pt; }
        .items th { padding:2.5mm 2mm; border:1px solid #17324d; background:#17324d; color:#fff; font-size:8pt; text-align:left; }
        .items td { height:10mm; padding:1.5mm 1mm; border:1px solid #cbd5df; font-size:7.5pt; }
        .items tbody tr { background:#f7f9fb; }
        .totals { margin-top:3mm; }
        .totals td { padding:2mm; border-bottom:1px solid #cbd5df; font-size:10pt; }
        .totals .label { text-align:right; font-weight:bold; }
        .totals .amount { width:30%; text-align:right; }
        .totals .grand td { padding-top:3mm; padding-bottom:3mm; border-top:2px solid #f27b21; background:#fff1e5; color:#17324d; font-size:12pt; font-weight:bold; }
        .note { margin:4mm 1mm 0; color:#526579; font-size:8pt; text-align:center; }
        .signatures { margin-top:12mm; } .signatures td { width:50%; padding:0 10mm; color:#17324d; font-size:8pt; font-weight:bold; text-align:center; }
        .signature-line { height:12mm; margin-bottom:2mm; border-bottom:1px solid #17324d; }
        .receipt-preview-actions { max-width:190mm; margin:0 auto 12px; text-align:right; }
        .receipt-preview-actions button { border:0; border-radius:4px; padding:8px 14px; background:#17a2b8; color:#fff; cursor:pointer; }
        @media screen { body{padding:20px;background:#e8e8e8}.receipt{max-width:190mm;margin:0 auto;padding:8mm;background:#fff;box-shadow:0 2px 12px rgba(23,50,77,.16)} }
        @media print { body{padding:0;background:#fff}.receipt{padding:0}.receipt-preview-actions{display:none!important} }
    </style>
</head>
<body>
    <?php if (isset($_GET['preview']) && $_GET['preview'] === '1'): ?>
    <div class="receipt-preview-actions"><button type="button" onclick="window.print()">Print Receipt</button></div>
    <?php endif; ?>
<main class="receipt">
    <header class="heading">
        <?php if ($logoSrc !== ''): ?><img class="logo left" src="<?php echo $logoSrc; ?>" alt=""><img class="logo right" src="<?php echo $logoSrc; ?>" alt=""><?php endif; ?>
        <p class="business-name"><?php echo $escape($company['company_name'] ?: 'GODS FIRM LTD'); ?></p>
        <p class="title">PURCHASE RECEIPT</p>
        <p class="business-description"><?php echo $escape($company['slogan'] ?? ''); ?></p>
        <p class="business-address"><?php echo $escape($company['address'] ?? ''); ?><br><?php echo $escape($company['contact_info'] ?? ''); ?></p>
    </header>
    <div class="rule"></div>
    <table class="metadata">
        <tr><td><span class="label">BRANCH</span><span class="value"><?php echo $escape($branchName); ?></span></td><td><span class="label">PURCHASE NUMBER</span><span class="value"><?php echo $escape($receiptNumber); ?></span></td></tr>
        <tr><td><span class="label">PURCHASE DATE</span><span class="value"><?php echo $escape(date('d/m/Y', strtotime($first['purchase_date']))); ?></span></td><td><span class="label">PAYMENT METHOD</span><span class="value"><?php echo $escape(ucfirst($first['payment_method'])); ?></span></td></tr>
    </table>
    <div class="supplier"><strong>SUPPLIER:</strong> <?php echo $escape($first['supplier_name'] ?? ''); ?><br><?php if (!empty($first['contact_info'])): ?><?php echo $escape($first['contact_info']); ?><br><?php endif; ?><?php if (!empty($first['address'])): ?><?php echo $escape($first['address']); ?><?php endif; ?></div>
    <h3 class="section-title">PURCHASE ITEMS</h3>
    <table class="items"><thead><tr><th>Product</th><th>Qty</th><th>Received</th><th>Unit Price</th><th>Total</th></tr></thead><tbody>
    <?php foreach ($items as $item): ?><tr><td><?php echo $escape($item['product_name']); ?></td><td><?php echo (int)$item['quantity']; ?></td><td><?php echo (int)$item['qty_received']; ?></td><td><?php echo number_format((float)$item['purchase_price'],2); ?> XAF</td><td><?php echo number_format((int)$item['quantity']*(float)$item['purchase_price'],2); ?> XAF</td></tr><?php endforeach; ?>
    </tbody></table>
    <table class="totals"><tr><td class="label">TOTAL QUANTITY:</td><td class="amount"><?php echo $totalQuantity; ?></td></tr><tr><td class="label">QUANTITY RECEIVED:</td><td class="amount"><?php echo $totalReceived; ?></td></tr><tr><td class="label">AMOUNT PAID:</td><td class="amount"><?php echo number_format($totalPaid,2); ?> XAF</td></tr><tr><td class="label">AMOUNT OWED:</td><td class="amount"><?php echo number_format($totalOwed,2); ?> XAF</td></tr><tr class="grand"><td class="label">GRAND TOTAL:</td><td class="amount"><?php echo number_format($totalAmount,2); ?> XAF</td></tr></table>
    <p class="note">This is a computer-generated branch purchase receipt.</p>
    <table class="signatures"><tr><td><div class="signature-line"></div>Authorized By</td><td><div class="signature-line"></div>Supplier</td></tr></table>
</main>
</body>
</html>
<?php
$html = ob_get_clean();

if (isset($_GET['preview']) && $_GET['preview'] === '1') {
    echo $html;
    exit;
}

$options = new Options();
$options->setDefaultMediaType('print');
$options->set('isRemoteEnabled', true);
$options->set('isHtml5ParserEnabled', true);
$options->set('defaultFont', 'DejaVu Sans');
$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="branch_purchase_receipt_' . $receiptNumber . '.pdf"');
header('Cache-Control: private, max-age=0, must-revalidate');
echo $dompdf->output();
