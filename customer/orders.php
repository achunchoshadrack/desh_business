<?php
require_once '../includes/auth.php';
requireLogin();
require_once '../includes/db_connect.php';
require_once '../includes/company_helper.php';

// Include Dompdf for PDF generation
require_once '../vendor/autoload.php';
use Dompdf\Dompdf;
use Dompdf\Options;

$pageTitle = 'My Orders';

$user = getCurrentUser();

// Get user's orders with items
$orders = $pdo->prepare("
    SELECT o.*, oi.product_id, oi.quantity, oi.price, p.name as product_name
    FROM orders o
    LEFT JOIN order_items oi ON o.id = oi.order_id
    LEFT JOIN products p ON oi.product_id = p.id
    WHERE o.customer_id = ?
    ORDER BY o.order_date DESC
");
$orders->execute([$user['id']]);
$orderData = $orders->fetchAll();

// Group by order
$groupedOrders = [];
foreach ($orderData as $row) {
    $orderId = $row['id'];
    if (!isset($groupedOrders[$orderId])) {
        $groupedOrders[$orderId] = [
            'id' => $row['id'],
            'order_date' => $row['order_date'],
            'status' => $row['status'],
            'total_amount' => $row['total_amount'],
            'items' => []
        ];
    }
    if ($row['product_id']) {
        $groupedOrders[$orderId]['items'][] = [
            'product_name' => $row['product_name'],
            'quantity' => $row['quantity'],
            'price' => $row['price']
        ];
    }
}

// Handle receipt generation
if (isset($_GET['receipt']) && is_numeric($_GET['receipt'])) {
    $orderId = intval($_GET['receipt']);
    $isDownload = isset($_GET['download']) && $_GET['download'] === 'pdf';

    // Check if order belongs to user
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE id = ? AND customer_id = ?");
    $stmt->execute([$orderId, $user['id']]);
    $order = $stmt->fetch();

    if ($order) {
        $company = getCompanyInfo($pdo);
        $companyName = htmlspecialchars($company['company_name'] ?? 'Gods Firm Ltd', ENT_QUOTES, 'UTF-8');
        $companyLogo = htmlspecialchars(getCompanyLogoDataUri($company), ENT_QUOTES, 'UTF-8');
        // Generate receipt HTML
        $receiptHtml = "
        <html>
        <head><title>Receipt - Order #$orderId</title></head>
        <body>
        <div style='text-align:center;'>
        <img src='$companyLogo' alt='Company logo' style='height:64px;max-width:180px;object-fit:contain;'>
        <h1>$companyName</h1>
        <h2>ORDER RECEIPT</h2>
        <p>Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials</p>
        <p>Located at Meta Quarters (behind crystal hotel)<br>Tel +237 674 290 419 / 652 462 625 / 673 689 292</p>
        </div>
        <p><strong>Order ID:</strong> $orderId</p>
        <p><strong>Customer:</strong> " . htmlspecialchars($user['username']) . "</p>
        <p><strong>Date:</strong> " . date('Y-m-d H:i:s', strtotime($order['order_date'])) . "</p>
        <p><strong>Status:</strong> " . ucfirst($order['status']) . "</p>
        <table border='1' style='width: 100%; border-collapse: collapse;'>
        <tr><th>Product</th><th>Quantity</th><th>Price</th><th>Total</th></tr>";

        $items = $pdo->prepare("
            SELECT oi.quantity, oi.price, p.name
            FROM order_items oi
            JOIN products p ON oi.product_id = p.id
            WHERE oi.order_id = ?
        ");
        $items->execute([$orderId]);
        $total = 0;

        while ($item = $items->fetch()) {
            $itemTotal = $item['quantity'] * $item['price'];
            $total += $itemTotal;
            $receiptHtml .= "<tr>
                <td>" . htmlspecialchars($item['name']) . "</td>
                <td>" . $item['quantity'] . "</td>
                <td>" . number_format($item['price'], 2) . " XAF</td>
                <td>" . number_format($itemTotal, 2) . " XAF</td>
            </tr>";
        }

        $receiptHtml .= "<tr><td colspan='3'><strong>Total Amount:</strong></td><td><strong>" . number_format($total, 2) . " XAF</strong></td></tr>";
        $receiptHtml .= "</table></body></html>";

        // Save receipt to database
        $stmt = $pdo->prepare("INSERT INTO receipts (order_id, receipt_content) VALUES (?, ?) ON DUPLICATE KEY UPDATE receipt_content = ?");
        $stmt->execute([$orderId, $receiptHtml, $receiptHtml]);

        if ($isDownload) {
            // Generate PDF using Dompdf
            $options = new Options();
            $options->set('isHtml5ParserEnabled', true);
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');

            $dompdf = new Dompdf($options);
            $dompdf->loadHtml($receiptHtml);
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();

            $filename = 'receipt_order_' . $orderId . '_' . date('Y-m-d') . '.pdf';
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('Pragma: public');
            echo $dompdf->output();
            exit();
        } else {
            // Output HTML receipt
            header('Content-Type: text/html');
            echo $receiptHtml;
            exit();
        }
    }
}
?>

<?php include '../includes/header.php'; ?>

<h2>My Orders</h2>

<?php if (empty($groupedOrders)): ?>
    <p>You haven't placed any orders yet.</p>
<?php else: ?>
    <?php foreach ($groupedOrders as $order): ?>
    <div class="card">
        <h3>Order #<?php echo $order['id']; ?></h3>
        <p><strong>Date:</strong> <?php echo date('Y-m-d H:i:s', strtotime($order['order_date'])); ?></p>
        <p><strong>Status:</strong> <?php echo ucfirst($order['status']); ?></p>
        <p><strong>Total Amount:</strong> <?php echo number_format((float)($order['total_amount'] ?? 0), 2); ?> XAF</p>

        <h4>Items:</h4>
        <table class="table">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Quantity</th>
                    <th>Price</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($order['items'] as $item): ?>
                <tr>
                    <td><?php echo htmlspecialchars($item['product_name']); ?></td>
                    <td><?php echo $item['quantity']; ?></td>
                    <td><?php echo number_format($item['price'], 2); ?> XAF</td>
                    <td><?php echo number_format($item['quantity'] * $item['price'], 2); ?> XAF</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <a href="?receipt=<?php echo $order['id']; ?>" target="_blank" class="btn btn-secondary" style="margin-right: 10px;">View Receipt</a>
        <a href="?receipt=<?php echo $order['id']; ?>&download=pdf" class="btn btn-primary">Download PDF</a>
    </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php include '../includes/footer.php'; ?>