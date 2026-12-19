<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');
require_once __DIR__ . '/../includes/db_connect.php';

function transfer_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS stock_transfers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        source_type VARCHAR(20) NOT NULL,
        source_id INT UNSIGNED NULL,
        source_name VARCHAR(150) NOT NULL,
        destination_type VARCHAR(20) NOT NULL,
        destination_id INT UNSIGNED NULL,
        destination_name VARCHAR(150) NOT NULL,
        product_name VARCHAR(100) NOT NULL,
        quantity INT NOT NULL,
        transferred_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB
");

$message = '';
$error = '';
$branches = $pdo->query("SELECT id, branch_code, branch_name, database_name FROM branches WHERE status='active' ORDER BY branch_name")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_stock'])) {
    if (!isset($_POST['csrf'], $_SESSION['stock_transfer_csrf']) || !hash_equals($_SESSION['stock_transfer_csrf'], (string)$_POST['csrf'])) {
        $error = 'Invalid session. Reload and try again.';
    } else {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        $branchId = filter_var($_POST['branch_id'] ?? null, FILTER_VALIDATE_INT);
        $branch = null;
        foreach ($branches as $candidate) {
            if ((int)$candidate['id'] === (int)$branchId) {
                $branch = $candidate;
                break;
            }
        }
        if (!$productId || !$quantity || $quantity < 1 || !$branch) {
            $error = 'Select a product, destination branch and valid quantity.';
        } else {
            $config = require __DIR__ . '/../config/database.php';
            $branchPdo = null;
            $pdo->beginTransaction();
            try {
                $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'] ?? 'localhost', (int)($config['port'] ?? 3306), $branch['database_name']);
                $branchPdo = new PDO($dsn, $config['username'] ?? 'root', $config['password'] ?? '', [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]);
                $branchPdo->beginTransaction();

                $sourceStmt = $pdo->prepare("SELECT id, name, description, price, category, quality, minimum_selling_price, stock_quantity, picture, status FROM products WHERE id=? FOR UPDATE");
                $sourceStmt->execute([$productId]);
                $source = $sourceStmt->fetch();
                if (!$source) throw new RuntimeException('Source product not found.');
                if ((int)$source['stock_quantity'] < $quantity) throw new RuntimeException('Not enough available stock.');

                $receiverStmt = $branchPdo->prepare("SELECT id, stock_quantity FROM products WHERE name=? LIMIT 1 FOR UPDATE");
                $receiverStmt->execute([$source['name']]);
                $receiver = $receiverStmt->fetch();

                $pdo->prepare("UPDATE products SET stock_quantity=stock_quantity-? WHERE id=?")->execute([$quantity, $productId]);
                if ($receiver) {
                    $branchPdo->prepare("UPDATE products SET stock_quantity=stock_quantity+? WHERE id=?")->execute([$quantity, (int)$receiver['id']]);
                } else {
                    $columns = $branchPdo->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN);
                    $values = [
                        'name' => $source['name'], 'description' => $source['description'], 'price' => $source['price'],
                        'category' => $source['category'], 'quality' => $source['quality'] ?? 'good',
                        'minimum_selling_price' => $source['minimum_selling_price'] ?? 0,
                        'stock_quantity' => $quantity, 'picture' => $source['picture'] ?? null, 'status' => $source['status'] ?? 'active'
                    ];
                    $insertColumns = array_values(array_filter(array_keys($values), fn($column) => in_array($column, $columns, true)));
                    $placeholders = implode(',', array_fill(0, count($insertColumns), '?'));
                    $branchPdo->prepare('INSERT INTO products (' . implode(',', $insertColumns) . ') VALUES (' . $placeholders . ')')
                        ->execute(array_map(fn($column) => $values[$column], $insertColumns));
                }
                $log = $pdo->prepare("INSERT INTO stock_transfers (source_type, source_id, source_name, destination_type, destination_id, destination_name, product_name, quantity, transferred_by) VALUES ('main_office', NULL, 'Main Office', 'branch', ?, ?, ?, ?, ?)");
                $log->execute([(int)$branch['id'], $branch['branch_name'], $source['name'], $quantity, $_SESSION['user_id'] ?? null]);

                $branchPdo->commit();
                $pdo->commit();
                $message = $quantity . ' unit(s) of ' . $source['name'] . ' sent to ' . $branch['branch_name'] . '.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($branchPdo && $branchPdo->inTransaction()) $branchPdo->rollBack();
                $error = $e->getMessage();
            }
        }
    }
}

if (empty($_SESSION['stock_transfer_csrf'])) $_SESSION['stock_transfer_csrf'] = bin2hex(random_bytes(32));
$products = $pdo->query("SELECT id, name, stock_quantity FROM products WHERE status='active' ORDER BY name")->fetchAll();
$transfers = $pdo->query("SELECT * FROM stock_transfers ORDER BY created_at DESC LIMIT 100")->fetchAll();
$pageTitle = 'Stock Transfers';
include __DIR__ . '/../includes/header.php';
?>
<h2>Stock Transfers - Main Office</h2>
<?php if ($message): ?><div class="success-message"><?= transfer_h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?= transfer_h($error) ?></div><?php endif; ?>
<div class="card">
    <h3>Send Available Stock to a Branch</h3>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= transfer_h($_SESSION['stock_transfer_csrf']) ?>">
        <div class="form-group"><label>Product</label><select name="product_id" required><option value="">Select product</option><?php foreach ($products as $product): ?><option value="<?= (int)$product['id'] ?>"><?= transfer_h($product['name']) ?> (Available: <?= (int)$product['stock_quantity'] ?>)</option><?php endforeach; ?></select></div>
        <div class="form-group"><label>Destination branch</label><select name="branch_id" required><option value="">Select branch</option><?php foreach ($branches as $branch): ?><option value="<?= (int)$branch['id'] ?>"><?= transfer_h($branch['branch_name'] . ' [' . $branch['branch_code'] . ']') ?></option><?php endforeach; ?></select></div>
        <div class="form-group"><label>Quantity</label><input type="number" name="quantity" min="1" required></div>
        <button type="submit" name="send_stock" class="btn btn-primary">Send Stock</button>
    </form>
</div>
<div class="card" style="margin-top:20px">
    <h3>Recent Transfers</h3>
    <table class="table"><thead><tr><th>Date</th><th>From</th><th>To</th><th>Product</th><th>Quantity</th></tr></thead><tbody>
    <?php foreach ($transfers as $transfer): ?><tr><td><?= transfer_h($transfer['created_at']) ?></td><td><?= transfer_h($transfer['source_name']) ?></td><td><?= transfer_h($transfer['destination_name']) ?></td><td><?= transfer_h($transfer['product_name']) ?></td><td><?= (int)$transfer['quantity'] ?></td></tr><?php endforeach; ?>
    <?php if (!$transfers): ?><tr><td colspan="5">No stock transfers recorded.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
