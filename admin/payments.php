<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/action_audit.php';
require_once '../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($pdo);

$salaryPaymentColumns = [
    'payment_month' => 'VARCHAR(10) NULL',
    'total_working_days' => 'INT NULL',
    'days_worked' => 'INT NULL',
    'debts_advance' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    'paid_by' => 'INT NULL',
    'sanctions_fines' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    'incentives' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    'net_payable' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00'
];
$existingPaymentColumns = $pdo->query('SHOW COLUMNS FROM payments')->fetchAll(PDO::FETCH_COLUMN);
foreach ($salaryPaymentColumns as $column => $definition) {
    if (!in_array($column, $existingPaymentColumns, true)) {
        $pdo->exec("ALTER TABLE payments ADD COLUMN `$column` $definition");
    }
}
if (!in_array('validation_status', $existingPaymentColumns, true)) {
    $pdo->exec("ALTER TABLE payments ADD COLUMN validation_status ENUM('pending','received') NOT NULL DEFAULT 'received'");
}
if (!in_array('received_by', $existingPaymentColumns, true)) {
    $pdo->exec('ALTER TABLE payments ADD COLUMN received_by INT NULL');
}
if (!in_array('received_at', $existingPaymentColumns, true)) {
    $pdo->exec('ALTER TABLE payments ADD COLUMN received_at DATETIME NULL');
}

$pageTitle = 'Worker Payments';

$message = '';
$error = '';
$payerDisplayName = $_SESSION['username'] ?? '';

if (!empty($_SESSION['user_id'])) {
    $currentUser = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
    $currentUser->execute([$_SESSION['user_id']]);
    $fullName = trim((string)$currentUser->fetchColumn());
    if ($fullName !== '') {
        $payerDisplayName = $fullName;
    }
}

// Handle payment recording
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_payment'])) {
    $worker_id = intval($_POST['worker_id']);
    $amount = floatval($_POST['amount']);
    $payment_date = $_POST['payment_date'];
    $description = trim($_POST['description']);
    $payment_month = $_POST['payment_month'] ?? null;
    $total_working_days = !empty($_POST['total_working_days']) ? intval($_POST['total_working_days']) : null;
    $days_worked = !empty($_POST['days_worked']) ? intval($_POST['days_worked']) : null;
    $debts_advance = !empty($_POST['debts_advance']) ? floatval($_POST['debts_advance']) : 0;
    $incentives = !empty($_POST['incentives']) ? floatval($_POST['incentives']) : 0;
    $sanctions_fines = !empty($_POST['sanctions_fines']) ? floatval($_POST['sanctions_fines']) : 0;
    $net_payable = !empty($_POST['net_payable']) ? floatval($_POST['net_payable']) : 0;
    $paid_by = $_SESSION['user_id'] ?? null;

    if ($worker_id && $amount > 0 && $payment_date) {
        $stmt = $pdo->prepare("INSERT INTO payments (worker_id, amount, payment_date, description, payment_month, total_working_days, days_worked, debts_advance, paid_by, sanctions_fines, incentives, net_payable, validation_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')");
        if ($stmt->execute([$worker_id, $amount, $payment_date, $description, $payment_month, $total_working_days, $days_worked, $debts_advance, $paid_by, $sanctions_fines, $incentives, $net_payable])) {
            recordAction($pdo, 'Recorded payment', 'payment', (int) $pdo->lastInsertId(), 'Amount: ' . number_format($amount, 2) . ' XAF');
            $message = 'Payment recorded successfully!';
        } else {
            $error = 'Failed to record payment.';
        }
    } else {
        $error = 'Please fill in all required fields.';
    }
}

// Prefer a linked login account when duplicate worker rows share the same name.
$workerRows = $pdo->query("
    SELECT w.id, w.user_id, w.name, w.position, w.salary
    FROM workers w
    ORDER BY w.name, w.id
")->fetchAll();
$workersByName = [];
foreach ($workerRows as $workerRow) {
    $nameKey = mb_strtolower(trim($workerRow['name']), 'UTF-8');
    $workersByName[$nameKey][] = $workerRow;
}

$workers = [];
foreach ($workersByName as $sameNameWorkers) {
    $linkedWorkers = array_values(array_filter(
        $sameNameWorkers,
        static fn($workerRow) => !empty($workerRow['user_id'])
    ));
    if ($linkedWorkers) {
        array_push($workers, ...$linkedWorkers);
    } else {
        $workers[] = $sameNameWorkers[0];
    }
}
usort($workers, static fn($left, $right) => strcasecmp($left['name'], $right['name']));

// Get only salary payments (exclude all sales-related payments)
$payments = $pdo->query("
    SELECT p.*, w.name as worker_name, w.position
    FROM payments p
    JOIN workers w ON p.worker_id = w.id
    WHERE p.description NOT LIKE 'Payment approved%'
    AND p.description NOT LIKE 'Payment for Sale%'
    ORDER BY p.payment_date DESC
")->fetchAll();

// Get salary payment summary
$totalPayments = $pdo->query("SELECT SUM(amount) FROM payments WHERE description NOT LIKE 'Payment approved%' AND description NOT LIKE 'Payment for Sale%'")->fetchColumn() ?? 0;
$recentPayments = $pdo->query("SELECT COUNT(*) FROM payments WHERE payment_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND description NOT LIKE 'Payment approved%' AND description NOT LIKE 'Payment for Sale%'")->fetchColumn() ?? 0;
?>

<?php include '../includes/header.php'; ?>

<h2>Worker Payments</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
<div class="card" id="paymentFormCard">
    <h3>Record Payment</h3>
        <h3>Worker Salary Payment Summary</h3>
        <p><strong>Total Salary Paid:</strong> <?php echo number_format((float)$totalPayments, 2); ?> XAF</p>
        <p><strong>Salary Payments (Last 30 days):</strong> <?php echo $recentPayments; ?></p>

        <small style="color: #666; font-size: 12px; margin-top: 8px; display: block;">
            * This page manages worker salary payments only<br>
            * Sales-related payments are handled separately through the sales system
        </small>
    </div>
</div>

<!-- Record Payment Form -->
<div class="card">
    <h3>Record New Payment</h3>
    <form method="POST" action="">
        <div class="form-group">
            <label for="worker_id">Worker:</label>
            <select id="worker_id" name="worker_id" required onchange="updateSalaryAmount()">
                <option value="">Select Worker</option>
                <?php foreach ($workers as $worker): ?>
                    <option value="<?php echo $worker['id']; ?>" data-salary="<?php echo $worker['salary']; ?>">
                        <?php echo htmlspecialchars($worker['name']); ?> - <?php echo htmlspecialchars($worker['position']); ?> (Salary: <?php echo number_format($worker['salary'], 2); ?> XAF)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="payment_month">Payment Month:</label>
            <select id="payment_month" name="payment_month" required onchange="updateWorkingDays()">
                <option value="">Select Month</option>
                <option value="JAN">JAN</option>
                <option value="FEB">FEB</option>
                <option value="MAR">MAR</option>
                <option value="APR">APR</option>
                <option value="MAY">MAY</option>
                <option value="JUN">JUN</option>
                <option value="JUL">JUL</option>
                <option value="AUG">AUG</option>
                <option value="SEP">SEP</option>
                <option value="OCT">OCT</option>
                <option value="NOV">NOV</option>
                <option value="DEC">DEC</option>
            </select>
        </div>

        <div class="form-group">
            <label for="total_working_days">Total Working per Month:</label>
            <input type="number" id="total_working_days" name="total_working_days" min="0" readonly>
        </div>

        <div class="form-group">
            <label for="amount">Basic Salary:</label>
            <input type="number" id="amount" name="amount" step="0.01" min="0" required>
        </div>

        <div class="form-group">
            <label for="daily_salary">Daily Salary:</label>
            <input type="number" id="daily_salary" step="0.01" readonly>
        </div>

        <div class="form-group">
            <label for="days_worked">Number of Days the Worker Actually Came to Work:</label>
            <input type="number" id="days_worked" name="days_worked" min="0" onchange="calculateSalary()">
        </div>

        <div class="form-group">
            <label for="salary">Salary:</label>
            <input type="number" id="salary" name="salary" step="0.01" readonly>
        </div>

        <div class="form-group">
            <label for="incentives">Incentives:</label>
            <input type="number" id="incentives" name="incentives" step="0.01" min="0" value="0">
        </div>

        <div class="form-group">
            <label for="sanctions_fines">Sanctions/Fines:</label>
            <input type="number" id="sanctions_fines" name="sanctions_fines" step="0.01" min="0" value="0">
        </div>

        <div class="form-group">
            <label for="debts_advance">Debts/Advance Payment:</label>
            <input type="number" id="debts_advance" name="debts_advance" step="0.01" min="0" value="0">
        </div>

        <div class="form-group">
            <label for="net_payable">Net Payable Salary:</label>
            <input type="number" id="net_payable" name="net_payable" step="0.01" readonly>
        </div>

        <div class="form-group">
            <label for="payment_date">Payment Date:</label>
            <input type="date" id="payment_date" name="payment_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <div class="form-group">
            <label for="paid_by_display">The Person Paying (Name of Currently Logged In User):</label>
            <input type="text" id="paid_by_display" value="<?php echo htmlspecialchars($payerDisplayName, ENT_QUOTES, 'UTF-8'); ?>" readonly>
        </div>

        <div class="form-group">
            <label for="description">Description:</label>
            <textarea id="description" name="description" placeholder="Optional payment description"></textarea>
        </div>

        <button type="submit" name="record_payment" class="btn btn-primary">Record Payment</button>
    </form>
</div>

<!-- Payments History -->
<div class="card">
    <h3>Payment History</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Worker</th>
                <th>Payment Month</th>
                <th>Basic Salary</th>
                <th>Daily Salary</th>
                <th>Days Worked</th>
                <th>Salary</th>
                <th>Net Payable Salary</th>
                <th>Payment Date</th>
                <th>Paid By</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($payments as $payment): 
                $paidByUser = $pdo->prepare("SELECT username FROM users WHERE id = ?");
                $paidByUser->execute([$payment['paid_by'] ?? null]);
                $paidByName = $paidByUser->fetchColumn() ?: 'N/A';
                $dailySalary = 0;
                if (!empty($payment['total_working_days']) && $payment['total_working_days'] > 0) {
                    $workerSalary = $pdo->prepare("SELECT salary FROM workers WHERE id = ?");
                    $workerSalary->execute([$payment['worker_id']]);
                    $ws = $workerSalary->fetchColumn();
                    if ($ws) {
                        $dailySalary = $ws / $payment['total_working_days'];
                    }
                }
            ?>
            <tr>
                <td><?php echo $payment['id']; ?></td>
                <td><?php echo htmlspecialchars($payment['worker_name']); ?></td>
                <td><?php echo htmlspecialchars($payment['payment_month'] ?? ''); ?></td>
                <td><?php echo number_format((float)$payment['amount'], 2); ?> XAF</td>
                <td><?php echo number_format($dailySalary, 2); ?> XAF</td>
                <td><?php echo $payment['days_worked'] ?? ''; ?></td>
                <td><?php echo number_format((float)(($payment['days_worked'] ?? 0) * $dailySalary), 2); ?> XAF</td>
                <td><?php echo number_format((float)($payment['net_payable'] ?? 0), 2); ?> XAF</td>
                <td><?php echo date('Y-m-d', strtotime($payment['payment_date'])); ?></td>
                <td><?php echo htmlspecialchars($paidByName); ?></td>
                <td>
                    <span class="badge" style="background:#28a745;color:#fff;padding:4px 8px;border-radius:4px;">Paid</span>
                    <a href="payment_payslip.php?id=<?php echo (int) $payment['id']; ?>&amp;mode=print" target="_blank" rel="noopener" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px;">Print Payslip</a>
                    <a href="payment_payslip.php?id=<?php echo (int) $payment['id']; ?>&amp;mode=download" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px;">Download PDF</a>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
function updateSalaryAmount() {
    const workerSelect = document.getElementById('worker_id');
    const amountInput = document.getElementById('amount');
    const selectedOption = workerSelect.options[workerSelect.selectedIndex];

    if (selectedOption.value && selectedOption.getAttribute('data-salary')) {
        const salary = parseFloat(selectedOption.getAttribute('data-salary'));
        amountInput.value = salary.toFixed(2);
        calculateDailySalary();
    } else {
        amountInput.value = '';
        document.getElementById('daily_salary').value = '';
    }
    calculateNetPayable();
}

function updateWorkingDays() {
    const monthSelect = document.getElementById('payment_month');
    const workingDaysInput = document.getElementById('total_working_days');
    const month = monthSelect.value;
    
    if (['JAN', 'MAR', 'MAY', 'JUL', 'AUG', 'OCT', 'DEC'].includes(month)) {
        workingDaysInput.value = 23;
    } else if (['APR', 'JUN', 'SEP', 'NOV'].includes(month)) {
        workingDaysInput.value = 22;
    } else if (month === 'FEB') {
        workingDaysInput.value = 20;
    } else {
        workingDaysInput.value = '';
    }
    calculateDailySalary();
}

function calculateDailySalary() {
    const workerSelect = document.getElementById('worker_id');
    const workingDaysInput = document.getElementById('total_working_days');
    const dailySalaryInput = document.getElementById('daily_salary');
    const selectedOption = workerSelect.options[workerSelect.selectedIndex];
    
    if (selectedOption.value && selectedOption.getAttribute('data-salary') && workingDaysInput.value > 0) {
        const salary = parseFloat(selectedOption.getAttribute('data-salary'));
        const workingDays = parseFloat(workingDaysInput.value);
        const dailySalary = salary / workingDays;
        dailySalaryInput.value = dailySalary.toFixed(2);
    } else {
        dailySalaryInput.value = '';
    }
    calculateSalary();
}

function calculateSalary() {
    const daysWorked = parseFloat(document.getElementById('days_worked').value) || 0;
    const dailySalary = parseFloat(document.getElementById('daily_salary').value) || 0;
    document.getElementById('salary').value = (daysWorked * dailySalary).toFixed(2);
    calculateNetPayable();
}

function calculateNetPayable() {
    const salary = parseFloat(document.getElementById('salary').value) || 0;
    const incentives = parseFloat(document.getElementById('incentives').value) || 0;
    const sanctionsFines = parseFloat(document.getElementById('sanctions_fines').value) || 0;
    const debtsAdvance = parseFloat(document.getElementById('debts_advance').value) || 0;
    const netPayable = (salary + incentives) - (sanctionsFines + debtsAdvance);
    document.getElementById('net_payable').value = netPayable.toFixed(2);
}

// Initialize on page load in case a worker is pre-selected
document.addEventListener('DOMContentLoaded', function() {
    updateSalaryAmount();
    document.getElementById('payment_month').addEventListener('change', updateWorkingDays);
    document.getElementById('worker_id').addEventListener('change', function() {
        updateSalaryAmount();
        calculateDailySalary();
    });
    document.getElementById('total_working_days').addEventListener('input', calculateDailySalary);
    document.getElementById('days_worked').addEventListener('input', calculateSalary);
    document.getElementById('daily_salary').addEventListener('input', calculateSalary);
    document.getElementById('incentives').addEventListener('input', calculateNetPayable);
    document.getElementById('sanctions_fines').addEventListener('input', calculateNetPayable);
    document.getElementById('debts_advance').addEventListener('input', calculateNetPayable);
});
</script>

<?php include '../includes/footer.php'; ?>