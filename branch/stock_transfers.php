<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin', 'branch_boss', 'branch_admin', 'sales_agent']);

$sourceDb = branch_db();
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
        description TEXT NULL,
        quantity INT NOT NULL,
        transferred_by INT NULL,
        transferred_by_name VARCHAR(255) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB
");
$transferColumns = $pdo->query('SHOW COLUMNS FROM stock_transfers')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('description', $transferColumns, true)) $pdo->exec('ALTER TABLE stock_transfers ADD COLUMN description TEXT NULL AFTER product_name');
if (!in_array('transferred_by_name', $transferColumns, true)) $pdo->exec('ALTER TABLE stock_transfers ADD COLUMN transferred_by_name VARCHAR(255) NULL AFTER transferred_by');

$sourceBranchId = (int)($_SESSION['branch_id'] ?? 0);
$sourceBranchName = (string)($_SESSION['branch_name'] ?? 'Branch');
$message = '';
$error = '';

$branches = $pdo->query("SELECT id, branch_code, branch_name, database_name FROM branches WHERE status='active' ORDER BY branch_name")->fetchAll();
$otherBranches = array_values(array_filter($branches, fn($branch) => (int)$branch['id'] !== $sourceBranchId));

function branch_transfer_db(array $branch): PDO {
    $config = require __DIR__ . '/../config/database.php';
    $databaseName = (string)$branch['database_name'];
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $databaseName)) throw new RuntimeException('Invalid destination branch database.');
    return new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'] ?? 'localhost', (int)($config['port'] ?? 3306), $databaseName),
        $config['username'] ?? 'root',
        $config['password'] ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
}

function branch_insert_missing_product(PDO $receiverDb, array $sourceProduct, int $quantity): void {
    $receiverColumns = $receiverDb->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN);
    $values = [
        'name' => $sourceProduct['name'],
        'description' => $sourceProduct['description'] ?? null,
        'price' => $sourceProduct['price'] ?? 0,
        'category' => $sourceProduct['category'] ?? null,
        'quality' => $sourceProduct['quality'] ?? 'good',
        'minimum_selling_price' => $sourceProduct['minimum_selling_price'] ?? 0,
        'stock_quantity' => $quantity,
        'picture' => $sourceProduct['picture'] ?? null,
        'status' => $sourceProduct['status'] ?? 'active'
    ];
    $insertColumns = array_values(array_filter(array_keys($values), fn($column) => in_array($column, $receiverColumns, true)));
    $placeholders = implode(',', array_fill(0, count($insertColumns), '?'));
    $receiverDb->prepare('INSERT INTO products (' . implode(',', $insertColumns) . ') VALUES (' . $placeholders . ')')
        ->execute(array_map(fn($column) => $values[$column], $insertColumns));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_stock'])) {
    if (!branch_verify_csrf()) {
        $error = 'Session expired.';
    } else {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
        $description = trim((string)($_POST['description'] ?? ''));
        $destination = (string)($_POST['destination'] ?? '');
        $destinationBranch = null;
        if (str_starts_with($destination, 'branch:')) {
            $destinationId = (int)substr($destination, 7);
            foreach ($otherBranches as $branch) {
                if ((int)$branch['id'] === $destinationId) {
                    $destinationBranch = $branch;
                    break;
                }
            }
        }
        if (!$productId || !$quantity || $quantity < 1 || $description === '' || ($destination !== 'main_office' && !$destinationBranch)) {
            $error = 'Select a product, enter a valid quantity and destination, and provide a description.';
        } else {
            $destinationDb = null;
            try {
                $sourceDb->beginTransaction();
                $pdo->beginTransaction();

                $sourceStmt = $sourceDb->prepare("SELECT id, name, description, price, category, quality, minimum_selling_price, stock_quantity, picture, status FROM products WHERE id=? FOR UPDATE");
                $sourceStmt->execute([$productId]);
                $sourceProduct = $sourceStmt->fetch();
                if (!$sourceProduct) throw new RuntimeException('Source product not found.');
                if ((int)$sourceProduct['stock_quantity'] < $quantity) throw new RuntimeException('Not enough available stock.');

                if ($destination === 'main_office') {
                    $destinationDb = $pdo;
                    $destinationName = 'Main Office';
                    $destinationType = 'main_office';
                    $destinationId = null;
                } else {
                    $destinationDb = branch_transfer_db($destinationBranch);
                    $destinationDb->beginTransaction();
                    $destinationName = $destinationBranch['branch_name'];
                    $destinationType = 'branch';
                    $destinationId = (int)$destinationBranch['id'];
                }

                $destinationStmt = $destinationDb->prepare("SELECT id, stock_quantity FROM products WHERE name=? LIMIT 1 FOR UPDATE");
                $destinationStmt->execute([$sourceProduct['name']]);
                $receiver = $destinationStmt->fetch();
                $sourceDb->prepare("UPDATE products SET stock_quantity=stock_quantity-? WHERE id=?")->execute([$quantity, $productId]);
                if ($receiver) {
                    $destinationDb->prepare("UPDATE products SET stock_quantity=stock_quantity+? WHERE id=?")->execute([$quantity, (int)$receiver['id']]);
                } else {
                    branch_insert_missing_product($destinationDb, $sourceProduct, $quantity);
                }

                $log = $pdo->prepare("INSERT INTO stock_transfers (source_type, source_id, source_name, destination_type, destination_id, destination_name, product_name, description, quantity, transferred_by, transferred_by_name) VALUES ('branch', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $log->execute([$sourceBranchId, $sourceBranchName, $destinationType, $destinationId, $destinationName, $sourceProduct['name'], $description, $quantity, $_SESSION['branch_user_id'] ?? null, $_SESSION['branch_username'] ?? $_SESSION['username'] ?? 'Unknown']);

                if ($destination !== 'main_office' && $destinationDb->inTransaction()) $destinationDb->commit();
                $pdo->commit();
                $sourceDb->commit();
                $message = $quantity . ' unit(s) of ' . $sourceProduct['name'] . ' sent to ' . $destinationName . '.';
            } catch (Throwable $e) {
                if ($sourceDb->inTransaction()) $sourceDb->rollBack();
                if ($pdo->inTransaction()) $pdo->rollBack();
                if ($destinationDb && $destinationDb !== $pdo && $destinationDb->inTransaction()) $destinationDb->rollBack();
                $error = $e->getMessage();
            }
        }
    }
}

$sourceProducts = $sourceDb->query("SELECT id, name, stock_quantity FROM products WHERE status='active' ORDER BY name")->fetchAll();
$transfers = $pdo->prepare("SELECT * FROM stock_transfers WHERE (source_type='branch' AND source_id=? ) OR (destination_type='branch' AND destination_id=? ) ORDER BY created_at DESC LIMIT 100");
$transfers->execute([$sourceBranchId, $sourceBranchId]);
$transfers = $transfers->fetchAll();

branch_page_header('Stock Transfers');
?>
<h2>Stock Transfers - <?= branch_h($sourceBranchName) ?></h2>
<?php if ($message): ?><div class="success-message"><?= branch_h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?= branch_h($error) ?></div><?php endif; ?>
<div class="card">
    <h3>Send Available Stock</h3>
    <form method="post">
        <?= branch_csrf_field() ?>
        <div class="form-group"><label>Product</label><select name="product_id" required><option value="">Select product</option><?php foreach ($sourceProducts as $product): ?><option value="<?= (int)$product['id'] ?>"><?= branch_h($product['name']) ?> (Available: <?= (int)$product['stock_quantity'] ?>)</option><?php endforeach; ?></select></div>
        <div class="form-group"><label>Destination</label><select name="destination" required><option value="">Select destination</option><option value="main_office">Main Office</option><?php foreach ($otherBranches as $branch): ?><option value="branch:<?= (int)$branch['id'] ?>"><?= branch_h($branch['branch_name']) ?></option><?php endforeach; ?></select></div>
        <div class="form-group"><label>Quantity</label><input type="number" name="quantity" min="1" required></div>
        <div class="form-group"><label>Description</label><textarea name="description" rows="3" required></textarea></div>
        <button type="submit" name="send_stock" class="btn btn-primary">Send Stock</button>
    </form>
</div>
<div class="card" style="margin-top:20px">
    <h3>Recent Branch Transfers</h3>
    <table class="table"><thead><tr><th>Date</th><th>From</th><th>To</th><th>Product</th><th>Description</th><th>Quantity</th><th>Transferred By</th></tr></thead><tbody>
    <?php foreach ($transfers as $transfer): ?><tr><td><?= branch_h($transfer['created_at']) ?></td><td><?= branch_h($transfer['source_name']) ?></td><td><?= branch_h($transfer['destination_name']) ?></td><td><?= branch_h($transfer['product_name']) ?></td><td><?= branch_h($transfer['description'] ?? '') ?></td><td><?= (int)$transfer['quantity'] ?></td><td><?= branch_h($transfer['transferred_by_name'] ?? 'Unknown') ?></td></tr><?php endforeach; ?>
    <?php if (!$transfers): ?><tr><td colspan="7">No stock transfers recorded.</td></tr><?php endif; ?>
    </tbody></table>
</div>
<?php branch_page_footer(); ?>
