<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','sales_agent','cashier']);
$db = branch_db();
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/company_helper.php';
require_once __DIR__ . '/../includes/db_connect.php';
require_once __DIR__ . '/../includes/sales_payment_schema.php';
use Dompdf\Dompdf;
use Dompdf\Options;

ensureSalesPaymentSchema($db);

$saleId = filter_var($_GET['sale_id'] ?? null, FILTER_VALIDATE_INT);
if (!$saleId || $saleId < 1) { http_response_code(400); exit('Invalid sale ID.'); }
$stmt = $db->prepare("SELECT COALESCE(sale_order_id,id) AS order_id FROM sales WHERE COALESCE(sale_order_id,id)=?");
$stmt->execute([$saleId]);
$order = $stmt->fetch();
if (!$order) { http_response_code(404); exit('Sale not found.'); }
$orderId = (int)$order['order_id'];
$stmt = $db->prepare("SELECT s.*,p.name AS product_name,COALESCE(u.username,'Walk-in customer') AS customer_name FROM sales s LEFT JOIN products p ON p.id=s.product_id LEFT JOIN users u ON u.id=s.customer_id WHERE COALESCE(s.sale_order_id,s.id)=? ORDER BY s.id");
$stmt->execute([$orderId]);
$items = $stmt->fetchAll();
if (!$items) { http_response_code(404); exit('Sale not found.'); }
$escape = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$branchName = $_SESSION['branch_name'] ?? 'Branch';
$total = 0.0; $paid = 0.0; $discount = 0.0; $debts = 0.0;
foreach ($items as $item) {
    $total += (int)$item['quantity']*(float)$item['sale_price'];
    $paid += (float)$item['amount_paid'];
    $discount += (float)($item['discount'] ?? 0);
    $debts += (float)($item['debts'] ?? 0);
}
$owed = max(0, $total + $debts - $paid - $discount);
$isPreview = isset($_GET['preview']) && $_GET['preview'] === '1';
$company = getCompanyInfo($pdo);
$logoPath = getCompanyLogoPath($company);
$logoFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $logoPath);
$logoSrc = '';
if (is_file($logoFile)) {
    $logoSrc = 'data:image/' . (strtolower(pathinfo($logoFile, PATHINFO_EXTENSION)) === 'jpg' ? 'jpeg' : strtolower(pathinfo($logoFile, PATHINFO_EXTENSION))) . ';base64,' . base64_encode((string) file_get_contents($logoFile));
}
ob_start();
?>
<!doctype html><html><head><meta charset="utf-8"><title>Sale Receipt #<?php echo str_pad((string)$orderId,6,'0',STR_PAD_LEFT); ?></title>
<style>
@page {size:A4 portrait;margin:4mm}*{box-sizing:border-box}body{margin:0;color:#18324b;font-family:"DejaVu Sans",sans-serif;font-size:8pt}.invoice{width:100%;padding:1mm 1.5mm;page-break-inside:avoid}.invoice-copy.next-page{border-top:1px dashed #f27b21}.heading{position:relative;min-height:27mm;padding:1mm 19mm 2mm;text-align:center}.logo{position:absolute;top:2mm;width:16mm;height:16mm;object-fit:contain}.logo.left{left:0}.logo.right{right:0}.business-name{margin:0 0 1mm;color:#17324d;font-size:12pt;font-weight:bold}.title{margin:0 0 3mm;color:#17324d;font-size:14pt}.business-description{margin:0 0 1mm;font-size:8.5pt}.business-address{margin:0;font-size:8pt;font-style:italic}.rule{height:1.5mm;margin:1mm 0;background:#f27b21}table{width:100%;border-collapse:collapse}.metadata td{width:33.333%;padding:1mm}.metadata .label{display:block;color:#17324d;font-size:6.5pt;font-weight:bold}.metadata .value{display:block;min-height:8mm;padding:2mm;border:1px solid #f3c79f;background:#fff7f0;text-align:center}.customer{margin:2mm 1mm;padding:1.5mm 3mm;border-left:1.5mm solid #f27b21;background:#fff7f0}.items th{padding:2mm;border:1px solid #17324d;background:#17324d;color:#fff;font-size:7pt}.items td{height:9mm;padding:1mm;border:1px solid #cbd5df;font-size:7pt}.totals{margin-top:2mm}.totals td{padding:1.5mm;border-bottom:1px solid #cbd5df;font-size:9pt}.totals .label{text-align:right;font-weight:bold}.totals .amount{width:30%;text-align:right}.totals .grand td{border-top:2px solid #f27b21;background:#fff1e5;color:#17324d;font-size:11pt;font-weight:bold}.terms-title{text-align:center;font-size:7pt}.terms{font-size:6.5pt;text-align:justify}.signatures{margin-top:4mm}.signatures td{text-align:center;width:33.333%}.signature-line{height:8mm;border-bottom:1px solid #17324d}.actions{position:fixed;top:12px;right:12px}.actions button{padding:8px 14px;border:0;border-radius:4px;background:#17a2b8;color:#fff}@media print{.actions{display:none!important}body{margin:0}}
</style></head><body>
<?php if($isPreview): ?><div class="actions"><button type="button" onclick="window.print()">Print Receipt</button></div><?php endif; ?>
<?php for($copy=0;$copy<2;$copy++): ?>
<main class="invoice invoice-copy<?php echo $copy===1?' next-page':''; ?>">
<header class="heading">
<?php if($logoSrc!== ''):?><img class="logo left" src="<?php echo $logoSrc;?>" alt=""><img class="logo right" src="<?php echo $logoSrc;?>" alt=""><?php endif;?>
<p class="business-name"><?php echo $escape($company['company_name']?:'GODS FIRM LTD');?></p><p class="title">INVOICE</p><p class="business-description"><?php echo $escape($company['slogan']??'');?></p><p class="business-address"><?php echo $escape($company['address']??'');?><br><?php echo $escape($company['contact_info']??'');?></p>
</header><div class="rule"></div>
<table class="metadata">
<tr><td><span class="label">CREDIT AMOUNT</span><span class="value"><?php echo number_format($owed,2); ?></span></td><td><span class="label">CASH AMOUNT</span><span class="value"><?php echo number_format($paid,2); ?></span></td><td><span class="label">OLD DEBT</span><span class="value"><?php echo number_format($debts,2); ?></span></td></tr>
<tr><td><span class="label">INVOICE NUMBER</span><span class="value"><?php echo str_pad((string)$orderId,6,'0',STR_PAD_LEFT);?></span></td><td colspan="2"><span class="label">PAYMENT DATE</span><span class="value"><?php echo $escape($items[0]['sale_date']);?></span></td></tr>
</table>
<div class="customer"><strong>CUSTOMER:</strong> <?php echo $escape($items[0]['customer_name']);?> &nbsp; <strong>CREATED BY:</strong> <?php echo $escape($items[0]['created_by_name'] ?? 'Unknown');?> &nbsp; <strong>BRANCH:</strong> <?php echo $escape($branchName);?></div>
<table class="items"><thead><tr><th>Quantity Ordered</th><th>Quantity Received</th><th>Description</th><th>Unit Price</th><th>Total Price</th></tr></thead><tbody>
<?php foreach($items as$item): ?><tr><td><?php echo (int)$item['quantity']; ?></td><td><?php echo number_format((float)($item['qty_received']??0),2); ?></td><td><?php echo $escape($item['product_name']); ?></td><td><?php echo number_format((float)$item['sale_price'],2); ?></td><td><?php echo number_format((int)$item['quantity']*(float)$item['sale_price'],2); ?></td></tr><?php endforeach; ?>
</tbody></table>
<table class="totals"><tr><td class="label">TOTAL:</td><td class="amount"><?php echo number_format($total,2); ?></td></tr><tr class="grand"><td class="label">GRAND TOTAL:</td><td class="amount"><?php echo number_format($total+$debts,2); ?></td></tr></table>
<p class="terms-title">receive goods in good condition, no refund of money after payment</p>
<p class="terms">Goods paid for but not collected on the day of payment have until five days after payment at the warehouse to be collected (Except Stated otherwise), after this, the customer may incur extra charges both for warehouse and pay extra if an increase in cost price. Goods to be returned must be in perfect condition to avoid rejection</p>
<table class="signatures"><tr><td>Sign. Manager<div class="signature-line"></div></td><td>verified</td><td>Sign. Customer<div class="signature-line"></div></td></tr></table>
</main>
<?php endfor; ?>
</body></html>
<?php
$html=ob_get_clean();
if($isPreview){echo$html;exit;}
$options=new Options();$options->setDefaultMediaType('print');$options->set('isHtml5ParserEnabled',true);$options->set('defaultFont','DejaVu Sans');
$dompdf=new Dompdf($options);$dompdf->loadHtml($html);$dompdf->setPaper('A4','portrait');$dompdf->render();
header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="branch_sale_receipt_' . str_pad((string)$orderId,6,'0',STR_PAD_LEFT) . '.pdf"');echo$dompdf->output();
