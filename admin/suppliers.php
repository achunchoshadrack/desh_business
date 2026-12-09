<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';

$supplierColumns = $pdo->query('SHOW COLUMNS FROM suppliers')->fetchAll(PDO::FETCH_COLUMN);
$supplierColumnDefinitions = [
    'payment_method' => "ENUM('cash', 'momo', 'bank', 'both') NOT NULL DEFAULT 'cash'",
    'momo_provider' => 'VARCHAR(32) NULL',
    'momo_account_number' => 'VARCHAR(100) NULL',
    'momo_account_name' => 'VARCHAR(100) NULL',
    'bank_name' => 'VARCHAR(100) NULL',
    'bank_account_number' => 'VARCHAR(100) NULL',
    'bank_account_name' => 'VARCHAR(100) NULL',
];
foreach ($supplierColumnDefinitions as $column => $definition) {
    if (!in_array($column, $supplierColumns, true)) {
        $pdo->exec("ALTER TABLE suppliers ADD COLUMN $column $definition");
    }
}

$pageTitle = 'Supplier Management';

$message = '';
$error = '';

function getSupplierPaymentDetails(array $input, string $paymentMethod): array
{
    $validPaymentMethods = ['cash', 'momo', 'bank', 'both'];
    if (!in_array($paymentMethod, $validPaymentMethods, true)) {
        throw new InvalidArgumentException('Please select a valid payment method.');
    }

    $details = [
        'momo_provider' => trim($input['momo_provider'] ?? ''),
        'momo_account_number' => trim($input['momo_account_number'] ?? ''),
        'momo_account_name' => trim($input['momo_account_name'] ?? ''),
        'bank_name' => trim($input['bank_name'] ?? ''),
        'bank_account_number' => trim($input['bank_account_number'] ?? ''),
        'bank_account_name' => trim($input['bank_account_name'] ?? ''),
    ];

    if (($paymentMethod === 'momo' || $paymentMethod === 'both')
        && !in_array($details['momo_provider'], ['mtn_momo', 'orange_money'], true)) {
        throw new InvalidArgumentException('Please select MTN Momo or Orange Money.');
    }
    if (($paymentMethod === 'momo' || $paymentMethod === 'both')
        && ($details['momo_account_number'] === '' || $details['momo_account_name'] === '')) {
        throw new InvalidArgumentException('Please provide the Momo account number and account name.');
    }
    if (($paymentMethod === 'bank' || $paymentMethod === 'both')
        && ($details['bank_name'] === '' || $details['bank_account_number'] === '' || $details['bank_account_name'] === '')) {
        throw new InvalidArgumentException('Please provide the bank name, account number and account name.');
    }

    if ($paymentMethod !== 'momo' && $paymentMethod !== 'both') {
        $details['momo_provider'] = '';
        $details['momo_account_number'] = '';
        $details['momo_account_name'] = '';
    }
    if ($paymentMethod !== 'bank' && $paymentMethod !== 'both') {
        $details['bank_name'] = '';
        $details['bank_account_number'] = '';
        $details['bank_account_name'] = '';
    }

    return $details;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_suppliers'])) {
        $names = $_POST['names'] ?? [];
        $contact_infos = $_POST['contact_infos'] ?? [];
        $addresses = $_POST['addresses'] ?? [];
        $payment_methods = $_POST['payment_methods'] ?? [];
        $momo_providers = $_POST['momo_providers'] ?? [];
        $momo_account_numbers = $_POST['momo_account_numbers'] ?? [];
        $momo_account_names = $_POST['momo_account_names'] ?? [];
        $bank_names = $_POST['bank_names'] ?? [];
        $bank_account_numbers = $_POST['bank_account_numbers'] ?? [];
        $bank_account_names = $_POST['bank_account_names'] ?? [];

        $successCount = 0;
        $errors = [];

        for ($i = 0; $i < count($names); $i++) {
            $name = trim($names[$i]);
            $contact_info = trim($contact_infos[$i] ?? '');
            $address = trim($addresses[$i] ?? '');

            if ($name) {
                try {
                    $paymentMethod = $payment_methods[$i] ?? 'cash';
                    $paymentDetails = getSupplierPaymentDetails([
                        'momo_provider' => $momo_providers[$i] ?? '',
                        'momo_account_number' => $momo_account_numbers[$i] ?? '',
                        'momo_account_name' => $momo_account_names[$i] ?? '',
                        'bank_name' => $bank_names[$i] ?? '',
                        'bank_account_number' => $bank_account_numbers[$i] ?? '',
                        'bank_account_name' => $bank_account_names[$i] ?? '',
                    ], $paymentMethod);
                    $stmt = $pdo->prepare("
                        INSERT INTO suppliers (
                            name, contact_info, address, payment_method,
                            momo_provider, momo_account_number, momo_account_name,
                            bank_name, bank_account_number, bank_account_name
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    if ($stmt->execute([
                        $name,
                        $contact_info,
                        $address,
                        $paymentMethod,
                        $paymentDetails['momo_provider'],
                        $paymentDetails['momo_account_number'],
                        $paymentDetails['momo_account_name'],
                        $paymentDetails['bank_name'],
                        $paymentDetails['bank_account_number'],
                        $paymentDetails['bank_account_name'],
                    ])) {
                        $successCount++;
                    } else {
                        $errors[] = "Failed to add supplier: $name";
                    }
                } catch (InvalidArgumentException $e) {
                    $errors[] = "Error adding supplier '$name': " . $e->getMessage();
                } catch (PDOException $e) {
                    $errors[] = "Error adding supplier '$name': " . $e->getMessage();
                }
            } else {
                $errors[] = "Invalid data for supplier: $name (name is required)";
            }
        }

        if ($successCount > 0) {
            $message = "$successCount supplier(s) added successfully!";
            if (!empty($errors)) {
                $message .= " Some suppliers had errors: " . implode(", ", $errors);
            }
        } else {
            $error = "No suppliers were added. Errors: " . implode(", ", $errors);
        }
    } elseif (isset($_POST['edit_supplier'])) {
        $id = intval($_POST['id']);
        $name = trim($_POST['name']);
        $contact_info = trim($_POST['contact_info']);
        $address = trim($_POST['address']);

        if ($name) {
            try {
                $paymentMethod = $_POST['payment_method'] ?? 'cash';
                $paymentDetails = getSupplierPaymentDetails($_POST, $paymentMethod);
                $stmt = $pdo->prepare("
                    UPDATE suppliers SET
                        name = ?, contact_info = ?, address = ?, payment_method = ?,
                        momo_provider = ?, momo_account_number = ?, momo_account_name = ?,
                        bank_name = ?, bank_account_number = ?, bank_account_name = ?
                    WHERE id = ?
                ");
                if ($stmt->execute([
                    $name,
                    $contact_info,
                    $address,
                    $paymentMethod,
                    $paymentDetails['momo_provider'],
                    $paymentDetails['momo_account_number'],
                    $paymentDetails['momo_account_name'],
                    $paymentDetails['bank_name'],
                    $paymentDetails['bank_account_number'],
                    $paymentDetails['bank_account_name'],
                    $id,
                ])) {
                    $message = 'Supplier updated successfully!';
                } else {
                    $error = 'Failed to update supplier.';
                }
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        } else {
            $error = 'Please fill in the supplier name.';
        }
    } elseif (isset($_POST['delete_supplier'])) {
        $id = intval($_POST['id']);
        $stmt = $pdo->prepare("DELETE FROM suppliers WHERE id = ?");
        if ($stmt->execute([$id])) {
            $message = 'Supplier deleted successfully!';
        } else {
            $error = 'Failed to delete supplier.';
        }
    }
}

// Get all suppliers
$suppliers = $pdo->query("SELECT * FROM suppliers ORDER BY name")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Supplier Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<!-- Add Suppliers Form -->
<div class="card">
    <h3>Add New Suppliers</h3>
    <form method="POST" action="" id="suppliersForm">
        <h4>Suppliers <button type="button" onclick="addSupplierRow()" class="btn btn-secondary" style="font-size: 12px; padding: 5px 10px;">Add Another Supplier</button></h4>

        <div id="suppliersContainer">
            <div class="supplier-row" style="border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 5px;">
                <div style="display: flex; gap: 10px; align-items: end; flex-wrap: wrap;">
                    <div style="flex: 2; min-width: 200px;">
                        <label>Supplier Name:</label>
                        <input type="text" name="names[]" required>
                    </div>

                    <div style="flex: 2; min-width: 200px;">
                        <label>Contact Info:</label>
                        <input type="text" name="contact_infos[]" placeholder="Phone, email, etc.">
                    </div>

                    <div style="flex: 3; min-width: 250px;">
                        <label>Address:</label>
                        <textarea name="addresses[]" rows="2" placeholder="Full address"></textarea>
                    </div>

                    <div style="flex: 1; min-width: 160px;">
                        <label>Payment Method:</label>
                        <select name="payment_methods[]" class="payment-method" required>
                            <option value="cash">Cash</option>
                            <option value="momo">Momo</option>
                            <option value="bank">Bank</option>
                            <option value="both">Both</option>
                        </select>
                    </div>

                    <div style="flex: 0;">
                        <button type="button" onclick="removeSupplierRow(this)" class="btn btn-danger" style="font-size: 12px; padding: 5px 10px;">Remove</button>
                    </div>
                </div>
                <div class="payment-details" style="display: none; gap: 10px; flex-wrap: wrap; margin-top: 10px;">
                    <div class="momo-details" style="display: none; gap: 10px; flex-wrap: wrap; width: 100%;">
                        <div style="flex: 1; min-width: 200px;">
                            <label>Momo Provider:</label>
                            <select name="momo_providers[]">
                                <option value="">Select provider</option>
                                <option value="mtn_momo">MTN Momo</option>
                                <option value="orange_money">Orange Money</option>
                            </select>
                        </div>
                        <div style="flex: 1; min-width: 200px;">
                            <label>Momo Account Number:</label>
                            <input type="text" name="momo_account_numbers[]">
                        </div>
                        <div style="flex: 1; min-width: 200px;">
                            <label>Momo Account Name:</label>
                            <input type="text" name="momo_account_names[]">
                        </div>
                    </div>
                    <div class="bank-details" style="display: none; gap: 10px; flex-wrap: wrap; width: 100%;">
                        <div style="flex: 1; min-width: 200px;">
                            <label>Bank Name:</label>
                            <input type="text" name="bank_names[]">
                        </div>
                        <div style="flex: 1; min-width: 200px;">
                            <label>Bank Account Number:</label>
                            <input type="text" name="bank_account_numbers[]">
                        </div>
                        <div style="flex: 1; min-width: 200px;">
                            <label>Bank Account Name:</label>
                            <input type="text" name="bank_account_names[]">
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div style="margin-top: 20px;">
            <button type="submit" name="add_suppliers" class="btn btn-primary">Add Suppliers</button>
            <button type="button" onclick="clearSuppliersForm()" class="btn btn-secondary">Clear Form</button>
        </div>
    </form>
</div>

<!-- Suppliers List -->
<div class="card">
    <h3>Existing Suppliers</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Contact Info</th>
                <th>Address</th>
                <th>Payment Method</th>
                <th>Payment Account Details</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($suppliers as $supplier): ?>
            <tr>
                <td><?php echo $supplier['id']; ?></td>
                <td><?php echo htmlspecialchars($supplier['name']); ?></td>
                <td><?php echo htmlspecialchars($supplier['contact_info']); ?></td>
                <td><?php echo htmlspecialchars(substr($supplier['address'], 0, 50)); ?>...</td>
                <td><?php echo htmlspecialchars(ucfirst($supplier['payment_method'])); ?></td>
                <td>
                    <?php if ($supplier['payment_method'] === 'momo' || $supplier['payment_method'] === 'both'): ?>
                        Momo (<?php echo htmlspecialchars($supplier['momo_provider'] === 'mtn_momo' ? 'MTN Momo' : ($supplier['momo_provider'] === 'orange_money' ? 'Orange Money' : 'Provider not set')); ?>):
                        <?php echo htmlspecialchars($supplier['momo_account_name'] . ' (' . $supplier['momo_account_number'] . ')'); ?><br>
                    <?php endif; ?>
                    <?php if ($supplier['payment_method'] === 'bank' || $supplier['payment_method'] === 'both'): ?>
                        Bank: <?php echo htmlspecialchars($supplier['bank_name'] . ' — ' . $supplier['bank_account_name'] . ' (' . $supplier['bank_account_number'] . ')'); ?>
                    <?php endif; ?>
                    <?php if ($supplier['payment_method'] === 'cash'): ?>—<?php endif; ?>
                </td>
                <td>
                    <button
                        onclick='editSupplier(<?php echo json_encode([
                            $supplier['id'],
                            $supplier['name'],
                            $supplier['contact_info'],
                            $supplier['address'],
                            $supplier['payment_method'],
                            $supplier['momo_provider'],
                            $supplier['momo_account_number'],
                            $supplier['momo_account_name'],
                            $supplier['bank_name'],
                            $supplier['bank_account_number'],
                            $supplier['bank_account_name'],
                        ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'
                        class="btn btn-secondary">Edit</button>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="id" value="<?php echo $supplier['id']; ?>">
                        <button type="submit" name="delete_supplier" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete this supplier?')">Delete</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Edit Supplier Modal -->
<div id="editForm" style="display: none;" class="card">
    <h3>Edit Supplier</h3>
    <form method="POST" action="">
        <input type="hidden" id="edit_id" name="id">
        <div class="form-group">
            <label for="edit_name">Supplier Name:</label>
            <input type="text" id="edit_name" name="name" required>
        </div>

        <div class="form-group">
            <label for="edit_contact_info">Contact Info:</label>
            <input type="text" id="edit_contact_info" name="contact_info">
        </div>

        <div class="form-group">
            <label for="edit_address">Address:</label>
            <textarea id="edit_address" name="address"></textarea>
        </div>

        <div class="form-group">
            <label for="edit_payment_method">Payment Method:</label>
            <select id="edit_payment_method" name="payment_method" required>
                <option value="cash">Cash</option>
                <option value="momo">Momo</option>
                <option value="bank">Bank</option>
                <option value="both">Both</option>
            </select>
        </div>
        <div id="edit_momo_details" class="form-group" style="display: none;">
            <label for="edit_momo_provider">Momo Provider:</label>
            <select id="edit_momo_provider" name="momo_provider">
                <option value="">Select provider</option>
                <option value="mtn_momo">MTN Momo</option>
                <option value="orange_money">Orange Money</option>
            </select>
            <label for="edit_momo_account_number">Momo Account Number:</label>
            <input type="text" id="edit_momo_account_number" name="momo_account_number">
            <label for="edit_momo_account_name">Momo Account Name:</label>
            <input type="text" id="edit_momo_account_name" name="momo_account_name">
        </div>
        <div id="edit_bank_details" class="form-group" style="display: none;">
            <label for="edit_bank_name">Bank Name:</label>
            <input type="text" id="edit_bank_name" name="bank_name">
            <label for="edit_bank_account_number">Bank Account Number:</label>
            <input type="text" id="edit_bank_account_number" name="bank_account_number">
            <label for="edit_bank_account_name">Bank Account Name:</label>
            <input type="text" id="edit_bank_account_name" name="bank_account_name">
        </div>

        <button type="submit" name="edit_supplier" class="btn btn-primary">Update Supplier</button>
        <button type="button" onclick="cancelEdit()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<script>
function updateSupplierPaymentFields(row) {
    const method = row.querySelector('.payment-method').value;
    const momoDetails = row.querySelector('.momo-details');
    const bankDetails = row.querySelector('.bank-details');
    const momoProvider = row.querySelector('[name="momo_providers[]"]');
    const showMomo = method === 'momo' || method === 'both';
    const showBank = method === 'bank' || method === 'both';

    momoDetails.style.display = showMomo ? 'flex' : 'none';
    bankDetails.style.display = showBank ? 'flex' : 'none';
    row.querySelector('.payment-details').style.display = showMomo || showBank ? 'flex' : 'none';
    momoDetails.querySelectorAll('input').forEach(input => input.required = showMomo);
    momoProvider.required = showMomo;
    bankDetails.querySelectorAll('input').forEach(input => input.required = showBank);
}

function bindSupplierPaymentMethod(row) {
    const paymentMethod = row.querySelector('.payment-method');
    paymentMethod.addEventListener('change', function() {
        updateSupplierPaymentFields(row);
    });
}

document.querySelectorAll('#suppliersContainer .supplier-row').forEach(bindSupplierPaymentMethod);

document.getElementById('edit_payment_method').addEventListener('change', updateEditPaymentFields);

function updateEditPaymentFields() {
    const method = document.getElementById('edit_payment_method').value;
    const showMomo = method === 'momo' || method === 'both';
    const showBank = method === 'bank' || method === 'both';
    document.getElementById('edit_momo_details').style.display = showMomo ? 'block' : 'none';
    document.getElementById('edit_bank_details').style.display = showBank ? 'block' : 'none';
    document.getElementById('edit_momo_account_number').required = showMomo;
    document.getElementById('edit_momo_account_name').required = showMomo;
    document.getElementById('edit_momo_provider').required = showMomo;
    document.getElementById('edit_bank_account_number').required = showBank;
    document.getElementById('edit_bank_account_name').required = showBank;
    document.getElementById('edit_bank_name').required = showBank;
}

function addSupplierRow() {
    const container = document.getElementById('suppliersContainer');
    const firstRow = container.querySelector('.supplier-row');
    const newRow = firstRow.cloneNode(true);

    // Clear values in the new row
    const inputs = newRow.querySelectorAll('input');
    const textareas = newRow.querySelectorAll('textarea');
    inputs.forEach(input => input.value = '');
    textareas.forEach(textarea => textarea.value = '');
    newRow.querySelector('.payment-method').value = 'cash';
    newRow.querySelector('[name="momo_providers[]"]').value = '';
    bindSupplierPaymentMethod(newRow);
    updateSupplierPaymentFields(newRow);

    container.appendChild(newRow);
}

function removeSupplierRow(button) {
    const container = document.getElementById('suppliersContainer');
    const rows = container.querySelectorAll('.supplier-row');

    if (rows.length > 1) {
        button.closest('.supplier-row').remove();
    } else {
        alert('You must have at least one supplier.');
    }
}

function clearSuppliersForm() {
    if (confirm('Are you sure you want to clear the form?')) {
        document.getElementById('suppliersForm').reset();
        // Reset to single row
        const container = document.getElementById('suppliersContainer');
        const rows = container.querySelectorAll('.supplier-row');
        for (let i = 1; i < rows.length; i++) {
            rows[i].remove();
        }
        // Clear the first row values
        const firstRow = rows[0];
        const inputs = firstRow.querySelectorAll('input');
        const textareas = firstRow.querySelectorAll('textarea');
        inputs.forEach(input => input.value = '');
        textareas.forEach(textarea => textarea.value = '');
        updateSupplierPaymentFields(firstRow);
    }
}

function editSupplier(supplier) {
    const [id, name, contact_info, address, payment_method, momo_provider, momo_account_number, momo_account_name, bank_name, bank_account_number, bank_account_name] = supplier;
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_name').value = name;
    document.getElementById('edit_contact_info').value = contact_info;
    document.getElementById('edit_address').value = address;
    document.getElementById('edit_payment_method').value = payment_method;
    document.getElementById('edit_momo_provider').value = momo_provider || '';
    document.getElementById('edit_momo_account_number').value = momo_account_number;
    document.getElementById('edit_momo_account_name').value = momo_account_name;
    document.getElementById('edit_bank_name').value = bank_name;
    document.getElementById('edit_bank_account_number').value = bank_account_number;
    document.getElementById('edit_bank_account_name').value = bank_account_name;
    updateEditPaymentFields();
    document.getElementById('editForm').style.display = 'block';
    window.scrollTo(0, document.getElementById('editForm').offsetTop);
}

function cancelEdit() {
    document.getElementById('editForm').style.display = 'none';
}
</script>

<?php include '../includes/footer.php'; ?>