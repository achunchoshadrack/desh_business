<?php
require_once 'includes/auth.php';
requireRole('production_sales_delivery_manager');
require_once 'includes/db_connect.php';
require_once 'includes/company_helper.php';
require_once 'vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

if (!isset($_GET['sale_id']) || !is_numeric($_GET['sale_id'])) {
    http_response_code(400);
    exit('Invalid sale ID.');
}

$orderId = (int) $_GET['sale_id'];
$stmt = $pdo->prepare("
    SELECT s.*, u.username AS customer_name, u.full_name, u.phone, u.address, p.name AS product_name
    FROM sales s
    JOIN users u ON s.customer_id = u.id
    JOIN products p ON s.product_id = p.id
    WHERE COALESCE(s.sale_order_id, s.id) = ?
    ORDER BY s.id
");
$stmt->execute([$orderId]);
$items = $stmt->fetchAll();
if (!$items) {
    http_response_code(404);
    exit('Sale not found.');
}

$customer = $items[0];
$company = getCompanyInfo($pdo);
$logoSrc = getCompanyLogoDataUri($company);
$escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$isPreview = isset($_GET['preview']) && $_GET['preview'] === '1';
$receiptNumber = str_pad((string) $orderId, 6, '0', STR_PAD_LEFT);
$statusLabels = ['loading' => 'Loading', 'on_road' => 'On Road', 'delivered' => 'Delivered'];
$deliveryStatus = $statusLabels[$customer['delivery_status'] ?? 'loading'] ?? 'Loading';

ob_start();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<title>Delivery Note <?= $escape($receiptNumber) ?></title>
<style>
@page { size:A4 portrait; margin:10mm; }
* { box-sizing:border-box; }
body { margin:0; color:#18324b; font-family:"DejaVu Sans",sans-serif; font-size:10pt; }
.document { border:1px solid #d7dde3; padding:10mm; min-height:277mm; background:#fff; }
.heading { position:relative; min-height:32mm; text-align:center; border-bottom:4px solid #f27b21; }
.logo { position:absolute; top:0; width:22mm; height:22mm; object-fit:contain; }
.logo.left { left:0; }.logo.right { right:0; }
.business-name { margin:0; font-size:16pt; }
.title { margin:3mm 0 1mm; font-size:14pt; }
.meta { width:100%; border-collapse:collapse; margin-top:5mm; }
.meta td { width:33.33%; padding:2mm; text-align:center; }
.meta .box { display:block; border:1px solid #f3c79f; background:#fff7f0; padding:2mm; }
.customer { margin:5mm 0; padding:3mm; background:#f7f9fb; border-left:4px solid #17324d; }
.customer div { margin:1mm 0; }
table.items { width:100%; border-collapse:collapse; margin-top:5mm; }
.items th { background:#17324d; color:#fff; padding:2mm; text-align:left; }
.items td { border:1px solid #cbd5df; padding:3mm 2mm; }
.status { margin-top:5mm; padding:3mm; background:#fff7f0; border:1px solid #f3c79f; font-weight:bold; }
.signatures { width:100%; margin-top:18mm; border-collapse:collapse; }
.signatures td { width:50%; text-align:center; padding:4mm; }
.signature-line { border-bottom:2px solid #17324d; height:12mm; }
@media screen { body { padding:20px; background:#e8e8e8; } .document { max-width:190mm; margin:auto; } }
@media print { body { background:#fff; } .receipt-preview-actions { display:none !important; } }
</style>
</head>
<body>
<main class="document">
    <header class="heading">
        <?php if ($logoSrc): ?><img class="logo left" src="<?= $escape($logoSrc) ?>" alt="Logo"><img class="logo right" src="<?= $escape($logoSrc) ?>" alt="Logo"><?php endif; ?>
        <p class="business-name"><?= $escape($company['company_name'] ?: 'Gods Firm Ltd') ?></p>
        <p class="title">DELIVERY NOTE / BORDEREAU</p>
    </header>
    <table class="meta">
        <tr><td><small>DOCUMENT NO.</small><span class="box"><?= $escape($receiptNumber) ?></span></td>
            <td><small>DATE</small><span class="box"><?= $escape(date('d/m/Y', strtotime($customer['sale_date']))) ?></span></td>
            <td><small>DELIVERY STATUS</small><span class="box"><?= $escape($deliveryStatus) ?></span></td></tr>
    </table>
    <section class="customer">
        <strong>Customer Information</strong>
        <div><strong>Name:</strong> <?= $escape($customer['full_name'] ?: $customer['customer_name']) ?></div>
        <div><strong>Phone:</strong> <?= $escape($customer['phone'] ?: '') ?></div>
        <div><strong>Address:</strong> <?= $escape($customer['address'] ?: '') ?></div>
    </section>
    <table class="items">
        <thead><tr><th style="width:15%">Quantity</th><th>Order Details</th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <tr><td><?= (int) $item['quantity'] ?></td><td><?= $escape($item['product_name']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="status">Delivery status: <?= $escape($deliveryStatus) ?></div>
    <table class="signatures">
        <tr><td>Customer Signature<div class="signature-line"></div></td><td>Delivery Signature<div class="signature-line"></div></td></tr>
    </table>
</main>
<?php if ($isPreview): ?>
<div class="receipt-preview-actions" style="position:fixed;top:12px;right:12px;z-index:1000;"><button type="button" onclick="window.print()" style="padding:8px 14px;border:0;border-radius:4px;background:#17a2b8;color:#fff;cursor:pointer;">Print Document</button></div>
<?php endif; ?>
</body>
</html>
<?php
$html = ob_get_clean();
if ($isPreview) {
    echo $html;
    exit;
}

$options = new Options();
$options->set('isRemoteEnabled', true);
$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
$dompdf->stream('delivery-note-' . $receiptNumber . '.pdf', ['Attachment' => true]);
