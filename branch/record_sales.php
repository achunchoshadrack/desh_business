<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../includes/sales_payment_schema.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','sales_agent']);
$db = branch_db();
ensureSalesPaymentSchema($db);
$createdByName = branch_is_central()
    ? ($_SESSION['username'] ?? 'Unknown')
    : ($_SESSION['branch_username'] ?? 'Unknown');
$message = '';
$error = '';

foreach ([
    'qty_received' => 'INT NOT NULL DEFAULT 0',
    'qty_not_received' => 'INT NOT NULL DEFAULT 0',
    'amount_paid' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    'debts' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    'amount_owed' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
] as $column => $definition) {
    $exists = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales' AND COLUMN_NAME = ?");
    $exists->execute([$column]);
    if (!(int)$exists->fetchColumn()) $db->exec("ALTER TABLE sales ADD COLUMN $column $definition");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_sale'])) {
    if (!branch_verify_csrf()) {
        $error = 'Session expired. Reload and try again.';
    } else {
        $customerName = trim($_POST['customer_name'] ?? '');
        $saleDate = $_POST['sale_date'] ?? date('Y-m-d');
        $productIds = $_POST['products'] ?? [];
        $quantities = $_POST['quantities'] ?? [];
        $prices = $_POST['prices'] ?? [];
        $received = $_POST['qty_received'] ?? [];
        $paidItems = $_POST['amount_paid'] ?? [];
        $debtsItems = $_POST['debts'] ?? [];
        $discountItems = $_POST['discounts'] ?? [];

        if ($customerName === '' || empty($productIds)) {
            $error = 'Please enter customer name and add at least one product.';
        } else {
            $items = [];
            $grandTotal = 0.0;
            foreach ($productIds as $index => $productInput) {
                $productId = filter_var($productInput, FILTER_VALIDATE_INT);
                $quantity = filter_var($quantities[$index] ?? null, FILTER_VALIDATE_INT);
                $price = filter_var($prices[$index] ?? null, FILTER_VALIDATE_FLOAT);
                $qtyReceived = filter_var($received[$index] ?? 0, FILTER_VALIDATE_INT);
                $paid = filter_var($paidItems[$index] ?? 0, FILTER_VALIDATE_FLOAT);
                $debt = filter_var($debtsItems[$index] ?? 0, FILTER_VALIDATE_FLOAT);
                $discountInput = $discountItems[$index] ?? 0;
                $discount = $discountInput === '' ? 0.0 : filter_var($discountInput, FILTER_VALIDATE_FLOAT);
                if (!$productId || !$quantity || $quantity < 1 || !$price || $price <= 0 ||
                    $qtyReceived === false || $qtyReceived < 0 || $qtyReceived > $quantity ||
                    $paid === false || $paid < 0 || $debt === false || $debt < 0 ||
                    $discount === false || $discount < 0) {
                    $error = 'Enter valid details for every product.';
                    break;
                }
                $rowTotal = round($quantity * (float)$price, 2);
                if ($paid + $discount > $rowTotal + $debt) {
                    $error = 'Amount paid plus Discount cannot exceed Debts plus the row total.';
                    break;
                }
                $items[] = [$productId, $quantity, (float)$price, $qtyReceived, (float)$paid, (float)$debt, (float)$discount, $rowTotal];
                $grandTotal += $rowTotal;
            }

            if ($error === '' && $items) {
                try {
                    $db->beginTransaction();
                    $customerId = null;
                    if (branchTableExists($db, 'users')) {
                        $find = $db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
                        $find->execute([$customerName]);
                        $customer = $find->fetch();
                        if ($customer) {
                            $customerId = (int)$customer['id'];
                        } else {
                            $hash = password_hash('temp123', PASSWORD_DEFAULT);
                            $db->prepare("INSERT INTO users (username,password,email,role) VALUES (?, ?, NULL, 'customer')")->execute([$customerName, $hash]);
                            $customerId = (int)$db->lastInsertId();
                        }
                    }

                    $orderId = null;
                    $insert = $db->prepare("INSERT INTO sales (sale_order_id,customer_id,product_id,quantity,sale_price,sale_date,qty_received,qty_not_received,amount_paid,discount,debts,amount_owed,payment_status,delivery_status,created_by_name) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
                    foreach ($items as [$productId, $quantity, $price, $qtyReceived, $paid, $debt, $discount, $rowTotal]) {
                        $stock = $db->prepare('SELECT stock_quantity FROM products WHERE id = ? AND status = ? FOR UPDATE');
                        $stock->execute([$productId, 'active']);
                        $product = $stock->fetch();
                        if (!$product || (int)$product['stock_quantity'] < $quantity) throw new RuntimeException('Insufficient stock for a selected product.');
                        $owed = max(0, $debt + $rowTotal - ($paid + $discount));
                        $paymentStatus = $owed <= 0.009 ? 'paid' : ($paid > 0 ? 'partial' : 'pending');
                        $deliveryStatus = $qtyReceived >= $quantity ? 'delivered' : 'pending';
                        $insert->execute([$orderId, $customerId, $productId, $quantity, $price, $saleDate, $qtyReceived, max(0,$quantity-$qtyReceived), $paid, $discount, $debt, $owed, $paymentStatus, $deliveryStatus, $createdByName]);
                        $saleId = (int)$db->lastInsertId();
                        if ($orderId === null) $orderId = $saleId;
                        $db->prepare('UPDATE sales SET sale_order_id = ? WHERE id = ?')->execute([$orderId, $saleId]);
                        $db->prepare('UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?')->execute([$quantity, $productId]);
                    }
                    $db->commit();
                    $message = 'Sale recorded successfully! Total: ' . number_format($grandTotal,2) . ' XAF';
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    $error = 'Failed to record sale: ' . $e->getMessage();
                }
            }
        }
    }
}

function branchTableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

$products = $db->query("SELECT id,name,COALESCE(price,0) price,COALESCE(minimum_selling_price,0) minimum_selling_price,COALESCE(stock_quantity,0) stock_quantity FROM products WHERE status='active' AND stock_quantity>0 ORDER BY name")->fetchAll();
$recentSales = $db->query("
    SELECT COALESCE(s.sale_order_id,s.id) AS order_id,
           MAX(s.sale_date) AS sale_date,
           COALESCE(u.username,'Walk-in customer') AS customer_name,
           MAX(s.created_by_name) AS created_by_name,
           GROUP_CONCAT(p.name ORDER BY s.id SEPARATOR ', ') AS products,
           SUM(s.quantity) AS quantity,
           SUM(s.quantity*s.sale_price) AS total,
           SUM(COALESCE(s.amount_paid,0)) AS amount_paid,
           SUM(COALESCE(s.amount_owed, GREATEST(s.quantity*s.sale_price+COALESCE(s.debts,0)-COALESCE(s.amount_paid,0)-COALESCE(s.discount,0),0))) AS amount_owed
    FROM sales s
    LEFT JOIN products p ON p.id=s.product_id
    LEFT JOIN users u ON u.id=s.customer_id
    GROUP BY COALESCE(s.sale_order_id,s.id),u.username
    ORDER BY order_id DESC LIMIT 20
")->fetchAll();
$grandRecentTotal = array_sum(array_map(static fn($sale)=>(float)$sale['total'],$recentSales));
$recentOwedTotal = array_sum(array_map(static fn($sale)=>(float)$sale['amount_owed'],$recentSales));
branch_page_header('Record Sales');
?>
<h2>Record Sales</h2>
<p>Use this form to record customer sales transactions.</p>
<?php if ($message): ?><div class="success-message"><?php echo branch_h($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?php echo branch_h($error); ?></div><?php endif; ?>

<div class="card">
    <h3>Record New Sale</h3>
    <form method="post" id="saleForm">
        <?php echo branch_csrf_field(); ?>
        <input type="hidden" name="record_sale" value="1">
        <div class="sale-customer-grid">
            <div class="form-group"><label for="customer_name">Customer Name</label><input id="customer_name" name="customer_name" required></div>
            <div class="form-group"><label for="sale_date">Sale Date</label><input type="date" id="sale_date" name="sale_date" value="<?php echo date('Y-m-d'); ?>" required></div>
        </div>
        <div class="sale-products-heading"><h4>Products</h4><button type="button" onclick="addSaleRow()" class="btn btn-secondary">Add Product</button></div>
        <div id="productsContainer" class="sale-products-container">
            <div class="product-row sale-product-row">
                <div class="sale-field sale-field-product"><label>Product</label><select name="products[]" required><option value="">Select Product</option><?php foreach($products as$p): ?><option value="<?php echo (int)$p['id']; ?>" data-price="<?php echo (float)$p['minimum_selling_price']; ?>" data-stock="<?php echo (int)$p['stock_quantity']; ?>"><?php echo branch_h($p['name']); ?> - Min: <?php echo number_format((float)$p['minimum_selling_price'],2); ?> XAF (Stock: <?php echo (int)$p['stock_quantity']; ?>)</option><?php endforeach; ?></select></div>
                <div class="sale-field"><label>Quantity</label><input type="number" name="quantities[]" min="1" required oninput="updateSaleRow(this)"></div>
                <div class="sale-field"><label>Qty Received</label><input type="number" name="qty_received[]" min="0" value="0" oninput="updateSaleRow(this)"></div>
                <div class="sale-field"><label>Qty not Received</label><input type="number" name="qty_not_received[]" readonly></div>
                <div class="sale-field"><label>Price per Unit</label><input type="number" name="prices[]" step="0.01" min="0" required oninput="updateSaleRow(this)"></div>
                <div class="sale-field"><label>Row Total</label><input type="text" class="row-total" readonly></div>
                <div class="sale-field"><label>Discount</label><input type="number" name="discounts[]" min="0" step="0.01" value="0" oninput="updateSaleRow(this)"></div>
                <div class="sale-field"><label>Debts</label><input type="number" name="debts[]" min="0" step="0.01" value="0" oninput="updateSaleRow(this)"></div>
                <div class="sale-field"><label>Amount Paid</label><input type="number" name="amount_paid[]" min="0" step="0.01" value="0" oninput="updateSaleRow(this)"></div>
                <div class="sale-field"><label>Amount Owed</label><input type="text" class="amount-owed" readonly></div>
                <div class="sale-row-action"><button type="button" onclick="removeSaleRow(this)" class="btn btn-danger">Remove</button></div>
            </div>
        </div>
        <div class="sale-grand-total"><div><span>Grand Total</span><strong id="grandTotal">0.00 XAF</strong></div><div><span>Total Amount Owed</span><strong id="grandAmountOwed">0.00 XAF</strong></div></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <button type="submit" class="btn btn-primary">Record Sale</button>
            <button type="button" class="btn btn-secondary" onclick="clearSaleForm()">Clear Form</button>
            <a href="sales.php" class="btn btn-secondary">View Sales</a>
        </div>
    </form>
</div>
<div class="card" style="margin-top:20px;">
    <h3>Recent Sales Totals</h3>
    <p><strong>Recent Order Total:</strong> <?php echo number_format($grandRecentTotal,2); ?> XAF</p>
    <p><strong>Recent Amount Owed:</strong> <?php echo number_format($recentOwedTotal,2); ?> XAF</p>
</div>
<div class="card" style="margin-top:20px;">
    <h3>Recent Sales</h3>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Order #</th><th>Date</th><th>Customer</th><th>Created By</th><th>Products</th><th>Quantity</th><th>Order Total</th><th>Amount Paid</th><th>Amount Owed</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($recentSales as $sale): ?>
                <tr>
                    <td><?php echo (int)$sale['order_id']; ?></td>
                    <td><?php echo branch_h($sale['sale_date']); ?></td>
                    <td><?php echo branch_h($sale['customer_name']); ?></td>
                    <td><?php echo branch_h($sale['created_by_name'] ?? 'Unknown'); ?></td>
                    <td><?php echo branch_h($sale['products']); ?></td>
                    <td><?php echo (int)$sale['quantity']; ?></td>
                    <td><?php echo number_format((float)$sale['total'],2); ?> XAF</td>
                    <td><?php echo number_format((float)$sale['amount_paid'],2); ?> XAF</td>
                    <td><?php echo number_format((float)$sale['amount_owed'],2); ?> XAF</td>
                    <td>
                        <a class="btn btn-primary" href="edit_sale.php?sale_id=<?php echo (int)$sale['order_id']; ?>">Edit</a>
                        <a class="btn btn-secondary" href="sale_receipt.php?sale_id=<?php echo (int)$sale['order_id']; ?>&preview=1" target="_blank">Print Receipt</a>
                        <a class="btn btn-secondary" href="sale_receipt.php?sale_id=<?php echo (int)$sale['order_id']; ?>" target="_blank">Download PDF</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$recentSales): ?><tr><td colspan="10" style="text-align:center;color:#666;">No sales recorded.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
function updateSaleRow(element) {
    const row = element.closest('.product-row');
    if (!row) return;
    const select = row.querySelector('select[name="products[]"]');
    const quantity = parseFloat(row.querySelector('[name="quantities[]"]').value) || 0;
    const priceInput = row.querySelector('[name="prices[]"]');
    const paid = parseFloat(row.querySelector('[name="amount_paid[]"]').value) || 0;
    const discount = parseFloat(row.querySelector('[name="discounts[]"]').value) || 0;
    const debt = parseFloat(row.querySelector('[name="debts[]"]').value) || 0;
    const received = parseFloat(row.querySelector('[name="qty_received[]"]').value) || 0;

    if (!select.value) {
        priceInput.value = '';
        row.querySelector('.row-total').value = '0.00 XAF';
        row.querySelector('[name="qty_not_received[]"]').value = Math.max(0, quantity - received);
        row.querySelector('.amount-owed').value = '0.00 XAF';
        updateSaleGrandTotal();
        return;
    }

    if (element === select) {
        const option = select.options[select.selectedIndex];
        priceInput.value = parseFloat(option.dataset.price) || 0;
    }

    const price = parseFloat(priceInput.value) || 0;
    const total = quantity * price;
    row.querySelector('.row-total').value = total.toFixed(2) + ' XAF';
    row.querySelector('[name="qty_not_received[]"]').value = Math.max(0, quantity - received);
    row.querySelector('.amount-owed').value = Math.max(0, debt + total - paid - discount).toFixed(2) + ' XAF';
    updateSaleGrandTotal();
}
function updateSaleGrandTotal(){let total=0,owed=0;document.querySelectorAll('.product-row').forEach(row=>{total+=parseFloat((row.querySelector('.row-total').value||'0').replace(' XAF',''))||0;owed+=parseFloat((row.querySelector('.amount-owed').value||'0').replace(' XAF',''))||0;});document.getElementById('grandTotal').textContent=total.toFixed(2)+' XAF';document.getElementById('grandAmountOwed').textContent=owed.toFixed(2)+' XAF';}
function addSaleRow() {
    const container = document.getElementById('productsContainer');
    const row = container.querySelector('.product-row').cloneNode(true);
    const select = row.querySelector('select[name="products[]"]');

    select.classList.remove('searchable-converted');
    let sibling = select.previousElementSibling;
    while (sibling && sibling.classList.contains('searchable-dropdown-wrapper')) {
        const wrapper = sibling;
        sibling = sibling.previousElementSibling;
        wrapper.remove();
    }
    select.style.visibility = '';
    select.selectedIndex = 0;
    select.addEventListener('change', () => updateSaleRow(select));

    row.querySelectorAll('input').forEach(input => {
        if (input.name === 'debts[]' || input.name === 'discounts[]' || input.name === 'amount_paid[]') {
            input.value = '0';
        } else {
            input.value = '';
        }
    });

    container.appendChild(row);
    if (typeof refreshSearchableDropdowns === 'function') {
        refreshSearchableDropdowns();
    }
    updateSaleRow(select);
}
function removeSaleRow(button){const rows=document.querySelectorAll('.product-row');if(rows.length===1){alert('At least one product is required.');return;}button.closest('.product-row').remove();updateSaleGrandTotal();}
function clearSaleForm(){if(!confirm('Are you sure you want to clear the form?'))return;const container=document.getElementById('productsContainer');Array.from(container.querySelectorAll('.product-row')).slice(1).forEach(row=>row.remove());const row=container.querySelector('.product-row');row.querySelectorAll('input').forEach(input=>{if(input.name==='debts[]'||input.name==='discounts[]'||input.name==='amount_paid[]')input.value='0';else input.value='';});const select=row.querySelector('select[name="products[]"]');select.selectedIndex=0;const searchInput=row.querySelector('.searchable-dropdown-input');if(searchInput)searchInput.value='';document.getElementById('customer_name').value='';document.getElementById('sale_date').value='<?php echo date('Y-m-d'); ?>';updateSaleRow(select);}
document.querySelectorAll('.product-row').forEach(row=>{const select=row.querySelector('select[name="products[]"]');select.addEventListener('change',()=>updateSaleRow(select));updateSaleRow(select);});
</script>
<?php branch_page_footer(); ?>
