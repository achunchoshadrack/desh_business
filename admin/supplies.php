<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';

$pageTitle = 'Supply Management';

$message = '';
$error = '';

// Handle supply recording
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_supply'])) {
    $product_id = intval($_POST['product_id']);
    $supplier_id = intval($_POST['supplier_id']);
    $quantity_supplied = intval($_POST['quantity_supplied']);
    $supply_date = $_POST['supply_date'];

    if ($product_id && $supplier_id && $quantity_supplied > 0 && $supply_date) {
        $stmt = $pdo->prepare("INSERT INTO supplies (product_id, supplier_id, quantity_supplied, supply_date) VALUES (?, ?, ?, ?)");
        if ($stmt->execute([$product_id, $supplier_id, $quantity_supplied, $supply_date])) {
            $message = 'Supply recorded successfully!';
        } else {
            $error = 'Failed to record supply.';
        }
    } else {
        $error = 'Please fill in all required fields.';
    }
}

// Get all products and suppliers
$products = $pdo->query("SELECT * FROM products ORDER BY name")->fetchAll();
$suppliers = $pdo->query("SELECT * FROM suppliers ORDER BY name")->fetchAll();

// Get supply history
$supplies = $pdo->query("
    SELECT s.*, p.name as product_name, sup.name as supplier_name
    FROM supplies s
    JOIN products p ON s.product_id = p.id
    JOIN suppliers sup ON s.supplier_id = sup.id
    ORDER BY s.supply_date DESC
")->fetchAll();

// Get supply summary
$totalSupplied = $pdo->query("SELECT SUM(quantity_supplied) FROM supplies")->fetchColumn() ?? 0;
$recentSupplies = $pdo->query("SELECT COUNT(*) FROM supplies WHERE supply_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn() ?? 0;
?>

<?php include '../includes/header.php'; ?>

<h2>Supply Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Supply Summary</h3>
        <p><strong>Total Supplied:</strong> <?php echo $totalSupplied; ?> units</p>
        <p><strong>Supply Records (Last 30 days):</strong> <?php echo $recentSupplies; ?></p>
    </div>
</div>

<!-- Record Supply Form -->
<div class="card">
    <h3>Record New Supply</h3>
    <form method="POST" action="">
        <div class="form-group">
            <label for="product_id">Product:</label>
            <select id="product_id" name="product_id" required>
                <option value="">Select Product</option>
                <?php foreach ($products as $product): ?>
                    <option value="<?php echo $product['id']; ?>">
                        <?php echo htmlspecialchars($product['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="supplier_id">Supplier:</label>
            <select id="supplier_id" name="supplier_id" required>
                <option value="">Select Supplier</option>
                <?php foreach ($suppliers as $supplier): ?>
                    <option value="<?php echo $supplier['id']; ?>">
                        <?php echo htmlspecialchars($supplier['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="quantity_supplied">Quantity Supplied:</label>
            <input type="number" id="quantity_supplied" name="quantity_supplied" min="1" required>
        </div>

        <div class="form-group">
            <label for="supply_date">Supply Date:</label>
            <input type="date" id="supply_date" name="supply_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <button type="submit" name="record_supply" class="btn btn-primary">Record Supply</button>
    </form>
</div>

<!-- Supply History -->
<div class="card">
    <h3>Supply History</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Product</th>
                <th>Supplier</th>
                <th>Quantity</th>
                <th>Date</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($supplies as $supply): ?>
            <tr>
                <td><?php echo $supply['id']; ?></td>
                <td><?php echo htmlspecialchars($supply['product_name']); ?></td>
                <td><?php echo htmlspecialchars($supply['supplier_name']); ?></td>
                <td><?php echo $supply['quantity_supplied']; ?></td>
                <td><?php echo date('Y-m-d', strtotime($supply['supply_date'])); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php include '../includes/footer.php'; ?>