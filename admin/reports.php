<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);
require_once '../includes/assets_schema.php';
ensureAssetsSchema($pdo);
require_once '../includes/company_helper.php';
$company = getCompanyInfo($pdo);

function isValidReportDate(string $date): bool
{
    $parsedDate = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsedDate && $parsedDate->format('Y-m-d') === $date;
}

$periodError = '';
$startDate = isset($_GET['start_date']) && is_string($_GET['start_date']) ? $_GET['start_date'] : '';
$endDate = isset($_GET['end_date']) && is_string($_GET['end_date']) ? $_GET['end_date'] : '';
$legacyPeriod = isset($_GET['period']) && is_string($_GET['period']) ? $_GET['period'] : '';

if (isValidReportDate($startDate) && isValidReportDate($endDate) && $startDate <= $endDate) {
    // Keep the requested inclusive date range.
} elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $legacyPeriod)) {
    $periodStart = new DateTime($legacyPeriod . '-01');
    $startDate = $periodStart->format('Y-m-d');
    $endDate = $periodStart->format('Y-m-t');
} else {
    $startDate = date('Y-m-01');
    $endDate = date('Y-m-t');
    if ($legacyPeriod !== '' || isset($_GET['start_date']) || isset($_GET['end_date'])) {
        $periodError = 'Enter a valid start and end date; the end date must not be before the start date.';
    }
}
$endDateExclusive = date('Y-m-d', strtotime($endDate . ' +1 day'));
$periodName = date('M j, Y', strtotime($startDate)) . ' - ' . date('M j, Y', strtotime($endDate));
$reportPeriodKey = str_replace('-', '', $startDate) . '-' . str_replace('-', '', $endDate);

$pdo->exec("
    CREATE TABLE IF NOT EXISTS financial_year_opening_balances (
        fiscal_year INT PRIMARY KEY,
        opening_balance DECIMAL(15, 2) NOT NULL DEFAULT 0,
        imported_from_year INT NOT NULL,
        imported_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8
");

function getNetIncomeBetween(PDO $pdo, string $startDate, string $endDate): float
{
    $stmt = $pdo->prepare("
        SELECT
            (SELECT COALESCE(SUM(amount_paid), 0)
                FROM sales WHERE sale_date >= ? AND sale_date < ?)
            - (SELECT COALESCE(SUM(quantity * purchase_price), 0)
                FROM purchases WHERE purchase_date >= ? AND purchase_date < ?)
            - (SELECT COALESCE(SUM(amount), 0)
                FROM payments
                WHERE payment_date >= ? AND payment_date < ?
                  AND (description IS NULL OR description NOT LIKE 'Payment approved%'))
            - (SELECT COALESCE(SUM(amount), 0)
                FROM expenses WHERE expense_date >= ? AND expense_date < ?)
            AS net_income
    ");
    $stmt->execute([
        $startDate, $endDate,
        $startDate, $endDate,
        $startDate, $endDate,
        $startDate, $endDate
    ]);

    return (float) $stmt->fetchColumn();
}

$selectedYear = (int) date('Y', strtotime($endDate));
$importMessage = '';
$importError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_previous_year_balance'])) {
    $postedStartDate = isset($_POST['start_date']) && is_string($_POST['start_date']) ? $_POST['start_date'] : '';
    $postedEndDate = isset($_POST['end_date']) && is_string($_POST['end_date']) ? $_POST['end_date'] : '';
    if (!isValidReportDate($postedStartDate) || !isValidReportDate($postedEndDate) || $postedStartDate > $postedEndDate) {
        $importError = 'Select a valid report period before importing a balance.';
    } else {
        $startDate = $postedStartDate;
        $endDate = $postedEndDate;
        $endDateExclusive = date('Y-m-d', strtotime($endDate . ' +1 day'));
        $periodName = date('M j, Y', strtotime($startDate)) . ' - ' . date('M j, Y', strtotime($endDate));
        $reportPeriodKey = str_replace('-', '', $startDate) . '-' . str_replace('-', '', $endDate);
        $selectedYear = (int) date('Y', strtotime($endDate));
        $previousYear = $selectedYear - 1;
        $previousOpeningQuery = $pdo->prepare("
            SELECT opening_balance FROM financial_year_opening_balances WHERE fiscal_year = ?
        ");
        $previousOpeningQuery->execute([$previousYear]);
        $previousOpeningBalance = (float) ($previousOpeningQuery->fetchColumn() ?: 0);
        $previousYearNetIncome = getNetIncomeBetween(
            $pdo,
            $previousYear . '-01-01',
            $selectedYear . '-01-01'
        );
        $closingBalance = $previousOpeningBalance + $previousYearNetIncome;

        $saveOpeningBalance = $pdo->prepare("
            INSERT INTO financial_year_opening_balances
                (fiscal_year, opening_balance, imported_from_year)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE
                opening_balance = VALUES(opening_balance),
                imported_from_year = VALUES(imported_from_year)
        ");
        $saveOpeningBalance->execute([$selectedYear, $closingBalance, $previousYear]);
        $importMessage = number_format($closingBalance, 2) . ' XAF from ' . $previousYear
            . ' imported as the opening balance for ' . $selectedYear . '.';
    }
}

$openingBalanceQuery = $pdo->prepare("
    SELECT opening_balance FROM financial_year_opening_balances WHERE fiscal_year = ?
");
$openingBalanceQuery->execute([$selectedYear]);
$openingBalance = (float) ($openingBalanceQuery->fetchColumn() ?: 0);
$yearToDateNetIncome = getNetIncomeBetween(
    $pdo,
    $selectedYear . '-01-01',
    $endDateExclusive
);
$netBalance = $openingBalance + $yearToDateNetIncome;

// Include Dompdf for PDF generation (after period is defined)
require_once '../vendor/autoload.php';
use Dompdf\Dompdf;
use Dompdf\Options;

$letterheadLogo = getCompanyLogoDataUri($company);
$reportTitleHtml = (isset($_GET['download']) && $_GET['download'] === 'balance_sheet') ? 'BALANCE SHEET' : 'INCOME STATEMENT';
$letterheadHtml = "
    <div class='letterhead'>
        <img src='" . htmlspecialchars($letterheadLogo, ENT_QUOTES, 'UTF-8') . "' alt='GF logo'>
        <div>
            <div style='font-weight:bold;font-size:20px;margin-bottom:4px;'>GODS FIRM LTD</div>
            <div class='letterhead-title'>" . $reportTitleHtml . "</div>
            <div class='letterhead-description'>Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials</div>
            <div class='letterhead-details'>Located at Meta Quarters (behind crystal hotel)<br>Tel +237 674 290 419 / 652 462 625 / 673 689 292</div>
        </div>
        <img src='" . htmlspecialchars($letterheadLogo, ENT_QUOTES, 'UTF-8') . "' alt='GF logo'>
    </div>
";

// Handle PDF download
if (isset($_GET['download'])) {
    if (!is_string($_GET['download']) ||
        !in_array($_GET['download'], ['income_statement', 'balance_sheet'], true)) {
        http_response_code(400);
        exit('Invalid report type.');
    }

    $reportType = $_GET['download'];
    $reportTitleHtml = ($reportType === 'balance_sheet') ? 'BALANCE SHEET' : 'INCOME STATEMENT';
    $grossProfit = 0.0;
    $operatingIncome = 0.0;
    $netIncome = 0.0;
    $totalLiabilities = 0.0;
    $equity = 0.0;
    $html = null;

    // Calculate report data (same logic as below)
    if ($reportType === 'income_statement') {
        $directSalesRevenue = $pdo->prepare("
            SELECT COALESCE(SUM(amount_paid), 0) as revenue
            FROM sales
            WHERE sale_date >= ? AND sale_date < ?
        ");
        $directSalesRevenue->execute([$startDate, $endDateExclusive]);
        $directSalesRevenue = $directSalesRevenue->fetch()['revenue'] ?? 0;

        $salesRevenue = $directSalesRevenue;

        $salesDebt = $pdo->prepare("
            SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)), 0) as total_debt
            FROM sales
            WHERE sale_date >= ? AND sale_date < ?
        ");
        $salesDebt->execute([$startDate, $endDateExclusive]);
        $salesDebt = $salesDebt->fetch()['total_debt'] ?? 0;

        $purchaseCosts = $pdo->prepare("
            SELECT SUM(quantity * purchase_price) as costs
            FROM purchases
            WHERE purchase_date >= ? AND purchase_date < ?
        ");
        $purchaseCosts->execute([$startDate, $endDateExclusive]);
        $purchaseCosts = $purchaseCosts->fetch()['costs'] ?? 0;

        $workerPayments = $pdo->prepare("
            SELECT SUM(amount) as payments
            FROM payments
            WHERE payment_date >= ? AND payment_date < ?
            AND (description IS NULL OR description NOT LIKE 'Payment approved%')
        ");
        $workerPayments->execute([$startDate, $endDateExclusive]);
        $workerPayments = $workerPayments->fetch()['payments'] ?? 0;

        $expenses = $pdo->prepare("
            SELECT SUM(amount) as total_expenses
            FROM expenses
            WHERE expense_date >= ? AND expense_date < ?
        ");
        $expenses->execute([$startDate, $endDateExclusive]);
        $expenses = $expenses->fetch()['total_expenses'] ?? 0;

        $grossProfit = $salesRevenue - $purchaseCosts;
        $operatingIncome = $grossProfit - $workerPayments;
        $netIncome = $operatingIncome - $expenses;

    } elseif ($reportType === 'balance_sheet') {
        $inventoryValue = $pdo->query("
            SELECT SUM(p.price * p.stock_quantity) as inventory_value
            FROM products p
        ")->fetch()['inventory_value'] ?? 0;

        $fixedAssetsValue = $pdo->query("
            SELECT SUM(current_value) as fixed_assets_value
            FROM assets
            WHERE asset_type = 'fixed' AND status = 'active'
        ")->fetch()['fixed_assets_value'] ?? 0;

        $currentAssetsValue = $pdo->query("
            SELECT SUM(current_value) as current_assets_value
            FROM assets
            WHERE asset_type = 'current' AND status = 'active'
        ")->fetch()['current_assets_value'] ?? 0;

        $totalAssets = $inventoryValue + $fixedAssetsValue + $currentAssetsValue;
        $totalLiabilities = 0;
        $equity = $totalAssets - $totalLiabilities;
    }

    // Generate HTML content
    $generationDate = date('Y-m-d H:i:s');

    if ($reportType === 'income_statement') {
        $html = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <title>Income Statement - $periodName</title>
            <style>
                body { font-family: \"DejaVu Sans\", sans-serif; margin: 20px; }
                .letterhead { display: table; width: 100%; margin-bottom: 18px; padding-bottom: 12px; border-bottom: 3px solid #f27b21; text-align: center; }
                .letterhead img, .letterhead > div { display: table-cell; vertical-align: middle; }
                .letterhead img { width: 72px; height: 72px; object-fit: contain; }
                .letterhead-title { margin-bottom: 8px; color: #f27b21; font-size: 18px; }
                .letterhead-description { font-size: 14px; }
                .letterhead-details { margin-top: 4px; font-size: 12px; font-style: italic; line-height: 1.3; }
                .report-title { text-align: center; margin: 0 0 18px; }
                .report-title h2 { margin: 0 0 5px; color: #17324d; font-size: 18px; }
                .report-title p { margin: 2px 0; color: #666; font-size: 12px; }
                table { width: 100%; border-collapse: collapse; margin: 20px 0; }
                th, td { border: 1px solid #ddd; padding: 10px; text-align: left; }
                th { background-color: #17324d; color: #fff; font-weight: bold; }
                .total-row { color: #17324d; font-weight: bold; background-color: #fff1e5; }
                .total-row td { border-top: 2px solid #f27b21; }
                .section-row { color: #fff; background-color: #17324d; }
                .section-row td { border-color: #17324d; }
                .revenue-breakdown { background-color: #17324d; }
            </style>
        </head>
        <body>
            $letterheadHtml
            <div class='report-title'>
                <h2>Income Statement</h2>
                <p>Period: $periodName</p>
                <p>Generated: $generationDate</p>
            </div>

            <table>
                <tr class='revenue-breakdown section-row'>
                    <td><strong>Revenue Breakdown</strong></td>
                    <td></td>
                </tr>
                <tr>
                    <td>&nbsp;&nbsp;Sales Payments Received</td>
                    <td>" . number_format((float)$directSalesRevenue, 2) . " XAF</td>
                </tr>
                <tr class='total-row'>
                    <td><strong>Total Income Received</strong></td>
                    <td>" . number_format((float)$salesRevenue, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>Sales Amount Owed (tracked in Debt Management)</td>
                    <td>" . number_format((float)$salesDebt, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>Purchase Costs</td>
                    <td>" . number_format((float)$purchaseCosts, 2) . " XAF</td>
                </tr>
                <tr class='total-row'>
                    <td><strong>Gross Profit</strong></td>
                    <td>" . number_format((float)$grossProfit, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>Worker Payments</td>
                    <td>" . number_format((float)$workerPayments, 2) . " XAF</td>
                </tr>
                <tr class='total-row'>
                    <td><strong>Operating Income</strong></td>
                    <td>" . number_format((float)$operatingIncome, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>Operating Expenses</td>
                    <td>" . number_format((float)$expenses, 2) . " XAF</td>
                </tr>
                <tr class='total-row'>
                    <td><strong>Net Income</strong></td>
                    <td>" . number_format((float)$netIncome, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>Opening Net Balance Carried Forward</td>
                    <td>" . number_format((float)$openingBalance, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>Year-to-date Net Income</td>
                    <td>" . number_format((float)$yearToDateNetIncome, 2) . " XAF</td>
                </tr>
                <tr class='total-row'>
                    <td><strong>Net Balance</strong></td>
                    <td>" . number_format((float)$netBalance, 2) . " XAF</td>
                </tr>
            </table>
        </body>
        </html>
        ";
    } elseif ($reportType === 'balance_sheet') {
        $html = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <title>Balance Sheet - $periodName</title>
            <style>
                body { font-family: \"DejaVu Sans\", sans-serif; margin: 20px; }
                .letterhead { display: table; width: 100%; margin-bottom: 18px; padding-bottom: 12px; border-bottom: 3px solid #f27b21; text-align: center; }
                .letterhead img, .letterhead > div { display: table-cell; vertical-align: middle; }
                .letterhead img { width: 72px; height: 72px; object-fit: contain; }
                .letterhead-title { margin-bottom: 8px; color: #f27b21; font-size: 18px; }
                .letterhead-description { font-size: 14px; }
                .letterhead-details { margin-top: 4px; font-size: 12px; font-style: italic; line-height: 1.3; }
                .report-title { text-align: center; margin: 0 0 18px; }
                .report-title h2 { margin: 0 0 5px; color: #17324d; font-size: 18px; }
                .report-title p { margin: 2px 0; color: #666; font-size: 12px; }
                table { width: 100%; border-collapse: collapse; margin: 20px 0; }
                th, td { border: 1px solid #ddd; padding: 10px; text-align: left; }
                th { background-color: #17324d; color: #fff; font-weight: bold; }
                .total-row { color: #17324d; font-weight: bold; background-color: #fff1e5; }
                .total-row td { border-top: 2px solid #f27b21; }
                .section-row { color: #fff; background-color: #17324d; }
                .section-row td { border-color: #17324d; }
            </style>
        </head>
        <body>
            $letterheadHtml
            <div class='report-title'>
                <h2>Balance Sheet</h2>
                <p>Period: $periodName</p>
                <p>Generated: $generationDate</p>
            </div>

            <table>
                <tr class='section-row'>
                    <td><strong>Assets</strong></td>
                    <td></td>
                </tr>
                <tr>
                    <td>&nbsp;&nbsp;Inventory</td>
                    <td>" . number_format((float)$inventoryValue, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>&nbsp;&nbsp;Fixed Assets</td>
                    <td>" . number_format((float)$fixedAssetsValue, 2) . " XAF</td>
                </tr>
                <tr>
                    <td>&nbsp;&nbsp;Current Assets</td>
                    <td>" . number_format((float)$currentAssetsValue, 2) . " XAF</td>
                </tr>
                <tr class='total-row'>
                    <td><strong>Total Assets</strong></td>
                    <td>" . number_format((float)$totalAssets, 2) . " XAF</td>
                </tr>
                <tr class='section-row'>
                    <td><strong>Liabilities</strong></td>
                    <td>" . number_format((float)$totalLiabilities, 2) . " XAF</td>
                </tr>
                <tr class='total-row'>
                    <td><strong>Equity</strong></td>
                    <td>" . number_format((float)$equity, 2) . " XAF</td>
                </tr>
            </table>
        </body>
        </html>
        ";
    }

    // Configure Dompdf
    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');

    // Create PDF
    $dompdf = new Dompdf($options);
    if ($html === null) {
        throw new RuntimeException('Unable to generate the requested report.');
    }
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();

    // Generate filename
    $filename = ucfirst(str_replace('_', ' ', $reportType)) . " - $periodName.pdf";

    // Output PDF
    $dompdf->stream($filename, array('Attachment' => true));
    exit;
}

$pageTitle = 'Financial Reports';

// Approved orders are also recorded in sales, so sales is the single source for collected income.
$directSalesRevenue = $pdo->prepare("
    SELECT COALESCE(SUM(amount_paid), 0) as revenue
    FROM sales
    WHERE sale_date >= ? AND sale_date < ?
");
$directSalesRevenue->execute([$startDate, $endDateExclusive]);
$directSalesRevenue = $directSalesRevenue->fetch()['revenue'] ?? 0;

$salesRevenue = $directSalesRevenue;

$salesDebt = $pdo->prepare("
    SELECT COALESCE(SUM(GREATEST(quantity * sale_price + COALESCE(debts, 0) - COALESCE(amount_paid, 0) - COALESCE(discount, 0), 0)), 0) as total_debt
    FROM sales
    WHERE sale_date >= ? AND sale_date < ?
");
$salesDebt->execute([$startDate, $endDateExclusive]);
$salesDebt = $salesDebt->fetch()['total_debt'] ?? 0;

$purchaseCosts = $pdo->prepare("
    SELECT SUM(quantity * purchase_price) as costs
    FROM purchases
    WHERE purchase_date >= ? AND purchase_date < ?
");
$purchaseCosts->execute([$startDate, $endDateExclusive]);
$purchaseCosts = $purchaseCosts->fetch()['costs'] ?? 0;

$workerPayments = $pdo->prepare("
    SELECT SUM(amount) as payments
    FROM payments
    WHERE payment_date >= ? AND payment_date < ?
    AND (description IS NULL OR description NOT LIKE 'Payment approved%')
");
$workerPayments->execute([$startDate, $endDateExclusive]);
$workerPayments = $workerPayments->fetch()['payments'] ?? 0;

$expenses = $pdo->prepare("
    SELECT SUM(amount) as total_expenses
    FROM expenses
    WHERE expense_date >= ? AND expense_date < ?
");
$expenses->execute([$startDate, $endDateExclusive]);
$expenses = $expenses->fetch()['total_expenses'] ?? 0;

$grossProfit = $salesRevenue - $purchaseCosts;
$operatingIncome = $grossProfit - $workerPayments;
$netIncome = $operatingIncome - $expenses;

// Balance sheet (including inventory and fixed assets)
$inventoryValue = $pdo->query("
    SELECT SUM(p.price * p.stock_quantity) as inventory_value
    FROM products p
")->fetch()['inventory_value'] ?? 0;

$fixedAssetsValue = $pdo->query("
    SELECT SUM(current_value) as fixed_assets_value
    FROM assets
    WHERE asset_type = 'fixed' AND status = 'active'
")->fetch()['fixed_assets_value'] ?? 0;

$currentAssetsValue = $pdo->query("
    SELECT SUM(current_value) as current_assets_value
    FROM assets
    WHERE asset_type = 'current' AND status = 'active'
")->fetch()['current_assets_value'] ?? 0;

$totalAssets = $inventoryValue + $fixedAssetsValue + $currentAssetsValue;
$totalLiabilities = 0; // Simplified, no liabilities tracked
$equity = $totalAssets - $totalLiabilities;

// Save report to database
$reportData = json_encode([
    'period' => $periodName,
    'income_statement' => [
        'sales_income_received' => $directSalesRevenue,
        'total_income_received' => $salesRevenue,
        'sales_amount_owed' => $salesDebt,
        'purchase_costs' => $purchaseCosts,
        'gross_profit' => $grossProfit,
        'worker_payments' => $workerPayments,
        'operating_income' => $operatingIncome,
        'expenses' => $expenses,
        'net_income' => $netIncome,
        'opening_net_balance' => $openingBalance,
        'year_to_date_net_income' => $yearToDateNetIncome,
        'net_balance' => $netBalance
    ],
    'balance_sheet' => [
        'total_assets' => $totalAssets,
        'total_liabilities' => $totalLiabilities,
        'equity' => $equity
    ]
]);

$stmt = $pdo->prepare("INSERT INTO financial_reports (type, period, data) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE data = ?");
$stmt->execute(['income_statement', $reportPeriodKey, $reportData, $reportData]);
$stmt->execute(['balance_sheet', $reportPeriodKey, $reportData, $reportData]);
?>

<?php include '../includes/header.php'; ?>

<h2>Financial Reports</h2>
<p><a href="debts.php" class="btn btn-secondary">View Sales Debts</a></p>

<form method="GET" action="">
    <div class="form-group" style="display: flex; gap: 16px; align-items: end; flex-wrap: wrap;">
        <div>
            <label for="start_date">Start Date:</label>
            <input type="date" id="start_date" name="start_date" value="<?php echo htmlspecialchars($startDate); ?>" required>
        </div>
        <div>
            <label for="end_date">End Date:</label>
            <input type="date" id="end_date" name="end_date" value="<?php echo htmlspecialchars($endDate); ?>" required>
        </div>
        <button type="submit" class="btn btn-primary">Generate Report</button>
    </div>
</form>

<?php if ($periodError): ?>
    <div class="error-message"><?php echo htmlspecialchars($periodError); ?></div>
<?php endif; ?>
<?php if ($importMessage): ?>
    <div class="success-message"><?php echo htmlspecialchars($importMessage); ?></div>
<?php endif; ?>
<?php if ($importError): ?>
    <div class="error-message"><?php echo htmlspecialchars($importError); ?></div>
<?php endif; ?>
<div class="card">
    <h3>Yearly Net Balance Carry-Forward</h3>
    <p>Import the previous year's closing net balance as the opening balance for <?php echo $selectedYear; ?>. Current opening balance: <strong><?php echo number_format($openingBalance, 2); ?> XAF</strong>.</p>
    <form method="POST" action="">
        <input type="hidden" name="start_date" value="<?php echo htmlspecialchars($startDate); ?>">
        <input type="hidden" name="end_date" value="<?php echo htmlspecialchars($endDate); ?>">
        <button type="submit" name="import_previous_year_balance" class="btn btn-secondary" onclick="return confirm('Import the previous-year closing net balance for <?php echo $selectedYear; ?>? This replaces the current opening balance for this year.')">
            Import <?php echo $selectedYear - 1; ?> Net Balance
        </button>
    </form>
</div>

<div class="dashboard">
    <div class="card">
        <h3>Income Statement - <?php echo htmlspecialchars($periodName); ?></h3>
        <div style="margin-bottom: 15px;">
            <button onclick="previewReport('income_statement')" class="btn btn-secondary" style="margin-right: 10px;">Preview</button>
            <a href="?download=income_statement&amp;start_date=<?php echo urlencode($startDate); ?>&amp;end_date=<?php echo urlencode($endDate); ?>" class="btn btn-primary" target="_blank">Download PDF</a>
        </div>
        <table class="table financial-report-table">
        <tr class="section-row">
                <td><strong>Revenue Breakdown</strong></td>
                <td></td>
            </tr>
            <tr>
                <td>&nbsp;&nbsp;Sales Payments Received</td>
                <td><?php echo number_format((float)$directSalesRevenue, 2); ?> XAF</td>
            </tr>
            <tr class="total-row">
                <td><strong>Total Income Received</strong></td>
                <td><?php echo number_format((float)$salesRevenue, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>Sales Amount Owed (tracked in Debt Management)</td>
                <td><?php echo number_format((float)$salesDebt, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>Purchase Costs</td>
                <td><?php echo number_format((float)$purchaseCosts, 2); ?> XAF</td>
            </tr>
            <tr class="total-row">
                <td><strong>Gross Profit</strong></td>
                <td><?php echo number_format((float)$grossProfit, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>Worker Payments</td>
                <td><?php echo number_format((float)$workerPayments, 2); ?> XAF</td>
            </tr>
            <tr class="total-row">
                <td><strong>Operating Income</strong></td>
                <td><?php echo number_format((float)$operatingIncome, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>Operating Expenses</td>
                <td><?php echo number_format((float)$expenses, 2); ?> XAF</td>
            </tr>
            <tr class="total-row">
                <td><strong>Net Income</strong></td>
                <td><?php echo number_format((float)$netIncome, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>Opening Net Balance Carried Forward</td>
                <td><?php echo number_format((float)$openingBalance, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>Year-to-date Net Income</td>
                <td><?php echo number_format((float)$yearToDateNetIncome, 2); ?> XAF</td>
            </tr>
            <tr class="total-row">
                <td><strong>Net Balance</strong></td>
                <td><?php echo number_format((float)$netBalance, 2); ?> XAF</td>
            </tr>
        </table>
    </div>

    <div class="card">
        <h3>Balance Sheet - <?php echo htmlspecialchars($periodName); ?></h3>
        <div style="margin-bottom: 15px;">
            <button onclick="previewReport('balance_sheet')" class="btn btn-secondary" style="margin-right: 10px;">Preview</button>
            <a href="?download=balance_sheet&amp;start_date=<?php echo urlencode($startDate); ?>&amp;end_date=<?php echo urlencode($endDate); ?>" class="btn btn-primary" target="_blank">Download PDF</a>
        </div>
        <table class="table financial-report-table">
            <tr class="section-row">
                <td><strong>Assets</strong></td>
                <td></td>
            </tr>
            <tr>
                <td>&nbsp;&nbsp;Inventory</td>
                <td><?php echo number_format((float)$inventoryValue, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>&nbsp;&nbsp;Fixed Assets</td>
                <td><?php echo number_format((float)$fixedAssetsValue, 2); ?> XAF</td>
            </tr>
            <tr>
                <td>&nbsp;&nbsp;Current Assets</td>
                <td><?php echo number_format((float)$currentAssetsValue, 2); ?> XAF</td>
            </tr>
            <tr class="total-row">
                <td><strong>Total Assets</strong></td>
                <td><?php echo number_format((float)$totalAssets, 2); ?> XAF</td>
            </tr>
            <tr class="section-row">
                <td><strong>Liabilities</strong></td>
                <td><?php echo number_format((float)$totalLiabilities, 2); ?> XAF</td>
            </tr>
            <tr class="total-row">
                <td><strong>Equity</strong></td>
                <td><?php echo number_format((float)$equity, 2); ?> XAF</td>
            </tr>
        </table>
    </div>
</div>

<div class="card">
    <h3>Report History</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Type</th>
                <th>Period</th>
                <th>Generated</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $reports = $pdo->query("SELECT * FROM financial_reports ORDER BY created_at DESC LIMIT 10")->fetchAll();
            foreach ($reports as $report):
            ?>
            <tr>
                <td><?php echo ucfirst(str_replace('_', ' ', $report['type'])); ?></td>
                <td><?php echo $report['period']; ?></td>
                <td><?php echo date('Y-m-d H:i', strtotime($report['created_at'])); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<style>
.print-letterhead {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 20px;
    padding-bottom: 12px;
    border-bottom: 3px solid #f27b21;
    text-align: center;
}
.print-letterhead img { width: 72px; height: 72px; object-fit: contain; }
.print-letterhead > div { flex: 1; }
.print-letterhead .letterhead-title { margin-bottom: 8px; color: #f27b21; font-size: 18px; }
.print-letterhead .letterhead-description { font-size: 14px; }
.print-letterhead .letterhead-details { margin-top: 4px; font-size: 12px; font-style: italic; line-height: 1.3; }
.financial-report-table .section-row td { color: #fff; background-color: #17324d; border-color: #17324d; }
.financial-report-table .total-row td { color: #17324d; background-color: #fff1e5; border-top: 2px solid #f27b21; font-weight: bold; }
@media print {
    .no-print { display: none !important; }
    .print-header {
        text-align: center;
        margin-bottom: 30px;
        border-bottom: 2px solid #f27b21;
        padding-bottom: 20px;
    }
    .print-header h2 {
        color: #17324d;
        margin: 0;
        font-size: 24px;
    }
    .print-header p {
        margin: 5px 0;
        color: #666;
    }
    body { font-family: "DejaVu Sans", sans-serif; }
    .table { width: 100%; border-collapse: collapse; margin: 20px 0; }
    .table td, .table th { border: 1px solid #ddd; padding: 8px; text-align: left; }
    .table tr:nth-child(even) { background-color: #f9f9f9; }
    .financial-report-table .section-row td { color: #fff !important; background-color: #17324d !important; }
    .financial-report-table .total-row td { color: #17324d !important; background-color: #fff1e5 !important; }
    .financial-report-table, .financial-report-table * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
</style>

<script>
const financialReportLetterhead = <?php
    echo json_encode(
        str_replace("class='letterhead'", 'class="print-letterhead"', $letterheadHtml),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    );
?>;

function previewReport(reportType) {
    const periodName = <?php echo json_encode($periodName, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

    let content = '';

    if (reportType === 'income_statement') {
        content = `
            ${financialReportLetterhead}
            <div class="print-header">
                <h3>Income Statement</h3>
                <p>Period: ${periodName}</p>
                <p>Generated: <?php echo date('Y-m-d H:i:s'); ?></p>
            </div>
            <table class="table financial-report-table">
                <tr class="section-row"><td><strong>Revenue Breakdown</strong></td><td></td></tr>
                <tr><td>&nbsp;&nbsp;Sales Payments Received</td><td><?php echo number_format((float)$directSalesRevenue, 2); ?> XAF</td></tr>
                <tr class="total-row"><td><strong>Total Income Received</strong></td><td><?php echo number_format((float)$salesRevenue, 2); ?> XAF</td></tr>
                <tr><td>Sales Amount Owed (tracked in Debt Management)</td><td><?php echo number_format((float)$salesDebt, 2); ?> XAF</td></tr>
                <tr><td>Purchase Costs</td><td><?php echo number_format((float)$purchaseCosts, 2); ?> XAF</td></tr>
                <tr class="total-row"><td><strong>Gross Profit</strong></td><td><?php echo number_format((float)$grossProfit, 2); ?> XAF</td></tr>
                <tr><td>Worker Payments</td><td><?php echo number_format((float)$workerPayments, 2); ?> XAF</td></tr>
                <tr class="total-row"><td><strong>Operating Income</strong></td><td><?php echo number_format((float)$operatingIncome, 2); ?> XAF</td></tr>
                <tr><td>Operating Expenses</td><td><?php echo number_format((float)$expenses, 2); ?> XAF</td></tr>
                <tr class="total-row"><td><strong>Net Income</strong></td><td><?php echo number_format((float)$netIncome, 2); ?> XAF</td></tr>
                <tr><td>Opening Net Balance Carried Forward</td><td><?php echo number_format((float)$openingBalance, 2); ?> XAF</td></tr>
                <tr><td>Year-to-date Net Income</td><td><?php echo number_format((float)$yearToDateNetIncome, 2); ?> XAF</td></tr>
                <tr class="total-row"><td><strong>Net Balance</strong></td><td><?php echo number_format((float)$netBalance, 2); ?> XAF</td></tr>
            </table>
        `;
    } else if (reportType === 'balance_sheet') {
        content = `
            ${financialReportLetterhead}
            <div class="print-header">
                <h3>Balance Sheet</h3>
                <p>Period: ${periodName}</p>
                <p>Generated: <?php echo date('Y-m-d H:i:s'); ?></p>
            </div>
            <table class="table financial-report-table">
                <tr class="section-row"><td><strong>Assets</strong></td><td></td></tr>
                <tr><td>&nbsp;&nbsp;Inventory</td><td><?php echo number_format((float)$inventoryValue, 2); ?> XAF</td></tr>
                <tr><td>&nbsp;&nbsp;Fixed Assets</td><td><?php echo number_format((float)$fixedAssetsValue, 2); ?> XAF</td></tr>
                <tr><td>&nbsp;&nbsp;Current Assets</td><td><?php echo number_format((float)$currentAssetsValue, 2); ?> XAF</td></tr>
                <tr class="total-row"><td><strong>Total Assets</strong></td><td><?php echo number_format((float)$totalAssets, 2); ?> XAF</td></tr>
                <tr class="section-row"><td><strong>Liabilities</strong></td><td><?php echo number_format((float)$totalLiabilities, 2); ?> XAF</td></tr>
                <tr class="total-row"><td><strong>Equity</strong></td><td><?php echo number_format((float)$equity, 2); ?> XAF</td></tr>
            </table>
        `;
    }

    // Create modal
    const modal = document.createElement('div');
    modal.style.cssText = `
        position: fixed; top: 0; left: 0; width: 100%; height: 100%;
        background: rgba(0,0,0,0.8); display: flex; justify-content: center;
        align-items: center; z-index: 10000;
    `;

    const modalContent = document.createElement('div');
    modalContent.style.cssText = `
        background: white; padding: 30px; border-radius: 8px;
        max-width: 800px; width: 90%; max-height: 80%; overflow-y: auto;
        box-shadow: 0 10px 30px rgba(0,0,0,0.3);
    `;

    modalContent.innerHTML = `
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 style="margin: 0;">Report Preview</h3>
            <div>
                <button onclick="window.print()" style="margin-right: 10px;" class="btn btn-primary no-print">Print/Download PDF</button>
                <button onclick="this.closest('.modal').remove()" class="btn btn-secondary no-print">Close</button>
            </div>
        </div>
        <div style="border: 1px solid #ddd; padding: 20px; background: #f9f9f9;">
            ${content}
        </div>
    `;

    modal.appendChild(modalContent);
    document.body.appendChild(modal);
}

</script>

<?php include '../includes/footer.php'; ?>
