<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';

$pageTitle = 'Stocks Correction';
$message = '';
$error = '';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS stock_corrections (
        id INT PRIMARY KEY AUTO_INCREMENT,
        product_id INT NULL,
        product_name VARCHAR(100) NOT NULL,
        system_quantity_before INT NOT NULL,
        physical_quantity INT NOT NULL,
        adjustment INT NOT NULL,
        reason VARCHAR(500) NOT NULL,
        corrected_by INT NULL,
        corrected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_stock_corrections_product_id (product_id),
        INDEX idx_stock_corrections_corrected_at (corrected_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$stockCorrectionCsrfToken = $_SESSION['stock_correction_csrf_token'] ?? bin2hex(random_bytes(32));
$_SESSION['stock_correction_csrf_token'] = $stockCorrectionCsrfToken;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['correct_stock'])) {
    $postedToken = $_POST['csrf_token'] ?? '';
    $productIdInput = $_POST['product_id'] ?? '';
    $physicalQuantityInput = $_POST['physical_quantity'] ?? '';
    $productId = is_string($productIdInput) ? filter_var($productIdInput, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1]
    ]) : false;
    $physicalQuantity = is_string($physicalQuantityInput) ? filter_var($physicalQuantityInput, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 2147483647]
    ]) : false;
    $reason = $_POST['reason'] ?? '';

    if (!is_string($postedToken) || !hash_equals($stockCorrectionCsrfToken, $postedToken)) {
        $error = 'Invalid stock correction request token. Please reload the page and try again.';
    } elseif ($productId === false || $physicalQuantity === false) {
        $error = 'Select a product and enter a valid non-negative whole-number physical count.';
    } elseif (!is_string($reason) || trim($reason) === '' || mb_strlen(trim($reason), 'UTF-8') > 500) {
        $error = 'Enter a correction reason of no more than 500 characters.';
    } else {
        $reason = trim($reason);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT name, COALESCE(stock_quantity, 0) AS stock_quantity FROM products WHERE id = ? FOR UPDATE');
            $stmt->execute([$productId]);
            $product = $stmt->fetch();

            if (!$product) {
                $pdo->rollBack();
                $error = 'The selected product no longer exists.';
            } else {
                $systemQuantity = (int) $product['stock_quantity'];
                if ($physicalQuantity === $systemQuantity) {
                    $pdo->commit();
                    $message = 'The physical count already matches the system stock. No correction was needed.';
                } else {
                    $adjustment = $physicalQuantity - $systemQuantity;
                    $stmt = $pdo->prepare('UPDATE products SET stock_quantity = ? WHERE id = ?');
                    $stmt->execute([$physicalQuantity, $productId]);

                    $stmt = $pdo->prepare("
                        INSERT INTO stock_corrections
                            (product_id, product_name, system_quantity_before, physical_quantity, adjustment, reason, corrected_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                        $productId,
                        $product['name'],
                        $systemQuantity,
                        $physicalQuantity,
                        $adjustment,
                        $reason,
                        $_SESSION['user_id'] ?? null
                    ]);

                    $pdo->commit();
                    $message = 'Stock corrected for ' . $product['name'] . ': ' . $systemQuantity . ' to ' . $physicalQuantity . '.';
                }
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to save the stock correction: ' . $exception->getMessage();
        }
    }
}

$products = $pdo->query('SELECT id, name, COALESCE(stock_quantity, 0) AS stock_quantity FROM products ORDER BY name')->fetchAll();
$corrections = $pdo->query("
    SELECT c.product_name, c.system_quantity_before, c.physical_quantity, c.adjustment,
           c.reason, c.corrected_at, u.username AS corrected_by_name
    FROM stock_corrections c
    LEFT JOIN users u ON u.id = c.corrected_by
    ORDER BY c.corrected_at DESC, c.id DESC
    LIMIT 50
")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Stocks Correction</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<div class="card">
    <h3>Balance Product Stock</h3>
    <p>Count the product physically on hand, then enter that count to align the system stock. The adjustment and reason will be recorded.</p>
    <form method="POST" action="">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($stockCorrectionCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="form-group">
            <label for="product_id">Product:</label>
            <select id="product_id" name="product_id" required>
                <option value="">Select Product</option>
                <?php foreach ($products as $product): ?>
                    <option value="<?php echo (int) $product['id']; ?>" data-stock="<?php echo (int) $product['stock_quantity']; ?>">
                        <?php echo htmlspecialchars($product['name'], ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="system_quantity">Current System Stock:</label>
            <input type="number" id="system_quantity" value="" readonly>
        </div>
        <div class="form-group">
            <label for="physical_quantity">Physical Count:</label>
            <input type="number" id="physical_quantity" name="physical_quantity" min="0" step="1" required>
        </div>
        <div class="form-group">
            <label for="reason">Reason for Correction:</label>
            <textarea id="reason" name="reason" maxlength="500" required></textarea>
        </div>
        <button type="submit" name="correct_stock" class="btn btn-primary" onclick="return confirm('Set system stock to the physical count entered?')">Correct Stock</button>
    </form>
</div>

<div class="card">
    <h3>Recent Stock Corrections</h3>
    <?php if ($corrections): ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Product</th>
                    <th>System Stock Before</th>
                    <th>Physical Count</th>
                    <th>Adjustment</th>
                    <th>Reason</th>
                    <th>Corrected By</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($corrections as $correction): ?>
                    <tr>
                        <td><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($correction['corrected_at'])), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($correction['product_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo (int) $correction['system_quantity_before']; ?></td>
                        <td><?php echo (int) $correction['physical_quantity']; ?></td>
                        <td><?php echo ((int) $correction['adjustment'] > 0 ? '+' : '') . (int) $correction['adjustment']; ?></td>
                        <td><?php echo htmlspecialchars($correction['reason'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($correction['corrected_by_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8'); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p>No stock corrections have been recorded.</p>
    <?php endif; ?>
</div>

<script>
document.getElementById('product_id').addEventListener('change', function() {
    const option = this.options[this.selectedIndex];
    document.getElementById('system_quantity').value = option.value
        ? option.getAttribute('data-stock')
        : '';
});
</script>

<?php include '../includes/footer.php'; ?>
