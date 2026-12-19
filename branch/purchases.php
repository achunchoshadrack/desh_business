<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db = branch_db();
$message = '';
$error = '';

try {
    $db->exec("CREATE TABLE IF NOT EXISTS suppliers (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(100) NOT NULL, contact_info VARCHAR(255) NULL, address TEXT NULL, payment_method VARCHAR(20) NOT NULL DEFAULT 'cash', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE IF NOT EXISTS purchases (id INT PRIMARY KEY AUTO_INCREMENT, purchase_order_id INT NULL, supplier_id INT NULL, product_id INT NULL, quantity INT NOT NULL, qty_received INT NOT NULL DEFAULT 0, qty_not_received INT NOT NULL DEFAULT 0, amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00, amount_owed DECIMAL(10,2) NOT NULL DEFAULT 0.00, purchase_price DECIMAL(10,2) NOT NULL, purchase_date DATE NOT NULL, payment_method VARCHAR(20) NOT NULL DEFAULT 'cash')");
    $db->exec("CREATE TABLE IF NOT EXISTS inventory (id INT PRIMARY KEY AUTO_INCREMENT, product_id INT NULL, quantity INT NOT NULL, location VARCHAR(100) NULL, last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");

    $purchaseColumns = $db->query('SHOW COLUMNS FROM purchases')->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'purchase_order_id' => 'INT NULL',
        'qty_received' => 'INT NOT NULL DEFAULT 0',
        'qty_not_received' => 'INT NOT NULL DEFAULT 0',
        'amount_paid' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'amount_owed' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'payment_method' => "VARCHAR(20) NOT NULL DEFAULT 'cash'"
    ] as $column => $definition) {
        if (!in_array($column, $purchaseColumns, true)) $db->exec("ALTER TABLE purchases ADD COLUMN $column $definition");
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!branch_verify_csrf()) {
            $error = 'Your form session expired. Reload and try again.';
        } elseif (isset($_POST['add_supplier'])) {
            $name = trim($_POST['supplier_name'] ?? '');
            $contact = trim($_POST['supplier_contact'] ?? '');
            if ($name === '') throw new RuntimeException('Supplier name is required.');
            $stmt = $db->prepare('INSERT INTO suppliers (name, contact_info) VALUES (?, ?)');
            $stmt->execute([$name, $contact]);
            $message = 'Supplier added successfully.';
        } elseif (isset($_POST['record_purchase'])) {
            $supplierId = filter_var($_POST['supplier_id'] ?? null, FILTER_VALIDATE_INT);
            $amountPaid = filter_var($_POST['amount_paid'] ?? null, FILTER_VALIDATE_FLOAT);
            $purchaseDate = $_POST['purchase_date'] ?? date('Y-m-d');
            $paymentMethod = in_array($_POST['payment_method'] ?? '', ['cash','momo','bank'], true) ? $_POST['payment_method'] : 'cash';
            $productIds = $_POST['product_id'] ?? [];
            $quantities = $_POST['quantity'] ?? [];
            $qtyReceivedItems = $_POST['qty_received'] ?? [];
            $prices = $_POST['purchase_price'] ?? [];
            if (!$supplierId || $amountPaid === false || $amountPaid < 0 || !is_array($productIds) || count($productIds) < 1 ||
                count($productIds) !== count($quantities) || count($productIds) !== count($qtyReceivedItems) ||
                count($productIds) !== count($prices)) {
                throw new RuntimeException('Enter valid purchase details.');
            }
            $items = [];
            $grandTotal = 0.0;
            foreach ($productIds as $index => $productIdInput) {
                $productId = filter_var($productIdInput, FILTER_VALIDATE_INT);
                $quantity = filter_var($quantities[$index] ?? null, FILTER_VALIDATE_INT);
                $qtyReceived = filter_var($qtyReceivedItems[$index] ?? null, FILTER_VALIDATE_INT);
                $price = filter_var($prices[$index] ?? null, FILTER_VALIDATE_FLOAT);
                if (!$productId || !$quantity || $quantity < 1 || $qtyReceived === false || $qtyReceived < 0 ||
                    $qtyReceived > $quantity || !$price || $price <= 0) {
                    throw new RuntimeException('Enter valid details for every purchase product.');
                }
                $rowTotal = round($quantity * (float) $price, 2);
                $grandTotal += $rowTotal;
                $items[] = [$productId, $quantity, $qtyReceived, (float) $price];
            }
            if ($amountPaid > $grandTotal) throw new RuntimeException('Amount paid cannot exceed the grand total.');

            $db->beginTransaction();
            $purchaseId = null;
            $lastLineId = null;
            $remainingPayment = $amountPaid;
            $stmt = $db->prepare('INSERT INTO purchases (purchase_order_id, supplier_id, product_id, quantity, qty_received, qty_not_received, amount_paid, amount_owed, purchase_price, purchase_date, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($items as $index => [$productId, $quantity, $qtyReceived, $price]) {
                $rowTotal = round($quantity * $price, 2);
                $linePaid = $index === count($items) - 1 ? $remainingPayment : min($remainingPayment, $rowTotal);
                $remainingPayment -= $linePaid;
                $stmt->execute([null, $supplierId, $productId, $quantity, $qtyReceived, $quantity - $qtyReceived, $linePaid, max(0, $rowTotal - $linePaid), $price, $purchaseDate, $paymentMethod]);
                $lineId = (int) $db->lastInsertId();
                $lastLineId = $lineId;
                if ($purchaseId === null) $purchaseId = $lineId;
                if ($qtyReceived > 0) {
                    $update = $db->prepare('UPDATE products SET stock_quantity = COALESCE(stock_quantity,0) + ? WHERE id = ?');
                    $update->execute([$qtyReceived, $productId]);
                    $db->prepare("INSERT INTO inventory (product_id, quantity, location) VALUES (?, ?, 'Branch Warehouse')")->execute([$qtyReceived, $productId]);
                }
            }
            $orderUpdate = $db->prepare('UPDATE purchases SET purchase_order_id = ? WHERE id >= ? AND id <= ?');
            $orderUpdate->execute([$purchaseId, $purchaseId, $lastLineId]);
            $db->commit();
            $message = 'Purchase recorded successfully.';
        }
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    $error = $e->getMessage();
}

$suppliers = $db->query('SELECT id, name FROM suppliers ORDER BY name')->fetchAll();
$products = $db->query('SELECT id, name, COALESCE(stock_quantity,0) AS stock_quantity FROM products ORDER BY name')->fetchAll();
$purchases = $db->query('SELECT pu.*, s.name AS supplier_name, p.name AS product_name FROM purchases pu LEFT JOIN suppliers s ON s.id=pu.supplier_id LEFT JOIN products p ON p.id=pu.product_id ORDER BY pu.id DESC LIMIT 100')->fetchAll();
$purchaseSummary = $db->query('
    SELECT COALESCE(SUM(quantity * purchase_price),0) AS total,
           COALESCE(SUM(amount_paid),0) AS paid,
           COALESCE(SUM(GREATEST(quantity * purchase_price - amount_paid,0)),0) AS owed,
           COUNT(*) AS count
    FROM purchases
')->fetch();
branch_page_header('Purchases');
?>
<h2>Purchases</h2>
<?php if ($message): ?><div class="success-message"><?php echo branch_h($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?php echo branch_h($error); ?></div><?php endif; ?>
<div class="dashboard">
    <div class="card"><h3>Purchase Summary</h3><p><strong>Purchase Lines:</strong> <?php echo (int)$purchaseSummary['count']; ?></p><p><strong>Total Purchases:</strong> <?php echo number_format((float)$purchaseSummary['total'],2); ?> XAF</p><p><strong>Amount Paid:</strong> <?php echo number_format((float)$purchaseSummary['paid'],2); ?> XAF</p><p><strong>Amount Owed:</strong> <?php echo number_format((float)$purchaseSummary['owed'],2); ?> XAF</p></div>
</div>
<div class="dashboard">
    <div class="card">
        <h3>Record Purchase</h3>
        <form method="post" id="branchPurchaseForm">
            <?php echo branch_csrf_field(); ?>
            <input type="hidden" name="record_purchase" value="1">
            <div class="form-group"><label>Supplier</label><select name="supplier_id" required><option value="">Select supplier</option><?php foreach ($suppliers as $supplier): ?><option value="<?php echo (int)$supplier['id']; ?>"><?php echo branch_h($supplier['name']); ?></option><?php endforeach; ?></select></div>
            <div id="purchaseRows">
                <div class="purchase-row" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;align-items:end;margin-bottom:12px;">
                    <div class="form-group"><label>Product</label><select name="product_id[]" required><option value="">Select product</option><?php foreach ($products as $product): ?><option value="<?php echo (int)$product['id']; ?>"><?php echo branch_h($product['name']); ?> (Stock: <?php echo (int)$product['stock_quantity']; ?>)</option><?php endforeach; ?></select></div>
                    <div class="form-group"><label>Quantity</label><input type="number" name="quantity[]" min="1" required oninput="updatePurchaseTotals()"></div>
                    <div class="form-group"><label>Quantity Received</label><input type="number" name="qty_received[]" min="0" value="0" required></div>
                    <div class="form-group"><label>Purchase Price per Unit</label><input type="number" name="purchase_price[]" min="0.01" step="0.01" required oninput="updatePurchaseTotals()"></div>
                    <div class="form-group"><label>Total</label><input type="text" class="purchase-row-total" readonly value="0.00 XAF"></div>
                    <button type="button" class="btn btn-danger remove-purchase-row" onclick="removePurchaseRow(this)">Remove</button>
                </div>
            </div>
            <button type="button" class="btn btn-secondary" onclick="addPurchaseRow()">Add Product</button>
            <div class="form-group" style="margin-top:15px;"><label>Grand Total</label><input type="text" id="purchaseGrandTotal" readonly value="0.00 XAF"></div>
            <div class="form-group"><label>Amount Paid</label><input type="number" name="amount_paid" min="0" step="0.01" value="0" required></div>
            <div class="form-group"><label>Payment Method</label><select name="payment_method"><option value="cash">Cash</option><option value="momo">MoMo</option><option value="bank">Bank</option></select></div>
            <div class="form-group"><label>Purchase Date</label><input type="date" name="purchase_date" value="<?php echo date('Y-m-d'); ?>" required></div>
            <button class="btn btn-primary" type="submit">Record Purchase</button>
        </form>
        <script>
        function updatePurchaseTotals() {
            let grandTotal = 0;
            document.querySelectorAll('.purchase-row').forEach(function(row) {
                const quantity = parseFloat(row.querySelector('[name="quantity[]"]').value) || 0;
                const price = parseFloat(row.querySelector('[name="purchase_price[]"]').value) || 0;
                const total = quantity * price;
                row.querySelector('.purchase-row-total').value = total.toFixed(2) + ' XAF';
                grandTotal += total;
            });
            document.getElementById('purchaseGrandTotal').value = grandTotal.toFixed(2) + ' XAF';
        }
        function addPurchaseRow() {
            const container = document.getElementById('purchaseRows');
            const firstRow = container.querySelector('.purchase-row');
            const row = firstRow.cloneNode(true);
            row.querySelectorAll('input').forEach(function(input) {
                if (input.name === 'qty_received[]') input.value = '0';
                else if (!input.classList.contains('purchase-row-total')) input.value = '';
            });
            row.querySelector('select[name="product_id[]"]').selectedIndex = 0;
            row.querySelector('.purchase-row-total').value = '0.00 XAF';
            container.appendChild(row);
            updatePurchaseTotals();
        }
        function removePurchaseRow(button) {
            const rows = document.querySelectorAll('.purchase-row');
            if (rows.length === 1) {
                alert('At least one purchase product is required.');
                return;
            }
            button.closest('.purchase-row').remove();
            updatePurchaseTotals();
        }
        </script>
    </div>
    <div class="card">
        <h3>Add Supplier</h3>
        <form method="post">
            <?php echo branch_csrf_field(); ?>
            <input type="hidden" name="add_supplier" value="1">
            <div class="form-group"><label>Supplier Name</label><input name="supplier_name" required></div>
            <div class="form-group"><label>Contact</label><input name="supplier_contact"></div>
            <button class="btn btn-secondary" type="submit">Add Supplier</button>
        </form>
    </div>
</div>
<div class="card" style="margin-top:20px;">
    <h3>Recent Purchases</h3>
    <div style="overflow-x:auto;">
        <table class="table"><thead><tr><th>Date</th><th>Supplier</th><th>Product</th><th>Quantity</th><th>Received</th><th>Total</th><th>Paid</th><th>Owed</th><th>Receipt</th></tr></thead><tbody>
        <?php foreach ($purchases as $purchase): ?>
            <tr><td><?php echo branch_h($purchase['purchase_date']); ?></td><td><?php echo branch_h($purchase['supplier_name'] ?? ''); ?></td><td><?php echo branch_h($purchase['product_name'] ?? ''); ?></td><td><?php echo (int)$purchase['quantity']; ?></td><td><?php echo (int)$purchase['qty_received']; ?></td><td><?php echo number_format((float)$purchase['quantity']*(float)$purchase['purchase_price'],2); ?> XAF</td><td><?php echo number_format((float)$purchase['amount_paid'],2); ?> XAF</td><td><?php echo number_format((float)$purchase['amount_owed'],2); ?> XAF</td><td><a class="btn btn-secondary" href="purchase_receipt.php?purchase_id=<?php echo (int)$purchase['id']; ?>" target="_blank">Download PDF</a> <a class="btn btn-secondary" href="purchase_receipt.php?purchase_id=<?php echo (int)$purchase['id']; ?>&preview=1" target="_blank">Print</a></td></tr>
        <?php endforeach; ?>
        <?php if (!$purchases): ?><tr><td colspan="9">No purchases recorded.</td></tr><?php endif; ?>
        </tbody></table>
    </div>
</div>
<?php branch_page_footer(); ?>
