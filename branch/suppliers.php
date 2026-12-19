<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db = branch_db();
$message = '';
$error = '';

$db->exec("CREATE TABLE IF NOT EXISTS suppliers (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    contact_info VARCHAR(255) NULL,
    address TEXT NULL,
    payment_method ENUM('cash','momo','bank','both') NOT NULL DEFAULT 'cash',
    momo_provider VARCHAR(32) NULL,
    momo_account_number VARCHAR(100) NULL,
    momo_account_name VARCHAR(100) NULL,
    bank_name VARCHAR(100) NULL,
    bank_account_number VARCHAR(100) NULL,
    bank_account_name VARCHAR(100) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$supplierColumns = $db->query('SHOW COLUMNS FROM suppliers')->fetchAll(PDO::FETCH_COLUMN);
$supplierColumnDefinitions = [
    'payment_method' => "ENUM('cash','momo','bank','both') NOT NULL DEFAULT 'cash'",
    'momo_provider' => 'VARCHAR(32) NULL',
    'momo_account_number' => 'VARCHAR(100) NULL',
    'momo_account_name' => 'VARCHAR(100) NULL',
    'bank_name' => 'VARCHAR(100) NULL',
    'bank_account_number' => 'VARCHAR(100) NULL',
    'bank_account_name' => 'VARCHAR(100) NULL',
];
foreach ($supplierColumnDefinitions as $column => $definition) {
    if (!in_array($column, $supplierColumns, true)) {
        $db->exec("ALTER TABLE suppliers ADD COLUMN $column $definition");
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!branch_verify_csrf()) {
        $error = 'Session expired.';
    } else {
        $name = trim($_POST['name'] ?? '');
        $contact = trim($_POST['contact_info'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $paymentMethod = $_POST['payment_method'] ?? 'cash';
        $momoProvider = trim($_POST['momo_provider'] ?? '');
        $momoAccountNumber = trim($_POST['momo_account_number'] ?? '');
        $momoAccountName = trim($_POST['momo_account_name'] ?? '');
        $bankName = trim($_POST['bank_name'] ?? '');
        $bankAccountNumber = trim($_POST['bank_account_number'] ?? '');
        $bankAccountName = trim($_POST['bank_account_name'] ?? '');

        if ($name === '') {
            $error = 'Supplier name is required.';
        } elseif (!in_array($paymentMethod, ['cash', 'momo', 'bank', 'both'], true)) {
            $error = 'Please select a valid payment method.';
        } else {
            if (in_array($paymentMethod, ['momo', 'both'], true)
                && (!in_array($momoProvider, ['mtn_momo', 'orange_money'], true)
                    || $momoAccountNumber === ''
                    || $momoAccountName === '')) {
                $error = 'Complete the MoMo provider, account number and account name.';
            }
            if ($error === '' && in_array($paymentMethod, ['bank', 'both'], true)
                && ($bankName === '' || $bankAccountNumber === '' || $bankAccountName === '')) {
                $error = 'Complete the bank name, account number and account name.';
            }

            if ($error === '') {
                if (!in_array($paymentMethod, ['momo', 'both'], true)) {
                    $momoProvider = $momoAccountNumber = $momoAccountName = '';
                }
                if (!in_array($paymentMethod, ['bank', 'both'], true)) {
                    $bankName = $bankAccountNumber = $bankAccountName = '';
                }
                $stmt = $db->prepare("
                    INSERT INTO suppliers (
                        name, contact_info, address, payment_method,
                        momo_provider, momo_account_number, momo_account_name,
                        bank_name, bank_account_number, bank_account_name
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $name, $contact, $address, $paymentMethod,
                    $momoProvider, $momoAccountNumber, $momoAccountName,
                    $bankName, $bankAccountNumber, $bankAccountName
                ]);
                $message = 'Supplier added.';
            }
        }
    }
}

$rows = $db->query("
    SELECT id, name, contact_info, address, payment_method,
           momo_provider, momo_account_number, momo_account_name,
           bank_name, bank_account_number, bank_account_name
    FROM suppliers ORDER BY name
")->fetchAll();
$totalSuppliers = count($rows);
$paymentSummary = [];
foreach ($rows as $supplierRow) {
    $method = $supplierRow['payment_method'] ?: 'cash';
    $paymentSummary[$method] = ($paymentSummary[$method] ?? 0) + 1;
}

branch_page_header('Suppliers');
?>
<h2>Branch Suppliers</h2>
<?php if ($message): ?><div class="success-message"><?php echo branch_h($message); ?></div><?php endif; ?>
<?php if ($error): ?><div class="error-message"><?php echo branch_h($error); ?></div><?php endif; ?>
<div class="dashboard">
    <div class="card">
        <h3>Supplier Summary</h3>
        <p><strong>Total Suppliers:</strong> <?php echo number_format($totalSuppliers); ?></p>
        <?php foreach ($paymentSummary as $method => $count): ?>
            <p><?php echo branch_h(ucfirst($method)); ?>: <?php echo (int)$count; ?></p>
        <?php endforeach; ?>
    </div>
</div>

<div class="card">
    <h3>Add Supplier</h3>
    <form method="post" id="branchSupplierForm">
        <?php echo branch_csrf_field(); ?>
        <div class="sale-customer-grid">
            <div class="form-group"><label>Name</label><input name="name" required></div>
            <div class="form-group"><label>Contact Info</label><input name="contact_info" placeholder="Phone, email, etc."></div>
        </div>
        <div class="form-group"><label>Address</label><textarea name="address" rows="2"></textarea></div>
        <div class="form-group">
            <label>Payment Method</label>
            <select name="payment_method" id="payment_method" required>
                <option value="cash">Cash</option>
                <option value="momo">MoMo</option>
                <option value="bank">Bank</option>
                <option value="both">Both (MoMo and Bank)</option>
            </select>
        </div>

        <div id="momo_details" style="display:none;">
            <h4>MoMo Payment Information</h4>
            <div class="sale-customer-grid">
                <div class="form-group"><label>MoMo Provider</label><select name="momo_provider" id="momo_provider"><option value="">Select provider</option><option value="mtn_momo">MTN MoMo</option><option value="orange_money">Orange Money</option></select></div>
                <div class="form-group"><label>MoMo Account Number</label><input name="momo_account_number" id="momo_account_number"></div>
            </div>
            <div class="form-group"><label>MoMo Account Name</label><input name="momo_account_name" id="momo_account_name"></div>
        </div>

        <div id="bank_details" style="display:none;">
            <h4>Bank Payment Information</h4>
            <div class="sale-customer-grid">
                <div class="form-group"><label>Bank Name</label><input name="bank_name" id="bank_name"></div>
                <div class="form-group"><label>Bank Account Number</label><input name="bank_account_number" id="bank_account_number"></div>
            </div>
            <div class="form-group"><label>Bank Account Name</label><input name="bank_account_name" id="bank_account_name"></div>
        </div>
        <button class="btn btn-primary" type="submit">Save Supplier</button>
    </form>
</div>

<div class="card" style="margin-top:20px;">
    <h3>Suppliers</h3>
    <div style="overflow-x:auto;">
        <table class="table">
            <thead><tr><th>Name</th><th>Contact</th><th>Address</th><th>Payment Method</th><th>Payment Information</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><?php echo branch_h($row['name']); ?></td>
                    <td><?php echo branch_h($row['contact_info']); ?></td>
                    <td><?php echo branch_h($row['address']); ?></td>
                    <td><?php echo branch_h(ucfirst($row['payment_method'])); ?></td>
                    <td>
                        <?php if (in_array($row['payment_method'], ['momo', 'both'], true)): ?>
                            MoMo (<?php echo $row['momo_provider'] === 'mtn_momo' ? 'MTN MoMo' : ($row['momo_provider'] === 'orange_money' ? 'Orange Money' : 'Not set'); ?>): <?php echo branch_h($row['momo_account_name']); ?> — <?php echo branch_h($row['momo_account_number']); ?><br>
                        <?php endif; ?>
                        <?php if (in_array($row['payment_method'], ['bank', 'both'], true)): ?>
                            Bank: <?php echo branch_h($row['bank_name']); ?> — <?php echo branch_h($row['bank_account_name']); ?> (<?php echo branch_h($row['bank_account_number']); ?>)
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="5">No suppliers recorded.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const paymentMethod = document.getElementById('payment_method');
const momoDetails = document.getElementById('momo_details');
const bankDetails = document.getElementById('bank_details');
function updateSupplierPaymentDetails() {
    const value = paymentMethod.value;
    const showMomo = value === 'momo' || value === 'both';
    const showBank = value === 'bank' || value === 'both';
    momoDetails.style.display = showMomo ? 'block' : 'none';
    bankDetails.style.display = showBank ? 'block' : 'none';
    document.getElementById('momo_provider').required = showMomo;
    document.getElementById('momo_account_number').required = showMomo;
    document.getElementById('momo_account_name').required = showMomo;
    document.getElementById('bank_name').required = showBank;
    document.getElementById('bank_account_number').required = showBank;
    document.getElementById('bank_account_name').required = showBank;
}
paymentMethod.addEventListener('change', updateSupplierPaymentDetails);
updateSupplierPaymentDetails();
</script>
<?php branch_page_footer(); ?>
