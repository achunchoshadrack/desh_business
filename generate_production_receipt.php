<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
require_once 'includes/company_helper.php';
require_once 'includes/production_schema.php';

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
ensureProductionCreatorColumn($pdo);

if (!isset($_GET['production_id']) || !is_numeric($_GET['production_id'])) {
    die('Invalid production ID');
}

// Check if this is a preview request
$is_preview = isset($_GET['preview']) && $_GET['preview'] == '1';

$production_id = intval($_GET['production_id']);

// Get production details
$production = $pdo->prepare("
    SELECT p.*, pr.name as product_name, pr.price as product_price
    FROM production p
    JOIN products pr ON p.product_id = pr.id
    WHERE p.id = ?
");
$production->execute([$production_id]);
$production = $production->fetch();

if (!$production) {
    die('Production record not found');
}

// Get materials used
$materials_used = $pdo->prepare("
    SELECT pm.quantity_used, p.name as material_name, p.price as material_price
    FROM production_materials pm
    JOIN products p ON pm.material_id = p.id
    WHERE pm.production_id = ?
    ORDER BY p.name
");
$materials_used->execute([$production_id]);
$materials = $materials_used->fetchAll();

// Calculate totals
$total_materials_cost = 0;
foreach ($materials as $material) {
    $total_materials_cost += $material['quantity_used'] * $material['material_price'];
}

$finished_product_value = $production['quantity_produced'] * $production['product_price'];
$profit_margin = $finished_product_value - $total_materials_cost;
$company = getCompanyInfo($pdo);
$companyName = htmlspecialchars($company['company_name'] ?? 'Gods Firm Ltd', ENT_QUOTES, 'UTF-8');
$companyLogo = htmlspecialchars(getCompanyLogoDataUri($company), ENT_QUOTES, 'UTF-8');

// Build materials table rows
$materials_rows = '';
foreach ($materials as $material) {
    $material_total = $material['quantity_used'] * $material['material_price'];
    $materials_rows .= "
                <tr>
                    <td>" . htmlspecialchars($material['material_name']) . "</td>
                    <td>" . $material['quantity_used'] . "</td>
                    <td>" . number_format($material['material_price'], 2) . " XAF</td>
                    <td>" . number_format($material_total, 2) . " XAF</td>
                </tr>";
}

// Generate HTML
$receipt_html = '<!DOCTYPE html>
<html>
<head>
    <title>Production Receipt - #' . str_pad($production['id'], 6, '0', STR_PAD_LEFT) . '</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 0; padding: 20px; background: #f5f5f5; }
        .receipt { max-width: 800px; margin: 0 auto; background: white; padding: 30px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        .header { text-align: center; border-bottom: 2px solid #28a745; padding-bottom: 20px; margin-bottom: 20px; }
        .company-logo { max-height: 64px; max-width: 180px; object-fit: contain; margin-bottom: 8px; }
        .company-name { font-size: 24px; font-weight: bold; color: #28a745; margin-bottom: 5px; }
        .company-info { font-size: 12px; color: #666; }
        .receipt-title { font-size: 18px; font-weight: bold; text-align: center; margin: 20px 0; color: #333; }
        .production-info { display: flex; justify-content: space-between; margin: 20px 0; padding: 15px; background: #f8f9fa; border-radius: 5px; }
        .info-section { flex: 1; }
        .info-section h4 { margin: 0 0 10px 0; color: #28a745; font-size: 14px; }
        .info-item { margin-bottom: 5px; font-size: 12px; }
        .materials-table { width: 100%; border-collapse: collapse; margin: 20px 0; font-size: 14px; }
        .materials-table th { background: #28a745; color: white; padding: 12px; text-align: left; border: 1px solid #ddd; }
        .materials-table td { padding: 10px; border: 1px solid #ddd; }
        .materials-table tbody tr:nth-child(even) { background: #f8f9fa; }
        .summary-section { border-top: 2px solid #28a745; margin-top: 20px; padding-top: 15px; }
        .summary-row { display: flex; justify-content: space-between; font-weight: bold; font-size: 14px; margin-bottom: 8px; }
        .total-row { font-size: 16px; color: #28a745; border-top: 1px solid #ddd; padding-top: 10px; margin-top: 10px; }
        .footer { text-align: center; margin-top: 30px; font-size: 12px; color: #666; border-top: 1px solid #ddd; padding-top: 15px; }
        @media print { body { background: white; padding: 0; } .receipt { box-shadow: none; border: 1px solid #ddd; } .receipt-preview-actions { display: none !important; } }
    </style>
</head>
<body>
    <div class="receipt">
        <div class="header">
            <img class="company-logo" src="' . $companyLogo . '" alt="Company logo">
            <div class="company-name">' . $companyName . '</div>
            <div class="company-info">Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials<br>Located at Meta Quarters (behind crystal hotel)<br>Tel +237 674 290 419 / 652 462 625 / 673 689 292</div>
        </div>

        <div class="receipt-title">PRODUCTION RECEIPT</div>

        <div class="production-info">
            <div class="info-section">
                <h4>Production Information</h4>
                <div class="info-item"><strong>Production ID:</strong> #' . str_pad($production['id'], 6, '0', STR_PAD_LEFT) . '</div>
                <div class="info-item"><strong>Production Date:</strong> ' . date('d/m/Y', strtotime($production['production_date'])) . '</div>
                <div class="info-item"><strong>Recorded:</strong> ' . date('d/m/Y H:i', strtotime($production['production_date'])) . '</div>
                <div class="info-item"><strong>Produced By:</strong> ' . htmlspecialchars($production['created_by_name'] ?? 'Unknown') . '</div>
            </div>
            <div class="info-section">
                <h4>Finished Product</h4>
                <div class="info-item"><strong>Product:</strong> ' . htmlspecialchars($production['product_name']) . '</div>
                <div class="info-item"><strong>Quantity Produced:</strong> ' . $production['quantity_produced'] . ' units</div>
                <div class="info-item"><strong>Unit Value:</strong> ' . number_format($production['product_price'], 2) . ' XAF</div>
            </div>
        </div>

        <h4 style="color: #28a745; margin: 20px 0 10px 0;">Materials Used</h4>
        <table class="materials-table">
            <thead>
                <tr>
                    <th>Material Name</th>
                    <th>Quantity Used</th>
                    <th>Unit Cost</th>
                    <th>Total Cost</th>
                </tr>
            </thead>
            <tbody>' . $materials_rows . '
            </tbody>
        </table>

        <div class="summary-section">
            <div class="summary-row">
                <span>Total Materials Cost:</span>
                <span>' . number_format($total_materials_cost, 2) . ' XAF</span>
            </div>
            <div class="summary-row">
                <span>Finished Product Value:</span>
                <span>' . number_format($finished_product_value, 2) . ' XAF</span>
            </div>
            <div class="summary-row total-row">
                <span>PRODUCTION SUMMARY</span>
                <span>Profit Margin: ' . number_format($profit_margin, 2) . ' XAF</span>
            </div>
        </div>

        <div class="footer">
            Production Record - Quality Assurance Completed<br>
            All materials have been deducted from inventory.
        </div>
    </div>

' . ($is_preview ? '<div class="receipt-preview-actions" style="position:fixed;top:12px;right:12px;z-index:1000;"><button type="button" onclick="window.print()" style="padding:8px 14px;border:0;border-radius:4px;background:#17a2b8;color:#fff;cursor:pointer;">Print Receipt</button></div>' : '') . '
</body>
</html>';

// Check if this is a preview request
if ($is_preview) {
    echo $receipt_html;
    exit;
}

// Generate PDF
$options = new Options();
$options->set('isRemoteEnabled', true);
$options->set('isHtml5ParserEnabled', true);
$options->set('defaultFont', 'Arial');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($receipt_html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$filename = 'production_receipt_' . $production['id'] . '_' . date('Y-m-d') . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

echo $dompdf->output();
exit;
?>