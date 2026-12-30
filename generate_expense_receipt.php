<?php
require_once 'includes/auth.php';
requireRole(['admin', 'cashier']);
require_once 'includes/db_connect.php';
require_once 'includes/expense_schema.php';
require_once 'includes/company_helper.php';
require_once 'vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

ensureExpenseSchema($pdo);

$expenseId = filter_var($_GET['expense_id'] ?? null, FILTER_VALIDATE_INT);
if (!$expenseId || $expenseId < 1) {
    http_response_code(400);
    exit('Invalid expense ID.');
}

$stmt = $pdo->prepare("
    SELECT e.*, COALESCE(e.created_by_name, u.username, 'Unknown') AS creator_name
    FROM expenses e
    LEFT JOIN users u ON u.id = e.created_by
    WHERE e.id = ?
");
$stmt->execute([$expenseId]);
$expense = $stmt->fetch();
if (!$expense) {
    http_response_code(404);
    exit('Expense not found.');
}

$company = getCompanyInfo($pdo);
$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$companyName = $escape($company['company_name'] ?? 'Company');
$companyLogo = $escape(getCompanyLogoDataUri($company));
$companySlogan = $escape($company['slogan'] ?? '');
$companyAddress = $escape($company['address'] ?? '');
$companyContact = $escape($company['contact_info'] ?? '');
$expenseNumber = str_pad((string)$expense['id'], 6, '0', STR_PAD_LEFT);
$isPreview = isset($_GET['preview']) && $_GET['preview'] === '1';

ob_start();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Expense Receipt #<?= $escape($expenseNumber) ?></title>
    <style>
        @page { size: A4 portrait; margin: 10mm; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #18324b; font-family: "DejaVu Sans", sans-serif; font-size: 9pt; }
        .receipt { max-width: 190mm; margin: 0 auto; padding: 5mm; border: 1px solid #cbd5df; }
        .header { padding-bottom: 2.5mm; border-bottom: 2px solid #f27b21; text-align: center; }
        .logo { max-width: 30mm; max-height: 14mm; margin-bottom: .5mm; object-fit: contain; }
        h1 { margin: 0 0 1mm; font-size: 13pt; }
        h2 { margin: 2mm 0 0; font-size: 10pt; font-weight: normal; }
        .letterhead { margin: .5mm 0; color: #555; font-size: 7pt; }
        .receipt-number { margin: 3mm 0; text-align: right; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 2mm; border: 1px solid #cbd5df; text-align: left; vertical-align: top; }
        th { width: 35%; background: #f3f6f9; }
        .amount { font-size: 11pt; font-weight: bold; color: #17324d; }
        .footer { margin-top: 4mm; color: #666; font-size: 7pt; text-align: center; }
        .actions { position: fixed; top: 12px; right: 12px; }
        .actions button { padding: 8px 14px; border: 0; border-radius: 4px; background: #17a2b8; color: #fff; cursor: pointer; }
        @media screen { body { padding: 20px; background: #e8e8e8; } .receipt { background: #fff; } }
        @media print { .actions { display: none; } body { padding: 0; } .receipt { max-width: none; padding: 0; border: 0; } }
    </style>
</head>
<body>
<?php if ($isPreview): ?><div class="actions"><button type="button" onclick="window.print()">Print Receipt</button></div><?php endif; ?>
<main class="receipt">
    <header class="header">
        <img class="logo" src="<?= $companyLogo ?>" alt="<?= $companyName ?> logo">
        <h1><?= $companyName ?></h1>
        <?php if ($companySlogan !== ''): ?><p class="letterhead"><?= $companySlogan ?></p><?php endif; ?>
        <?php if ($companyAddress !== ''): ?><p class="letterhead"><?= $companyAddress ?></p><?php endif; ?>
        <?php if ($companyContact !== ''): ?><p class="letterhead"><?= $companyContact ?></p><?php endif; ?>
        <h2>EXPENSE RECEIPT</h2>
    </header>
    <p class="receipt-number"><strong>Receipt #:</strong> <?= $escape($expenseNumber) ?></p>
    <table>
        <tbody>
            <tr><th>Date</th><td><?= $escape($expense['expense_date']) ?></td></tr>
            <tr><th>Description</th><td><?= $escape($expense['description']) ?></td></tr>
            <tr><th>Paid To (Receiver)</th><td><?= $escape($expense['paid_to'] ?? 'Not specified') ?></td></tr>
            <tr><th>Category</th><td><?= $escape(ucfirst((string)$expense['category'])) ?></td></tr>
            <tr><th>Created By</th><td><?= $escape($expense['creator_name']) ?></td></tr>
            <tr><th>Payment Status</th><td><?= (int)$expense['is_paid'] === 1 ? 'Paid' : 'Unpaid' ?></td></tr>
            <tr><th>Amount</th><td class="amount"><?= number_format((float)$expense['amount'], 2) ?> XAF</td></tr>
        </tbody>
    </table>
    <p class="footer">Expense record <?= $escape($expenseNumber) ?></p>
</main>
</body>
</html>
<?php
$html = ob_get_clean();

if ($isPreview) {
    echo $html;
    exit;
}

$options = new Options();
$options->setDefaultMediaType('print');
$options->set('isHtml5ParserEnabled', true);
$options->set('defaultFont', 'DejaVu Sans');
$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="expense_receipt_' . $expenseNumber . '.pdf"');
echo $dompdf->output();
