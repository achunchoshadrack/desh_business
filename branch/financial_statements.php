<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db = branch_db();

function branch_table_exists(PDO $db, string $table): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
}

function branch_money(float $amount): string
{
    return number_format($amount, 2) . ' XAF';
}

$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) || $startDate > $endDate) {
    $startDate = date('Y-m-01');
    $endDate = date('Y-m-d');
}
$endDateExclusive = date('Y-m-d', strtotime($endDate . ' +1 day'));

$salesRevenue = 0.0;
$salesOwed = 0.0;
$purchaseCosts = 0.0;
$purchasePaid = 0.0;
$purchaseOwed = 0.0;
$expenses = 0.0;
$inventoryValue = 0.0;
$accountsReceivable = 0.0;

if (branch_table_exists($db, 'sales')) {
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount_paid),0) FROM sales WHERE sale_date >= ? AND sale_date < ?");
    $stmt->execute([$startDate, $endDateExclusive]);
    $salesRevenue = (float) $stmt->fetchColumn();

    $stmt = $db->prepare("SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(amount_paid,0) - COALESCE(discount,0),0)),0) FROM sales WHERE sale_date >= ? AND sale_date < ?");
    $stmt->execute([$startDate, $endDateExclusive]);
    $salesOwed = (float) $stmt->fetchColumn();

    $accountsReceivable = (float) $db->query("SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts,0) - COALESCE(amount_paid,0) - COALESCE(discount,0),0)),0) FROM sales")->fetchColumn();
}
if (branch_table_exists($db, 'purchases')) {
    $stmt = $db->prepare("SELECT COALESCE(SUM(quantity * purchase_price),0), COALESCE(SUM(amount_paid),0), COALESCE(SUM(GREATEST(quantity * purchase_price - COALESCE(amount_paid,0),0)),0) FROM purchases WHERE purchase_date >= ? AND purchase_date < ?");
    $stmt->execute([$startDate, $endDateExclusive]);
    $purchase = $stmt->fetch(PDO::FETCH_NUM);
    $purchaseCosts = (float) ($purchase[0] ?? 0);
    $purchasePaid = (float) ($purchase[1] ?? 0);
    $purchaseOwed = (float) ($purchase[2] ?? 0);
}
if (branch_table_exists($db, 'expenses')) {
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date >= ? AND expense_date < ?");
    $stmt->execute([$startDate, $endDateExclusive]);
    $expenses = (float) $stmt->fetchColumn();
}
if (branch_table_exists($db, 'products')) {
    $inventoryValue = (float) $db->query("SELECT COALESCE(SUM(COALESCE(price,0) * COALESCE(stock_quantity,0)),0) FROM products")->fetchColumn();
}

$grossProfit = $salesRevenue - $purchaseCosts;
$netIncome = $grossProfit - $expenses;

$cumulativeRevenue = branch_table_exists($db, 'sales') ? (float) $db->query("SELECT COALESCE(SUM(amount_paid),0) FROM sales")->fetchColumn() : 0.0;
$cumulativePurchasePaid = branch_table_exists($db, 'purchases') ? (float) $db->query("SELECT COALESCE(SUM(amount_paid),0) FROM purchases")->fetchColumn() : 0.0;
$cumulativeExpenses = branch_table_exists($db, 'expenses') ? (float) $db->query("SELECT COALESCE(SUM(amount),0) FROM expenses")->fetchColumn() : 0.0;
$estimatedCash = $cumulativeRevenue - $cumulativePurchasePaid - $cumulativeExpenses;

$totalAssets = $estimatedCash + $inventoryValue + $accountsReceivable;
$totalPurchasePayables = branch_table_exists($db, 'purchases') ? (float) $db->query("SELECT COALESCE(SUM(GREATEST(quantity * purchase_price - COALESCE(amount_paid,0),0)),0) FROM purchases")->fetchColumn() : 0.0;
$totalLiabilities = $totalPurchasePayables;
$equity = $totalAssets - $totalLiabilities;

$db->exec("CREATE TABLE IF NOT EXISTS financial_reports (
    id INT PRIMARY KEY AUTO_INCREMENT,
    type VARCHAR(50) NOT NULL,
    period VARCHAR(30) NOT NULL,
    data TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_branch_financial_report (type, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$financialReportColumns = $db->query('SHOW COLUMNS FROM financial_reports')->fetchAll(PDO::FETCH_COLUMN);
$financialReportColumnDetails = $db->query('SHOW COLUMNS FROM financial_reports')->fetchAll();
$typeColumn = null;
foreach ($financialReportColumnDetails as $columnDetail) {
    if (($columnDetail['Field'] ?? '') === 'type') {
        $typeColumn = $columnDetail;
        break;
    }
}
if ($typeColumn && stripos((string)$typeColumn['Type'], 'enum') === 0) {
    $db->exec("ALTER TABLE financial_reports MODIFY COLUMN type VARCHAR(50) NOT NULL");
} elseif ($typeColumn) {
    $typeDeclaration = (string)$typeColumn['Type'];
    if (preg_match('/varchar\((\d+)\)/i', $typeDeclaration, $matches) && (int)$matches[1] < 50) {
        $db->exec("ALTER TABLE financial_reports MODIFY COLUMN type VARCHAR(50) NOT NULL");
    }
}
if (!in_array('created_at', $financialReportColumns, true)) {
    $db->exec('ALTER TABLE financial_reports ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP');
}
$timestampColumn = in_array('generated_at', $financialReportColumns, true)
    ? 'generated_at'
    : (in_array('created_at', $db->query('SHOW COLUMNS FROM financial_reports')->fetchAll(PDO::FETCH_COLUMN), true) ? 'created_at' : null);
if (!$timestampColumn) {
    $db->exec('ALTER TABLE financial_reports ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP');
    $timestampColumn = 'created_at';
}
$timestampUpdate = $timestampColumn === 'generated_at'
    ? 'generated_at = CURRENT_TIMESTAMP'
    : 'created_at = CURRENT_TIMESTAMP';
$reportPeriodKey = str_replace('-', '', $startDate) . '-' . str_replace('-', '', $endDate);
$reportData = json_encode([
    'period' => date('M j, Y', strtotime($startDate)) . ' - ' . date('M j, Y', strtotime($endDate)),
    'sales_revenue' => $salesRevenue,
    'purchase_costs' => $purchaseCosts,
    'expenses' => $expenses,
    'net_income' => $netIncome,
    'total_assets' => $totalAssets,
    'total_liabilities' => $totalLiabilities,
    'equity' => $equity
]);
$saveReport = $db->prepare("INSERT INTO financial_reports (type, period, data) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), $timestampUpdate");
foreach (['income_statement', 'cash_flow', 'balance_sheet'] as $reportType) {
    $saveReport->execute([$reportType, $reportPeriodKey, $reportData]);
}
$reportHistory = $db->query("SELECT type, period, $timestampColumn AS generated_at FROM financial_reports ORDER BY $timestampColumn DESC LIMIT 50")->fetchAll();

if (isset($_GET['download']) && in_array($_GET['download'], ['income_statement', 'cash_flow', 'balance_sheet'], true)) {
    require_once __DIR__ . '/../vendor/autoload.php';
    $downloadType = $_GET['download'];
    $title = $downloadType === 'income_statement' ? 'Income Statement' : ($downloadType === 'cash_flow' ? 'Cash Flow Summary' : 'Balance Sheet');
    $rows = [];
    if ($downloadType === 'income_statement') {
        $rows = [
            ['Sales Payments Received', branch_money($salesRevenue)],
            ['Purchase Costs', '(' . branch_money($purchaseCosts) . ')'],
            ['Gross Profit', branch_money($grossProfit)],
            ['Operating Expenses', '(' . branch_money($expenses) . ')'],
            ['Net Income', branch_money($netIncome)],
        ];
    } elseif ($downloadType === 'cash_flow') {
        $rows = [
            ['Sales Cash Received', branch_money($salesRevenue)],
            ['Purchase Cash Paid', '(' . branch_money($purchasePaid) . ')'],
            ['Expenses Paid', '(' . branch_money($expenses) . ')'],
            ['Net Cash Flow for Period', branch_money($salesRevenue - $purchasePaid - $expenses)],
        ];
    } else {
        $rows = [
            ['Estimated Cash', branch_money($estimatedCash)],
            ['Inventory', branch_money($inventoryValue)],
            ['Accounts Receivable', branch_money($accountsReceivable)],
            ['Total Assets', branch_money($totalAssets)],
            ['Purchase Payables', branch_money($totalPurchasePayables)],
            ['Branch Equity', branch_money($equity)],
            ['Total Liabilities & Equity', branch_money($totalLiabilities + $equity)],
        ];
    }
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>body{font-family:DejaVu Sans,sans-serif;color:#17324d}h2{text-align:center;color:#17324d}table{width:100%;border-collapse:collapse;margin-top:20px}td{border:1px solid #ddd;padding:10px}tr:last-child td{background:#fff1e5;border-top:2px solid #f27b21;font-weight:bold}</style></head><body><h2>' . htmlspecialchars($title) . '</h2><p style="text-align:center">Period: ' . htmlspecialchars(date('M j, Y', strtotime($startDate)) . ' - ' . date('M j, Y', strtotime($endDate))) . '</p><table>';
    foreach ($rows as $row) $html .= '<tr><td>' . htmlspecialchars($row[0]) . '</td><td>' . htmlspecialchars($row[1]) . '</td></tr>';
    $html .= '</table></body></html>';
    $options = new Dompdf\Options();
    $options->setDefaultMediaType('print');
    $options->set('isHtml5ParserEnabled', true);
    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="branch_' . $downloadType . '_' . $reportPeriodKey . '.pdf"');
    echo $dompdf->output();
    exit;
}

branch_page_header('Financial Statements');
?>
<h2>Financial Statements</h2>
<p><a href="debts.php" class="btn btn-secondary">View Sales Debts</a></p>
<div class="card">
    <form method="get" style="display:flex;gap:16px;align-items:end;flex-wrap:wrap;">
        <div class="form-group"><label for="start_date">Start Date:</label><input type="date" id="start_date" name="start_date" value="<?php echo branch_h($startDate); ?>" required></div>
        <div class="form-group"><label for="end_date">End Date:</label><input type="date" id="end_date" name="end_date" value="<?php echo branch_h($endDate); ?>" required></div>
        <button type="submit" class="btn btn-primary">Generate Report</button>
    </form>
</div>

<div class="dashboard" style="margin-top:20px;">
    <div class="card">
        <h3>Income Statement - <?php echo branch_h(date('M j, Y', strtotime($startDate)) . ' - ' . date('M j, Y', strtotime($endDate))); ?></h3>
        <div style="margin-bottom:15px;"><button type="button" onclick="previewBranchReport('income')" class="btn btn-secondary" style="margin-right:10px;">Preview</button><a href="?download=income_statement&amp;start_date=<?php echo urlencode($startDate); ?>&amp;end_date=<?php echo urlencode($endDate); ?>" class="btn btn-primary" target="_blank">Download PDF</a></div>
        <table class="table financial-report-table">
            <tbody>
                <tr class="section-row"><td><strong>Revenue Breakdown</strong></td><td></td></tr>
                <tr><td>&nbsp;&nbsp;Sales Payments Received</td><td><?php echo branch_money($salesRevenue); ?></td></tr>
                <tr class="total-row"><td><strong>Total Income Received</strong></td><td><?php echo branch_money($salesRevenue); ?></td></tr>
                <tr><td>Sales Amount Owed (tracked in Debt Management)</td><td><?php echo branch_money($salesOwed); ?></td></tr>
                <tr><td>Purchase Costs</td><td>(<?php echo branch_money($purchaseCosts); ?>)</td></tr>
                <tr class="total-row"><td><strong>Gross Profit</strong></td><td><?php echo branch_money($grossProfit); ?></td></tr>
                <tr><td>Operating Expenses</td><td>(<?php echo branch_money($expenses); ?>)</td></tr>
                <tr class="total-row"><td><strong>Net Income</strong></td><td><?php echo branch_money($netIncome); ?></td></tr>
            </tbody>
        </table>
    </div>
    <div class="card">
        <h3>Cash Flow Summary - <?php echo branch_h(date('M j, Y', strtotime($startDate)) . ' - ' . date('M j, Y', strtotime($endDate))); ?></h3>
        <div style="margin-bottom:15px;"><button type="button" onclick="previewBranchReport('cash')" class="btn btn-secondary" style="margin-right:10px;">Preview</button><a href="?download=cash_flow&amp;start_date=<?php echo urlencode($startDate); ?>&amp;end_date=<?php echo urlencode($endDate); ?>" class="btn btn-primary" target="_blank">Download PDF</a></div>
        <table class="table financial-report-table">
            <tbody>
                <tr class="section-row"><td><strong>Cash Flow</strong></td><td></td></tr>
                <tr><td>Sales Cash Received</td><td><?php echo branch_money($salesRevenue); ?></td></tr>
                <tr><td>Purchase Cash Paid</td><td>(<?php echo branch_money($purchasePaid); ?>)</td></tr>
                <tr><td>Expenses Paid</td><td>(<?php echo branch_money($expenses); ?>)</td></tr>
                <tr class="total-row"><td><strong>Net Cash Flow for Period</strong></td><td><?php echo branch_money($salesRevenue - $purchasePaid - $expenses); ?></td></tr>
            </tbody>
        </table>
    </div>
</div>

<div class="card" style="margin-top:20px;">
    <h3>Balance Sheet - <?php echo branch_h(date('M j, Y', strtotime($startDate)) . ' - ' . date('M j, Y', strtotime($endDate))); ?></h3>
    <div style="margin-bottom:15px;"><button type="button" onclick="previewBranchReport('balance')" class="btn btn-secondary" style="margin-right:10px;">Preview</button><a href="?download=balance_sheet&amp;start_date=<?php echo urlencode($startDate); ?>&amp;end_date=<?php echo urlencode($endDate); ?>" class="btn btn-primary" target="_blank">Download PDF</a></div>
    <p><small>Amounts are calculated from recorded branch data. Estimated cash is cumulative sales receipts less recorded purchase payments and expenses.</small></p>
    <table class="table financial-report-table">
        <tbody>
            <tr class="section-row"><td><strong>Assets</strong></td><td></td></tr>
            <tr><td>&nbsp;&nbsp;Estimated Cash</td><td><?php echo branch_money($estimatedCash); ?></td></tr>
            <tr><td>&nbsp;&nbsp;Inventory</td><td><?php echo branch_money($inventoryValue); ?></td></tr>
            <tr><td>&nbsp;&nbsp;Accounts Receivable</td><td><?php echo branch_money($accountsReceivable); ?></td></tr>
            <tr class="total-row"><td><strong>Total Assets</strong></td><td><?php echo branch_money($totalAssets); ?></td></tr>
            <tr class="section-row"><td><strong>Liabilities &amp; Equity</strong></td><td></td></tr>
            <tr><td>Purchase Payables</td><td><?php echo branch_money($totalPurchasePayables); ?></td></tr>
            <tr><td>Branch Equity</td><td><?php echo branch_money($equity); ?></td></tr>
            <tr class="total-row"><td><strong>Total Liabilities &amp; Equity</strong></td><td><?php echo branch_money($totalLiabilities + $equity); ?></td></tr>
        </tbody>
    </table>
</div>
<div class="card" style="margin-top:20px;">
    <h3>Report History</h3>
    <table class="table">
        <thead><tr><th>Type</th><th>Period</th><th>Generated</th></tr></thead>
        <tbody>
        <?php foreach ($reportHistory as $report): ?>
            <tr><td><?php echo branch_h(ucwords(str_replace('_', ' ', $report['type']))); ?></td><td><?php echo branch_h($report['period']); ?></td><td><?php echo branch_h($report['generated_at']); ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$reportHistory): ?><tr><td colspan="3">No reports generated.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<style>
.financial-report-table .section-row td{color:#fff;background:#17324d;border-color:#17324d}
.financial-report-table .total-row td{color:#17324d;background:#fff1e5;border-top:2px solid #f27b21;font-weight:bold}
@media print{.no-print{display:none!important}.financial-report-table .section-row td{color:#fff!important;background:#17324d!important}.financial-report-table .total-row td{color:#17324d!important;background:#fff1e5!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style>
<script>
function previewBranchReport(type){
 let title='',table='';
 if(type==='income'){title='Income Statement';table=document.querySelectorAll('.financial-report-table')[0].outerHTML;}
 if(type==='cash'){title='Cash Flow Summary';table=document.querySelectorAll('.financial-report-table')[1].outerHTML;}
 if(type==='balance'){title='Balance Sheet';table=document.querySelectorAll('.financial-report-table')[2].outerHTML;}
 const modal=document.createElement('div');modal.className='branch-report-modal';modal.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.8);display:flex;justify-content:center;align-items:center;z-index:10000';
 modal.innerHTML='<div style="background:#fff;padding:30px;border-radius:8px;max-width:800px;width:90%;max-height:80%;overflow-y:auto"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px"><h3 style="margin:0">'+title+'</h3><div><button onclick="window.print()" class="btn btn-primary no-print">Print/Download PDF</button> <button onclick="this.closest(\'.branch-report-modal\').remove()" class="btn btn-secondary no-print">Close</button></div></div><div style="border:1px solid #ddd;padding:20px;background:#f9f9f9">'+table+'</div></div>';
 document.body.appendChild(modal);
}
</script>
<?php branch_page_footer(); ?>
