<?php
require_once '../includes/auth.php';
requireRole(['production_manager', 'production_sales_delivery_manager']);
require_once '../includes/db_connect.php';
require_once '../includes/inventory_helper.php';
require_once '../includes/action_audit.php';
require_once '../includes/production_schema.php';
ensureProductionCreatorColumn($pdo);

$pageTitle = 'Production Manager Dashboard';

$user = getCurrentUser();

$message = '';
$error = '';


// Handle quick production recording
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $product_id = intval($_POST['product_id'] ?? 0);
    $quantity = intval($_POST['quantity'] ?? 0);
    $materials = $_POST['materials'] ?? [];
    $quantities = $_POST['material_quantities'] ?? [];

    if (!is_array($materials) || !is_array($quantities)) {
        $error = 'Invalid material selection.';
    } elseif ($product_id && $quantity > 0) {
        try {
            $pdo->beginTransaction();

            // Insert production record
            $stmt = $pdo->prepare("INSERT INTO production (product_id, materials_used, quantity_produced, production_date, created_by_name) VALUES (?, ?, ?, CURDATE(), ?)");
            $stmt->execute([$product_id, json_encode([]), $quantity, $user['username']]);
            $production_id = $pdo->lastInsertId();

            // Process materials and deduct from inventory
            $materials_used = [];
            $materialRows = max(count($materials), count($quantities));
            for ($i = 0; $i < $materialRows; $i++) {
                $materialId = filter_var($materials[$i] ?? '', FILTER_VALIDATE_INT);
                $quantityInput = $quantities[$i] ?? '';
                $quantityUsed = is_scalar($quantityInput)
                    ? filter_var($quantityInput, FILTER_VALIDATE_INT)
                    : false;

                if (($materialId === false || $materialId === 0) && $quantityInput === '') {
                    continue;
                }
                if ($materialId === false || $materialId <= 0 || $quantityUsed === false || $quantityUsed <= 0) {
                    throw new Exception('Select a material and enter a valid quantity for each material used.');
                }

                $material_id = $materialId;
                $quantity_used = $quantityUsed;

                // Check if enough stock is available
                $stmt = $pdo->prepare("SELECT stock_quantity, name FROM products WHERE id = ?");
                $stmt->execute([$material_id]);
                $material = $stmt->fetch();

                if (!$material || $material['stock_quantity'] < $quantity_used) {
                    throw new Exception("Insufficient stock for material: " . ($material['name'] ?? 'Unknown'));
                }

                // Deduct from inventory
                $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
                $stmt->execute([$quantity_used, $material_id]);

                // Record material usage
                $stmt = $pdo->prepare("INSERT INTO production_materials (production_id, material_id, quantity_used) VALUES (?, ?, ?)");
                $stmt->execute([$production_id, $material_id, $quantity_used]);

                $materials_used[$material['name']] = $quantity_used;
            }

            // Update production record with materials used
            $stmt = $pdo->prepare("UPDATE production SET materials_used = ? WHERE id = ?");
            $stmt->execute([json_encode($materials_used), $production_id]);

            // Update finished product stock
            $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
            $stmt->execute([$quantity, $product_id]);
            recordProducedProductInventory($pdo, $product_id, $quantity);

            $pdo->commit();
            recordAction($pdo, 'Recorded production', 'production', (int) $production_id, 'Quantity produced: ' . $quantity);
            $message = 'Production recorded successfully!';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to record production: ' . $e->getMessage();
        }
    } else {
        $error = 'Please fill in all required fields.';
    }
}

// Load dashboard data after processing production so the result includes the latest run.
$totalProduction = $pdo->query("SELECT SUM(quantity_produced) FROM production")->fetchColumn() ?? 0;
$recentProduction = $pdo->query("SELECT COUNT(*) FROM production WHERE production_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->fetchColumn() ?? 0;
$activeProducts = $pdo->query("SELECT COUNT(DISTINCT product_id) FROM production")->fetchColumn() ?? 0;

$recentProductions = $pdo->query("
    SELECT p.*, pr.name as product_name
    FROM production p
    JOIN products pr ON p.product_id = pr.id
    ORDER BY p.production_date DESC, p.id DESC
    LIMIT 10
")->fetchAll();

$productionEfficiency = $pdo->query("
    SELECT
        AVG(quantity_produced) as avg_daily_production,
        SUM(quantity_produced) as total_monthly_production,
        COUNT(*) as production_runs
    FROM production
    WHERE production_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
")->fetch();

// Get available products for production
$products = $pdo->query("SELECT * FROM products ORDER BY name")->fetchAll();

// Get available materials (products that can be used as raw materials - assuming they have stock > 0)
$materials = $pdo->query("SELECT * FROM products WHERE stock_quantity > 0 ORDER BY name")->fetchAll();

?>

<?php include '../includes/header.php'; ?>

<h2>Welcome, Production Manager <?php echo htmlspecialchars($user['username']); ?>!</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Production Overview</h3>
        <p><strong>Total Units Produced:</strong> <?php echo number_format($totalProduction); ?></p>
        <p><strong>Production Runs (Last 7 days):</strong> <?php echo $recentProduction; ?></p>
        <p><strong>Active Products:</strong> <?php echo $activeProducts; ?></p>
    </div>

    <div class="card">
        <h3>Monthly Efficiency</h3>
        <p><strong>Avg Daily Production:</strong> <?php echo number_format((float)($productionEfficiency['avg_daily_production'] ?? 0), 1); ?> units</p>
        <p><strong>Monthly Total:</strong> <?php echo number_format((float)($productionEfficiency['total_monthly_production'] ?? 0)); ?> units</p>
        <p><strong>Production Runs:</strong> <?php echo $productionEfficiency['production_runs'] ?? 0; ?></p>
    </div>

    <div class="card">
        <h3>Quick Actions</h3>
        <a href="#record-production" class="btn btn-primary">Record Production</a>
        <a href="#production-history" class="btn btn-secondary">View History</a>
    </div>
</div>

<!-- Quick Production Recording -->
<div id="record-production" class="card">
    <h3>Record Production Run</h3>
    <form method="POST" action="dashboard.php">
        <div class="form-group">
            <label for="product_id">Product:</label>
            <select id="product_id" name="product_id" required class="no-searchable">
                <option value="">Select Product to Produce</option>
                <?php foreach ($products as $product): ?>
                    <option value="<?php echo $product['id']; ?>">
                        <?php echo htmlspecialchars($product['name']); ?> (Current Stock: <?php echo $product['stock_quantity']; ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="quantity">Quantity Produced:</label>
            <input type="number" id="quantity" name="quantity" min="1" required>
        </div>

        <h4>Materials Used (Optional) <button type="button" onclick="addMaterialRow()" class="btn btn-secondary" style="font-size: 12px; padding: 5px 10px;">Add Material</button></h4>
        <div id="materialsContainer">
            <div class="material-row" style="border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 5px;">
                <div style="display: flex; gap: 10px; align-items: end;">
                    <div style="flex: 2;">
                        <label>Material:</label>
                        <select name="materials[]" class="no-searchable">
                            <option value="">Select Material</option>
                            <?php foreach ($materials as $material): ?>
                                <option value="<?php echo $material['id']; ?>" data-stock="<?php echo $material['stock_quantity']; ?>">
                                    <?php echo htmlspecialchars($material['name']); ?> (Stock: <?php echo $material['stock_quantity']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="flex: 1;">
                        <label>Quantity Used:</label>
                        <input type="number" name="material_quantities[]" min="1">
                    </div>
                    <div style="flex: 0;">
                        <button type="button" onclick="removeMaterialRow(this)" class="btn btn-danger" style="font-size: 12px; padding: 5px 10px;">Remove</button>
                    </div>
                </div>
            </div>
        </div>
        <small style="color: #666;">Leave material rows blank if no materials were used. Each selected material needs a positive quantity.</small>

        <button type="submit" name="quick_produce" class="btn btn-primary">Record Production</button>
    </form>
</div>

<!-- Production History -->
<div id="production-history" class="card">
    <h3>Recent Production Runs</h3>
    <table class="table">
        <thead>
            <tr>
                <th>Product</th>
                <th>Quantity</th>
                <th>Produced By</th>
                <th>Materials Used</th>
                <th>Date</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($recentProductions as $production): ?>
            <tr>
                <td><?php echo htmlspecialchars($production['product_name']); ?></td>
                <td><?php echo $production['quantity_produced']; ?></td>
                <td><?php echo htmlspecialchars($production['created_by_name'] ?? 'Unknown'); ?></td>
                <td>
                    <?php
                    $materialsUsed = json_decode($production['materials_used'] ?? '', true);
                    $materialsDisplay = [];
                    if (is_array($materialsUsed)) {
                        foreach ($materialsUsed as $materialName => $quantityUsed) {
                            $materialName = trim((string)$materialName);
                            if ($materialName !== '' && is_scalar($quantityUsed) && (string)$quantityUsed !== '') {
                                $materialsDisplay[] = $materialName . ': ' . $quantityUsed;
                            }
                        }
                    }
                    echo htmlspecialchars($materialsDisplay ? implode(', ', $materialsDisplay) : 'None');
                    ?>
                </td>
                <td><?php echo date('Y-m-d', strtotime($production['production_date'])); ?></td>
                <td>
                    <a href="../generate_production_receipt.php?production_id=<?php echo $production['id']; ?>&preview=1" target="_blank" class="btn" style="font-size: 12px; padding: 4px 8px; margin-right: 5px; background-color: #17a2b8; color: white; text-decoration: none; display: inline-block;">Preview</a>
                    <a href="../generate_production_receipt.php?production_id=<?php echo $production['id']; ?>" target="_blank" class="btn" style="font-size: 12px; padding: 4px 8px; background-color: #28a745; color: white; text-decoration: none; display: inline-block;">Download PDF</a>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
// Material selection functions
function addMaterialRow() {
    const container = document.getElementById('materialsContainer');
    const firstRow = container.querySelector('.material-row');
    const newRow = firstRow.cloneNode(true);

    // Clear values in the new row
    const selects = newRow.querySelectorAll('select');
    const inputs = newRow.querySelectorAll('input');
    selects.forEach(select => select.selectedIndex = 0);
    inputs.forEach(input => {
        if (input.type === 'number') {
            input.value = '';
            input.max = '';
        }
    });

    // Attach event listener to the select
    const newSelect = newRow.querySelector('select[name="materials[]"]');
    newSelect.addEventListener('change', function() {
        updateMaterialMax(this);
    });

    container.appendChild(newRow);

    // Make the new dropdown searchable
    if (typeof refreshSearchableDropdowns === 'function') {
        setTimeout(() => {
            refreshSearchableDropdowns();
        }, 10);
    }
}

function removeMaterialRow(button) {
    const container = document.getElementById('materialsContainer');
    const rows = container.querySelectorAll('.material-row');

    if (rows.length > 1) {
        button.closest('.material-row').remove();
    } else {
        alert('You must have at least one material.');
    }
}

function updateMaterialMax(selectElement) {
    const row = selectElement.closest('.material-row');
    const quantityInput = row.querySelector('input[name="material_quantities[]"]');
    const selectedOption = selectElement.options[selectElement.selectedIndex];

    if (selectedOption.value) {
        const maxStock = selectedOption.getAttribute('data-stock');
        quantityInput.max = maxStock;
        quantityInput.placeholder = `Max: ${maxStock}`;
    } else {
        quantityInput.max = '';
        quantityInput.placeholder = '';
    }
}

// Initialize event listeners
document.addEventListener('DOMContentLoaded', function() {
    // Attach event listeners to all existing material selects
    const allSelects = document.querySelectorAll('select[name="materials[]"]');
    allSelects.forEach(select => {
        select.addEventListener('change', function() {
            updateMaterialMax(this);
        });
        // Initialize the first one
        if (select.selectedIndex > 0) {
            updateMaterialMax(select);
        }
    });

    // Ensure all dropdowns are searchable
    if (typeof refreshSearchableDropdowns === 'function') {
        setTimeout(() => {
            refreshSearchableDropdowns();
        }, 100);
    }
});
</script>

<script src="../js/dashboard.js"></script>
<?php include '../includes/footer.php'; ?>