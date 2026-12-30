<?php
require_once '../includes/auth.php';
requireRole(['admin', 'production_manager']);
require_once '../includes/db_connect.php';
require_once '../includes/inventory_helper.php';
require_once '../includes/action_audit.php';
require_once '../includes/production_schema.php';
ensureProductionCreatorColumn($pdo);

$pageTitle = 'Production Management';
$user = getCurrentUser();

$message = '';
$error = '';

// Handle production recording
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_production'])) {
    $product_id = intval($_POST['product_id']);
    $quantity_produced = intval($_POST['quantity_produced']);
    $production_date = $_POST['production_date'];
    $materials = $_POST['materials'] ?? [];
    $quantities = $_POST['material_quantities'] ?? [];

    if ($product_id && $quantity_produced > 0 && $production_date) {
        $pdo->beginTransaction();
        try {
            // Insert production record
            $stmt = $pdo->prepare("INSERT INTO production (product_id, materials_used, quantity_produced, production_date, created_by_name) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$product_id, json_encode([]), $quantity_produced, $production_date, $user['username']]);
            $production_id = $pdo->lastInsertId();

            // Process materials and deduct from inventory
            $materials_used = [];
            for ($i = 0; $i < count($materials); $i++) {
                $material_id = intval($materials[$i]);
                $quantity_used = intval($quantities[$i]);

                if ($material_id > 0 && $quantity_used > 0) {
                    // Check if enough stock is available
                    $stmt = $pdo->prepare("SELECT stock_quantity, name FROM products WHERE id = ?");
                    $stmt->execute([$material_id]);
                    $material = $stmt->fetch();

                    if (!$material || $material['stock_quantity'] < $quantity_used) {
                        throw new Exception("Insufficient stock for material: " . ($material['name'] ?? 'Unknown') . " (Available: " . ($material['stock_quantity'] ?? 0) . ", Requested: $quantity_used)");
                    }

                    // Deduct from inventory
                    $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
                    $stmt->execute([$quantity_used, $material_id]);

                    // Record material usage
                    $stmt = $pdo->prepare("INSERT INTO production_materials (production_id, material_id, quantity_used) VALUES (?, ?, ?)");
                    $stmt->execute([$production_id, $material_id, $quantity_used]);

                    $materials_used[$material['name']] = $quantity_used;
                }
            }

            // Update production record with materials used
            $stmt = $pdo->prepare("UPDATE production SET materials_used = ? WHERE id = ?");
            $stmt->execute([json_encode($materials_used), $production_id]);

            // Update finished product stock
            $stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ? WHERE id = ?");
            $stmt->execute([$quantity_produced, $product_id]);
            recordProducedProductInventory($pdo, $product_id, $quantity_produced);

            $pdo->commit();
            recordAction($pdo, 'Recorded production', 'production', (int) $production_id, 'Quantity produced: ' . $quantity_produced);
            $message = 'Production recorded successfully! Materials deducted from inventory and finished product stock updated.';
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to record production: ' . $e->getMessage();
        }
    } else {
        $error = 'Please fill in all required fields.';
    }
}

// Get all products
$products = $pdo->query("SELECT * FROM products ORDER BY name")->fetchAll();

// Get available materials (products that can be used as raw materials - assuming they have stock > 0)
$materials = $pdo->query("SELECT * FROM products WHERE stock_quantity > 0 ORDER BY name")->fetchAll();

// Pre-generate material options HTML for JavaScript
$materialOptionsHtml = '';
foreach ($materials as $material) {
    $materialOptionsHtml .= '<option value="' . $material['id'] . '" data-stock="' . $material['stock_quantity'] . '">' . htmlspecialchars($material['name']) . ' (Stock: ' . $material['stock_quantity'] . ')</option>';
}

// Get production history with materials
$productions = $pdo->query("
    SELECT p.*, pr.name as product_name
    FROM production p
    JOIN products pr ON p.product_id = pr.id
    ORDER BY p.production_date DESC
")->fetchAll();

// Get materials used for each production
$productionMaterials = [];
foreach ($productions as $production) {
    $stmt = $pdo->prepare("
        SELECT pm.quantity_used, p.name as material_name
        FROM production_materials pm
        JOIN products p ON pm.material_id = p.id
        WHERE pm.production_id = ?
    ");
    $stmt->execute([$production['id']]);
    $productionMaterials[$production['id']] = $stmt->fetchAll();
}

// Get production summary
$totalProduced = $pdo->query("SELECT SUM(quantity_produced) FROM production")->fetchColumn() ?? 0;
$recentProduction = $pdo->query("SELECT COUNT(*) FROM production WHERE production_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn() ?? 0;
?>

<?php include '../includes/header.php'; ?>

<h2>Production Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Production Summary</h3>
        <p><strong>Total Produced:</strong> <?php echo $totalProduced; ?> units</p>
        <p><strong>Production Runs (Last 30 days):</strong> <?php echo $recentProduction; ?></p>
    </div>
</div>

<!-- Record Production Form -->
<div class="card">
    <h3>Record New Production</h3>
    <form method="POST" action="">
        <div class="form-group">
            <label for="product_id">Product:</label>
            <select id="product_id" name="product_id" required>
                <option value="">Select Product</option>
                <?php foreach ($products as $product): ?>
                    <option value="<?php echo $product['id']; ?>">
                        <?php echo htmlspecialchars($product['name']); ?> (Current Stock: <?php echo $product['stock_quantity']; ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="quantity_produced">Quantity Produced:</label>
            <input type="number" id="quantity_produced" name="quantity_produced" min="1" required>
        </div>

        <h4>Materials Used <button type="button" onclick="addMaterialRow()" class="btn btn-secondary" style="font-size: 12px; padding: 5px 10px;">Add Material</button></h4>
        <div id="materialsContainer">
            <div class="material-row" style="border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 5px;">
                <div style="display: flex; gap: 10px; align-items: end;">
                    <div style="flex: 2;">
                        <label>Material:</label>
                        <select name="materials[]" required>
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
                        <input type="number" name="material_quantities[]" min="1" required>
                    </div>
                    <div style="flex: 0;">
                        <button type="button" onclick="removeMaterialRow(this)" class="btn btn-danger" style="font-size: 12px; padding: 5px 10px;">Remove</button>
                    </div>
                </div>
            </div>
        </div>
        <small style="color: #666;">Select materials from inventory and specify quantities used in production</small>

        <div class="form-group">
            <label for="production_date">Production Date:</label>
            <input type="date" id="production_date" name="production_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <button type="submit" name="record_production" class="btn btn-primary">Record Production</button>
    </form>
</div>

<!-- Production History -->
<div class="card">
    <h3>Production History</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Product</th>
                <th>Quantity</th>
                <th>Produced By</th>
                <th>Materials Used</th>
                <th>Date</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($productions as $production): ?>
            <tr>
                <td><?php echo $production['id']; ?></td>
                <td><?php echo htmlspecialchars($production['product_name']); ?></td>
                <td><?php echo $production['quantity_produced']; ?></td>
                <td><?php echo htmlspecialchars($production['created_by_name'] ?? 'Unknown'); ?></td>
                <td>
                    <?php
                    $materials = $productionMaterials[$production['id']] ?? [];
                    if (!empty($materials)) {
                        $materialList = [];
                        foreach ($materials as $material) {
                            $materialList[] = htmlspecialchars($material['material_name']) . ' (' . $material['quantity_used'] . ')';
                        }
                        echo implode(', ', $materialList);
                    } else {
                        echo 'N/A';
                    }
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
// Pre-generated material options HTML
const materialOptionsHtml = `<?php echo $materialOptionsHtml; ?>`;

function addMaterialRow() {
    const container = document.getElementById('materialsContainer');

    // Create new row using DOM methods for reliability
    const newRow = document.createElement('div');
    newRow.className = 'material-row';
    newRow.style.cssText = 'border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 5px;';

    const flexDiv = document.createElement('div');
    flexDiv.style.cssText = 'display: flex; gap: 10px; align-items: end;';

    // Material select section
    const materialDiv = document.createElement('div');
    materialDiv.style.cssText = 'flex: 2;';

    const materialLabel = document.createElement('label');
    materialLabel.textContent = 'Material:';
    materialDiv.appendChild(materialLabel);

    const materialSelect = document.createElement('select');
    materialSelect.name = 'materials[]';
    materialSelect.required = true;

    const defaultOption = document.createElement('option');
    defaultOption.value = '';
    defaultOption.textContent = 'Select Material';
    materialSelect.appendChild(defaultOption);

    // Add material options from the pre-generated HTML
    materialSelect.innerHTML += materialOptionsHtml;

    materialDiv.appendChild(materialSelect);

    // Quantity input section
    const quantityDiv = document.createElement('div');
    quantityDiv.style.cssText = 'flex: 1;';

    const quantityLabel = document.createElement('label');
    quantityLabel.textContent = 'Quantity Used:';
    quantityDiv.appendChild(quantityLabel);

    const quantityInput = document.createElement('input');
    quantityInput.type = 'number';
    quantityInput.name = 'material_quantities[]';
    quantityInput.min = '1';
    quantityInput.required = true;
    quantityDiv.appendChild(quantityInput);

    // Remove button section
    const buttonDiv = document.createElement('div');
    buttonDiv.style.cssText = 'flex: 0;';

    const removeButton = document.createElement('button');
    removeButton.type = 'button';
    removeButton.className = 'btn btn-danger';
    removeButton.style.cssText = 'font-size: 12px; padding: 5px 10px;';
    removeButton.textContent = 'Remove';
    removeButton.onclick = function() { removeMaterialRow(this); };
    buttonDiv.appendChild(removeButton);

    // Assemble the row
    flexDiv.appendChild(materialDiv);
    flexDiv.appendChild(quantityDiv);
    flexDiv.appendChild(buttonDiv);
    newRow.appendChild(flexDiv);

    // Attach event listener to the select
    materialSelect.addEventListener('change', function() {
        updateMaterialMax(this);
    });

    container.appendChild(newRow);

    // Make the new dropdown searchable
    if (typeof refreshSearchableDropdowns === 'function') {
        // Use the refresh function to handle newly added dropdowns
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

// Initialize max values and event listeners for all material selects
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

<?php include '../includes/footer.php'; ?>