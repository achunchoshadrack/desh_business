<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db = branch_db();
$message = '';
$error = '';
$saleId = filter_var($_GET['sale_id'] ?? $_POST['sale_id'] ?? null, FILTER_VALIDATE_INT);

if (!$saleId || $saleId < 1) {
    http_response_code(400);
    exit('Invalid sale order.');
}

$orderStmt = $db->prepare("
    SELECT s.*, p.name AS product_name
    FROM sales s
    LEFT JOIN products p ON p.id = s.product_id
    WHERE COALESCE(s.sale_order_id, s.id) = ?
    ORDER BY s.id
");
$orderStmt->execute([$saleId]);
$orderItems = $orderStmt->fetchAll();
if (!$orderItems) {
    http_response_code(404);
    exit('Sale order not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_sale_order'])) {
    if (!branch_verify_csrf()) {
        $error = 'Session expired. Reload and try again.';
    } else {
        $saleIds = $_POST['sale_ids'] ?? [];
        $quantities = $_POST['quantities'] ?? [];
        $prices = $_POST['prices'] ?? [];
        $receivedItems = $_POST['qty_received'] ?? [];
        $payments = $_POST['amount_paid'] ?? [];
        $debtsItems = $_POST['debts'] ?? [];
        $discountItems = $_POST['discounts'] ?? [];
        $saleDate = $_POST['sale_date'] ?? date('Y-m-d');

        if (count($saleIds) !== count($quantities) || count($saleIds) !== count($prices) ||
            count($saleIds) !== count($receivedItems) || count($saleIds) !== count($payments) ||
            count($saleIds) !== count($debtsItems) || count($saleIds) !== count($discountItems)) {
            $error = 'Invalid sale order update.';
        } else {
            try {
                $db->beginTransaction();
                $actualIds = array_map('intval', array_column($orderItems, 'id'));
                $submittedIds = array_map('intval', $saleIds);
                sort($actualIds);
                sort($submittedIds);
                if ($actualIds !== $submittedIds) throw new RuntimeException('The sale order changed. Reload and try again.');

                foreach ($orderItems as $index => $existing) {
                    $itemId = (int)$existing['id'];
                    $quantity = filter_var($quantities[$index] ?? null, FILTER_VALIDATE_INT);
                    $price = filter_var($prices[$index] ?? null, FILTER_VALIDATE_FLOAT);
                    $qtyReceived = filter_var($receivedItems[$index] ?? null, FILTER_VALIDATE_INT);
                    $amountPaid = filter_var($payments[$index] ?? null, FILTER_VALIDATE_FLOAT);
                    $debts = filter_var($debtsItems[$index] ?? null, FILTER_VALIDATE_FLOAT);
                    $discount = filter_var($discountItems[$index] ?? null, FILTER_VALIDATE_FLOAT);
                    if (!$quantity || $quantity < 1 || !$price || $price <= 0 ||
                        $qtyReceived === false || $qtyReceived < 0 || $qtyReceived > $quantity ||
                        $amountPaid === false || $amountPaid < 0 || $debts === false || $debts < 0 ||
                        $discount === false || $discount < 0) {
                        throw new RuntimeException('Enter valid values for every product.');
                    }
                    $rowTotal = round($quantity * (float)$price, 2);
                    if ($amountPaid + $discount > $rowTotal + $debts) throw new RuntimeException('Amount paid plus Discount cannot exceed Debts plus the row total.');

                    $difference = $quantity - (int)$existing['quantity'];
                    if ($difference > 0) {
                        $stockStmt = $db->prepare('SELECT stock_quantity FROM products WHERE id = ? FOR UPDATE');
                        $stockStmt->execute([$existing['product_id']]);
                        $stock = $stockStmt->fetch();
                        if (!$stock || (int)$stock['stock_quantity'] < $difference) throw new RuntimeException('Insufficient stock for ' . ($existing['product_name'] ?? 'a product') . '.');
                    }

                    $owed = max(0, $debts + $rowTotal - ($amountPaid + $discount));
                    $paymentStatus = $owed <= 0.009 ? 'paid' : ($amountPaid > 0 ? 'partial' : 'pending');
                    $deliveryStatus = $qtyReceived >= $quantity ? 'delivered' : 'pending';
                    $update = $db->prepare("
                        UPDATE sales
                        SET quantity = ?, sale_price = ?, sale_date = ?, qty_received = ?, qty_not_received = ?,
                            amount_paid = ?, discount = ?, debts = ?, amount_owed = ?, payment_status = ?, delivery_status = ?
                        WHERE id = ?
                    ");
                    $update->execute([$quantity, $price, $saleDate, $qtyReceived, max(0,$quantity-$qtyReceived), $amountPaid, $discount, $debts, $owed, $paymentStatus, $deliveryStatus, $itemId]);
                    $db->prepare('UPDATE products SET stock_quantity = COALESCE(stock_quantity,0) - ? WHERE id = ?')->execute([$difference, $existing['product_id']]);
                }
                $db->commit();
                $message = 'Sale order updated successfully.';
                $orderStmt->execute([$saleId]);
                $orderItems = $orderStmt->fetchAll();
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $error = $e->getMessage();
            }
        }
    }
}

branch_page_header('Edit Sale Order');
?>
<h2>Edit Sale Order #<?php echo str_pad((string)$saleId,6,'0',STR_PAD_LEFT); ?></h2>
<?php if ($message): ?><div class="success-message"><?php echo branch_h($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?php echo branch_h($error); ?></div><?php endif; ?>
<div class="card">
    <form method="post">
        <?php echo branch_csrf_field(); ?>
        <input type="hidden" name="update_sale_order" value="1">
        <input type="hidden" name="sale_id" value="<?php echo (int)$saleId; ?>">
        <div class="form-group"><label>Sale Date</label><input type="date" name="sale_date" value="<?php echo branch_h($orderItems[0]['sale_date']); ?>" required></div>
        <?php foreach ($orderItems as $item): ?>
            <fieldset class="sale-order-line" style="margin:12px 0;padding:12px;">
                <legend><?php echo branch_h($item['product_name'] ?? 'Product'); ?></legend>
                <input type="hidden" name="sale_ids[]" value="<?php echo (int)$item['id']; ?>">
                <div class="sale-customer-grid">
                    <div class="form-group"><label>Quantity</label><input type="number" name="quantities[]" min="1" value="<?php echo (int)$item['quantity']; ?>" required></div>
                    <div class="form-group"><label>Price per Unit</label><input type="number" name="prices[]" min="0.01" step="0.01" value="<?php echo number_format((float)$item['sale_price'],2,'.',''); ?>" required></div>
                    <div class="form-group"><label>Qty Received</label><input type="number" name="qty_received[]" min="0" value="<?php echo (int)$item['qty_received']; ?>" required></div>
                    <div class="form-group"><label>Amount Paid</label><input type="number" name="amount_paid[]" min="0" step="0.01" value="<?php echo number_format((float)$item['amount_paid'],2,'.',''); ?>" required></div>
                    <div class="form-group"><label>Discount</label><input type="number" name="discounts[]" min="0" step="0.01" value="<?php echo number_format((float)($item['discount'] ?? 0),2,'.',''); ?>" required></div>
                    <div class="form-group"><label>Debts</label><input type="number" name="debts[]" min="0" step="0.01" value="<?php echo number_format((float)($item['debts'] ?? 0),2,'.',''); ?>" required></div>
                    <div class="form-group"><label>Row Total</label><input type="text" class="edit-sale-row-total" readonly value="<?php echo number_format((int)$item['quantity'] * (float)$item['sale_price'], 2); ?> XAF"></div>
                </div>
            </fieldset>
        <?php endforeach; ?>
        <div class="card" style="margin:12px 0;">
            <strong>Order Total:</strong> <span id="editSaleOrderTotal">0.00 XAF</span>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="submit" class="btn btn-primary">Save Changes</button>
            <a href="sales.php" class="btn btn-secondary">Back to Sales History</a>
        </div>
    </form>
</div>
<script>
function updateEditSaleTotals() {
    let orderTotal = 0;
    document.querySelectorAll('.sale-order-line').forEach(function(line) {
        const quantity = parseFloat(line.querySelector('[name="quantities[]"]').value) || 0;
        const price = parseFloat(line.querySelector('[name="prices[]"]').value) || 0;
        const rowTotal = quantity * price;
        const rowTotalInput = line.querySelector('.edit-sale-row-total');
        if (rowTotalInput) rowTotalInput.value = rowTotal.toFixed(2) + ' XAF';
        orderTotal += rowTotal;
    });
    document.getElementById('editSaleOrderTotal').textContent = orderTotal.toFixed(2) + ' XAF';
}
document.querySelectorAll('[name="quantities[]"], [name="prices[]"]').forEach(function(input) {
    input.addEventListener('input', updateEditSaleTotals);
});
updateEditSaleTotals();
</script>
<?php branch_page_footer(); ?>
