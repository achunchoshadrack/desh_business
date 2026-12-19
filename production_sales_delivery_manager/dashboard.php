<?php
require_once '../includes/auth.php';
requireRole('production_sales_delivery_manager');
require_once '../includes/db_connect.php';

$pageTitle = 'Sales & Delivery';
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_delivery_status'])) {
    $orderId = filter_var($_POST['sale_order_id'] ?? null, FILTER_VALIDATE_INT);
    $status = $_POST['delivery_status'] ?? '';
    if (!$orderId || !in_array($status, ['loading', 'on_road', 'delivered'], true)) {
        $error = 'Invalid delivery status update.';
    } else {
        $stmt = $pdo->prepare("UPDATE sales SET delivery_status = ? WHERE COALESCE(sale_order_id, id) = ?");
        $stmt->execute([$status, $orderId]);
        $message = 'Delivery status updated.';
    }
}

$sales = $pdo->query("
    SELECT s.id, s.sale_order_id, s.quantity, s.sale_date, s.delivery_status,
           s.customer_id, u.username AS customer_name, u.full_name, u.phone, u.address,
           p.name AS product_name
    FROM sales s
    JOIN users u ON s.customer_id = u.id
    JOIN products p ON s.product_id = p.id
    ORDER BY s.sale_date DESC, s.id DESC
")->fetchAll();

$orders = [];
foreach ($sales as $sale) {
    $orderId = (int) ($sale['sale_order_id'] ?: $sale['id']);
    if (!isset($orders[$orderId])) {
        $orders[$orderId] = [
            'id' => $orderId,
            'date' => $sale['sale_date'],
            'status' => $sale['delivery_status'] ?: 'loading',
            'customer_id' => $sale['customer_id'],
            'customer_name' => $sale['full_name'] ?: $sale['customer_name'],
            'phone' => $sale['phone'] ?: '',
            'address' => $sale['address'] ?: '',
            'items' => [],
            'quantity' => 0
        ];
    }
    $orders[$orderId]['items'][] = $sale['product_name'];
    $orders[$orderId]['quantity'] += (int) $sale['quantity'];
}
?>

<?php include '../includes/header.php'; ?>

<h2>Sales Records &amp; Delivery</h2>
<?php if ($message): ?><div class="success-message"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<div class="card">
    <div style="display:flex; gap:10px; margin-bottom:15px;">
        <a href="../production_manager/dashboard.php" class="btn btn-primary">Production</a>
    </div>
    <table class="table">
        <thead>
            <tr>
                <th>Order</th>
                <th>Date</th>
                <th>Customer</th>
                <th>Contact</th>
                <th>Address</th>
                <th>Order Details</th>
                <th>Delivery Status</th>
                <th>Document</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($orders as $order): ?>
            <?php
            $status = $order['status'] === 'pending' ? 'loading' : $order['status'];
            $statusLabels = ['loading' => 'Loading', 'on_road' => 'On Road', 'delivered' => 'Delivered'];
            ?>
            <tr>
                <td>#<?= str_pad((string) $order['id'], 6, '0', STR_PAD_LEFT) ?></td>
                <td><?= htmlspecialchars(date('d/m/Y', strtotime($order['date']))) ?></td>
                <td><?= htmlspecialchars($order['customer_name']) ?></td>
                <td><?= htmlspecialchars($order['phone']) ?></td>
                <td><?= htmlspecialchars($order['address']) ?></td>
                <td><?= htmlspecialchars(implode(', ', array_unique($order['items']))) ?><br><small>Quantity: <?= $order['quantity'] ?></small></td>
                <td>
                    <form method="post" style="display:flex; gap:4px; flex-wrap:wrap;">
                        <input type="hidden" name="sale_order_id" value="<?= $order['id'] ?>">
                        <?php foreach ($statusLabels as $value => $label): ?>
                            <button type="submit" name="update_delivery_status" value="<?= $value ?>"
                                onclick="this.form.delivery_status.value='<?= $value ?>'"
                                class="btn <?= $status === $value ? 'btn-primary' : 'btn-secondary' ?>"
                                style="font-size:11px;padding:4px 7px;">
                                <?= $label ?>
                            </button>
                        <?php endforeach; ?>
                        <input type="hidden" name="delivery_status" value="">
                    </form>
                </td>
                <td>
                    <a href="../generate_delivery_document.php?sale_id=<?= $order['id'] ?>&preview=1" target="_blank" class="btn btn-secondary" style="font-size:12px;">Preview / Print</a>
                    <a href="../generate_delivery_document.php?sale_id=<?= $order['id'] ?>" target="_blank" class="btn btn-primary" style="font-size:12px;">Download PDF</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php include '../includes/footer.php'; ?>
