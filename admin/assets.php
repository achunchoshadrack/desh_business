<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/action_audit.php';
require_once '../includes/assets_schema.php';
ensureAssetsSchema($pdo);
$assetSchemaColumns = $pdo->query('SHOW COLUMNS FROM assets')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Asset Management';

$message = '';
$error = '';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_asset'])) {
        $name = trim($_POST['name']);
        $description = trim($_POST['description']);
        $asset_type = $_POST['asset_type'];
        $category = trim($_POST['category']);
        $acquisition_date = $_POST['acquisition_date'];
        $acquisition_cost = floatval($_POST['acquisition_cost']);
        $current_value = !empty($_POST['current_value']) ? floatval($_POST['current_value']) : $acquisition_cost;
        $depreciation_method = $_POST['depreciation_method'];
        $useful_life_years = !empty($_POST['useful_life_years']) ? intval($_POST['useful_life_years']) : null;
        $location = trim($_POST['location']);
        $notes = trim($_POST['notes']);

        if ($name && $asset_type && $acquisition_date && $acquisition_cost > 0) {
            $assetValues = array_intersect_key([
                'name' => $name,
                'asset_name' => $name,
                'description' => $description,
                'asset_type' => $asset_type,
                'category' => $category,
                'acquisition_date' => $acquisition_date,
                'purchase_date' => $acquisition_date,
                'acquisition_cost' => $acquisition_cost,
                'purchase_cost' => $acquisition_cost,
                'current_value' => $current_value,
                'depreciation_method' => $depreciation_method,
                'useful_life_years' => $useful_life_years,
                'location' => $location,
                'notes' => $notes
            ], array_flip($assetSchemaColumns));
            $columns = array_keys($assetValues);
            $stmt = $pdo->prepare('INSERT INTO assets (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
            if ($stmt->execute(array_values($assetValues))) {
                recordAction($pdo, 'Added asset', 'asset', (int) $pdo->lastInsertId(), $name);
                $message = 'Asset added successfully!';
            } else {
                $error = 'Failed to add asset.';
            }
        } else {
            $error = 'Please fill in all required fields.';
        }
    } elseif (isset($_POST['edit_asset'])) {
        $id = intval($_POST['id']);
        $name = trim($_POST['name']);
        $description = trim($_POST['description']);
        $asset_type = $_POST['asset_type'];
        $category = trim($_POST['category']);
        $acquisition_date = $_POST['acquisition_date'];
        $acquisition_cost = floatval($_POST['acquisition_cost']);
        $current_value = !empty($_POST['current_value']) ? floatval($_POST['current_value']) : $acquisition_cost;
        $depreciation_method = $_POST['depreciation_method'];
        $useful_life_years = !empty($_POST['useful_life_years']) ? intval($_POST['useful_life_years']) : null;
        $location = trim($_POST['location']);
        $notes = trim($_POST['notes']);

        if ($name && $asset_type && $acquisition_date && $acquisition_cost > 0) {
            $assetValues = array_intersect_key([
                'name' => $name,
                'asset_name' => $name,
                'description' => $description,
                'asset_type' => $asset_type,
                'category' => $category,
                'acquisition_date' => $acquisition_date,
                'purchase_date' => $acquisition_date,
                'acquisition_cost' => $acquisition_cost,
                'purchase_cost' => $acquisition_cost,
                'current_value' => $current_value,
                'depreciation_method' => $depreciation_method,
                'useful_life_years' => $useful_life_years,
                'location' => $location,
                'notes' => $notes
            ], array_flip($assetSchemaColumns));
            $assignments = array_map(static function ($column) { return "`$column` = ?"; }, array_keys($assetValues));
            $stmt = $pdo->prepare('UPDATE assets SET ' . implode(', ', $assignments) . ' WHERE id = ?');
            if ($stmt->execute(array_merge(array_values($assetValues), [$id]))) {
                $message = 'Asset updated successfully!';
            } else {
                $error = 'Failed to update asset.';
            }
        } else {
            $error = 'Please fill in all required fields.';
        }
    } elseif (isset($_POST['dispose_asset'])) {
        $id = intval($_POST['id']);
        $disposal_date = $_POST['disposal_date'];
        $disposal_value = floatval($_POST['disposal_value']);

        $stmt = $pdo->prepare("UPDATE assets SET status = 'disposed', disposal_date = ?, disposal_value = ? WHERE id = ?");
        if ($stmt->execute([$disposal_date, $disposal_value, $id])) {
            $message = 'Asset marked as disposed successfully!';
        } else {
            $error = 'Failed to dispose asset.';
        }
    } elseif (isset($_POST['delete_asset'])) {
        $id = intval($_POST['id']);
        $stmt = $pdo->prepare("DELETE FROM assets WHERE id = ?");
        if ($stmt->execute([$id])) {
            $message = 'Asset deleted successfully!';
        } else {
            $error = 'Failed to delete asset.';
        }
    }
}

// Get all assets
$assets = $pdo->query("SELECT * FROM assets ORDER BY acquisition_date DESC")->fetchAll();

// Get asset summary
$assetSummary = $pdo->query("
    SELECT
        COUNT(*) as total_assets,
        SUM(acquisition_cost) as total_acquisition_cost,
        SUM(current_value) as total_current_value,
        SUM(CASE WHEN asset_type = 'fixed' THEN 1 ELSE 0 END) as fixed_assets,
        SUM(CASE WHEN asset_type = 'current' THEN 1 ELSE 0 END) as current_assets,
        SUM(CASE WHEN asset_type = 'intangible' THEN 1 ELSE 0 END) as intangible_assets
    FROM assets
    WHERE status = 'active'
")->fetch();
?>

<?php include '../includes/header.php'; ?>

<h2>Asset Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Asset Summary</h3>
        <p><strong>Total Assets:</strong> <?php echo $assetSummary['total_assets'] ?? 0; ?></p>
        <p><strong>Total Acquisition Cost:</strong> <?php echo number_format((float)($assetSummary['total_acquisition_cost'] ?? 0), 2); ?> XAF</p>
        <p><strong>Total Current Value:</strong> <?php echo number_format((float)($assetSummary['total_current_value'] ?? 0), 2); ?> XAF</p>
        <p><strong>Fixed Assets:</strong> <?php echo $assetSummary['fixed_assets'] ?? 0; ?> | <strong>Current Assets:</strong> <?php echo $assetSummary['current_assets'] ?? 0; ?> | <strong>Intangible Assets:</strong> <?php echo $assetSummary['intangible_assets'] ?? 0; ?></p>
    </div>
</div>

<!-- Add Asset Form -->
<div class="card">
    <h3>Add New Asset</h3>
    <form method="POST" action="">
        <div class="form-group">
            <label for="name">Asset Name:</label>
            <input type="text" id="name" name="name" required>
        </div>

        <div class="form-group">
            <label for="description">Description:</label>
            <textarea id="description" name="description"></textarea>
        </div>

        <div class="form-group">
            <label for="asset_type">Asset Type:</label>
            <select id="asset_type" name="asset_type" required onchange="toggleDepreciationFields()">
                <option value="fixed">Fixed Asset</option>
                <option value="current">Current Asset</option>
                <option value="intangible">Intangible Asset</option>
            </select>
        </div>

        <div class="form-group">
            <label for="category">Category:</label>
            <input type="text" id="category" name="category" placeholder="e.g., Equipment, Vehicles, Buildings">
        </div>

        <div class="form-group">
            <label for="acquisition_date">Acquisition Date:</label>
            <input type="date" id="acquisition_date" name="acquisition_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <div class="form-group">
            <label for="acquisition_cost">Acquisition Cost (XAF):</label>
            <input type="number" id="acquisition_cost" name="acquisition_cost" step="0.01" min="0" required>
        </div>

        <div class="form-group">
            <label for="current_value">Current Value (XAF):</label>
            <input type="number" id="current_value" name="current_value" step="0.01" min="0" placeholder="Leave empty to use acquisition cost">
        </div>

        <div id="depreciation_fields" style="display: none;">
            <div class="form-group">
                <label for="depreciation_method">Depreciation Method:</label>
                <select id="depreciation_method" name="depreciation_method">
                    <option value="none">No Depreciation</option>
                    <option value="straight_line">Straight Line</option>
                    <option value="declining_balance">Declining Balance</option>
                </select>
            </div>

            <div class="form-group">
                <label for="useful_life_years">Useful Life (Years):</label>
                <input type="number" id="useful_life_years" name="useful_life_years" min="1" placeholder="e.g., 5, 10, 20">
            </div>
        </div>

        <div class="form-group">
            <label for="location">Location:</label>
            <input type="text" id="location" name="location" placeholder="Where is this asset located?">
        </div>

        <div class="form-group">
            <label for="notes">Notes:</label>
            <textarea id="notes" name="notes"></textarea>
        </div>

        <button type="submit" name="add_asset" class="btn btn-primary">Add Asset</button>
    </form>
</div>

<!-- Assets List -->
<div class="card">
    <h3>Asset Register</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Type</th>
                <th>Category</th>
                <th>Acquisition Cost</th>
                <th>Current Value</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($assets as $asset): ?>
            <tr>
                <td><?php echo $asset['id']; ?></td>
                <td><?php echo htmlspecialchars($asset['name']); ?></td>
                <td><?php echo ucfirst($asset['asset_type']); ?></td>
                <td><?php echo htmlspecialchars($asset['category'] ?? 'N/A'); ?></td>
                <td><?php echo number_format($asset['acquisition_cost'], 2); ?> XAF</td>
                <td><?php echo number_format($asset['current_value'], 2); ?> XAF</td>
                <td>
                    <span class="status-badge status-<?php echo $asset['status']; ?>">
                        <?php echo ucfirst($asset['status']); ?>
                    </span>
                </td>
                <td>
                    <button onclick="editAsset(<?php echo $asset['id']; ?>, '<?php echo addslashes($asset['name']); ?>', '<?php echo addslashes($asset['description']); ?>', '<?php echo $asset['asset_type']; ?>', '<?php echo addslashes($asset['category']); ?>', '<?php echo $asset['acquisition_date']; ?>', <?php echo $asset['acquisition_cost']; ?>, <?php echo $asset['current_value']; ?>, '<?php echo $asset['depreciation_method']; ?>', <?php echo $asset['useful_life_years'] ?? 'null'; ?>, '<?php echo addslashes($asset['location']); ?>', '<?php echo addslashes($asset['notes']); ?>')" class="btn btn-secondary">Edit</button>
                    <?php if ($asset['status'] === 'active'): ?>
                        <button onclick="disposeAsset(<?php echo $asset['id']; ?>, '<?php echo addslashes($asset['name']); ?>')" class="btn" style="background-color: #ffc107; color: black;">Dispose</button>
                    <?php endif; ?>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="id" value="<?php echo $asset['id']; ?>">
                        <button type="submit" name="delete_asset" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete this asset?')">Delete</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Edit Asset Modal -->
<div id="editForm" style="display: none;" class="card">
    <h3>Edit Asset</h3>
    <form method="POST" action="">
        <input type="hidden" id="edit_id" name="id">
        <div class="form-group">
            <label for="edit_name">Asset Name:</label>
            <input type="text" id="edit_name" name="name" required>
        </div>

        <div class="form-group">
            <label for="edit_description">Description:</label>
            <textarea id="edit_description" name="description"></textarea>
        </div>

        <div class="form-group">
            <label for="edit_asset_type">Asset Type:</label>
            <select id="edit_asset_type" name="asset_type" required onchange="toggleEditDepreciationFields()">
                <option value="fixed">Fixed Asset</option>
                <option value="current">Current Asset</option>
                <option value="intangible">Intangible Asset</option>
            </select>
        </div>

        <div class="form-group">
            <label for="edit_category">Category:</label>
            <input type="text" id="edit_category" name="category">
        </div>

        <div class="form-group">
            <label for="edit_acquisition_date">Acquisition Date:</label>
            <input type="date" id="edit_acquisition_date" name="acquisition_date" required>
        </div>

        <div class="form-group">
            <label for="edit_acquisition_cost">Acquisition Cost (XAF):</label>
            <input type="number" id="edit_acquisition_cost" name="acquisition_cost" step="0.01" min="0" required>
        </div>

        <div class="form-group">
            <label for="edit_current_value">Current Value (XAF):</label>
            <input type="number" id="edit_current_value" name="current_value" step="0.01" min="0">
        </div>

        <div id="edit_depreciation_fields" style="display: none;">
            <div class="form-group">
                <label for="edit_depreciation_method">Depreciation Method:</label>
                <select id="edit_depreciation_method" name="depreciation_method">
                    <option value="none">No Depreciation</option>
                    <option value="straight_line">Straight Line</option>
                    <option value="declining_balance">Declining Balance</option>
                </select>
            </div>

            <div class="form-group">
                <label for="edit_useful_life_years">Useful Life (Years):</label>
                <input type="number" id="edit_useful_life_years" name="useful_life_years" min="1">
            </div>
        </div>

        <div class="form-group">
            <label for="edit_location">Location:</label>
            <input type="text" id="edit_location" name="location">
        </div>

        <div class="form-group">
            <label for="edit_notes">Notes:</label>
            <textarea id="edit_notes" name="notes"></textarea>
        </div>

        <button type="submit" name="edit_asset" class="btn btn-primary">Update Asset</button>
        <button type="button" onclick="cancelEdit()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<!-- Dispose Asset Modal -->
<div id="disposeForm" style="display: none;" class="card">
    <h3>Dispose Asset</h3>
    <form method="POST" action="">
        <input type="hidden" id="dispose_id" name="id">
        <p>Marking asset "<span id="dispose_asset_name"></span>" as disposed.</p>

        <div class="form-group">
            <label for="disposal_date">Disposal Date:</label>
            <input type="date" id="disposal_date" name="disposal_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <div class="form-group">
            <label for="disposal_value">Disposal Value (XAF):</label>
            <input type="number" id="disposal_value" name="disposal_value" step="0.01" min="0" required>
        </div>

        <button type="submit" name="dispose_asset" class="btn btn-primary">Mark as Disposed</button>
        <button type="button" onclick="cancelDispose()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<script>
function toggleDepreciationFields() {
    const assetType = document.getElementById('asset_type').value;
    const depreciationFields = document.getElementById('depreciation_fields');
    depreciationFields.style.display = (assetType === 'fixed') ? 'block' : 'none';
}

function toggleEditDepreciationFields() {
    const assetType = document.getElementById('edit_asset_type').value;
    const depreciationFields = document.getElementById('edit_depreciation_fields');
    depreciationFields.style.display = (assetType === 'fixed') ? 'block' : 'none';
}

function editAsset(id, name, description, assetType, category, acquisitionDate, acquisitionCost, currentValue, depreciationMethod, usefulLifeYears, location, notes) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_name').value = name;
    document.getElementById('edit_description').value = description;
    document.getElementById('edit_asset_type').value = assetType;
    document.getElementById('edit_category').value = category;
    document.getElementById('edit_acquisition_date').value = acquisitionDate;
    document.getElementById('edit_acquisition_cost').value = acquisitionCost;
    document.getElementById('edit_current_value').value = currentValue;
    document.getElementById('edit_depreciation_method').value = depreciationMethod;
    document.getElementById('edit_useful_life_years').value = usefulLifeYears === 'null' ? '' : usefulLifeYears;
    document.getElementById('edit_location').value = location;
    document.getElementById('edit_notes').value = notes;

    toggleEditDepreciationFields();
    document.getElementById('editForm').style.display = 'block';
    window.scrollTo(0, document.getElementById('editForm').offsetTop);
}

function cancelEdit() {
    document.getElementById('editForm').style.display = 'none';
}

function disposeAsset(id, name) {
    document.getElementById('dispose_id').value = id;
    document.getElementById('dispose_asset_name').textContent = name;
    document.getElementById('disposeForm').style.display = 'block';
    window.scrollTo(0, document.getElementById('disposeForm').offsetTop);
}

function cancelDispose() {
    document.getElementById('disposeForm').style.display = 'none';
}

// Initialize depreciation fields on page load
document.addEventListener('DOMContentLoaded', function() {
    toggleDepreciationFields();
});
</script>

<style>
.status-badge {
    padding: 4px 8px;
    border-radius: 4px;
    font-size: 12px;
    font-weight: bold;
    text-transform: uppercase;
}

.status-active { background-color: #28a745; color: #fff; }
.status-disposed { background-color: #dc3545; color: #fff; }
.status-sold { background-color: #ffc107; color: #000; }
</style>

<?php include '../includes/footer.php'; ?>