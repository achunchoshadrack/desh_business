<?php
require_once '../includes/auth.php';
requireRole(['admin', 'cashier']);
require_once '../includes/db_connect.php';
require_once '../includes/action_audit.php';
require_once '../includes/expense_schema.php';
ensureExpenseSchema($pdo);

$pageTitle = 'Expense Management';

$message = '';
$error = '';
$expenseCsrfToken = $_SESSION['expense_csrf_token'] ?? bin2hex(random_bytes(32));
$_SESSION['expense_csrf_token'] = $expenseCsrfToken;

// Handle expense creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_expense'])) {
    $description = trim($_POST['description']);
    $paidTo = trim($_POST['paid_to'] ?? '');
    $amount = floatval($_POST['amount']);
    $category = trim($_POST['category']);
    $expense_date = $_POST['expense_date'];

    if ($description && $paidTo && $amount > 0 && $category && $expense_date) {
        $stmt = $pdo->prepare("INSERT INTO expenses (description, amount, category, expense_date, created_by, created_by_name, paid_to) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if ($stmt->execute([$description, $amount, $category, $expense_date, $_SESSION['user_id'], $_SESSION['username'] ?? 'Unknown', $paidTo])) {
            recordAction($pdo, 'Added expense', 'expense', (int) $pdo->lastInsertId(), $description);
            $message = 'Expense added successfully!';
        } else {
            $error = 'Failed to add expense.';
        }
    } else {
        $error = 'Please fill in all fields with valid data, including the receiver name.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_expense_paid'])) {
    $postedToken = $_POST['csrf_token'] ?? '';
    $expenseId = filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT);
    if (!is_string($postedToken) || !hash_equals($expenseCsrfToken, $postedToken)) {
        $error = 'Invalid session. Reload and try again.';
    } elseif (!$expenseId || $expenseId < 1) {
        $error = 'Invalid expense.';
    } else {
        $stmt = $pdo->prepare('UPDATE expenses SET is_paid = 1 WHERE id = ? AND is_paid = 0');
        $stmt->execute([$expenseId]);
        if ($stmt->rowCount() > 0) {
            $message = 'Expense marked as paid.';
        } else {
            $error = 'Expense was not found or is already paid.';
        }
    }
}

// Handle expense deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_expense'])) {
    if (!hasRole('admin')) {
        $error = 'Only administrators can delete expenses.';
    } else {
        $expense_id = intval($_POST['expense_id']);
        $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
        if ($stmt->execute([$expense_id])) {
            $message = 'Expense deleted successfully!';
        } else {
            $error = 'Failed to delete expense.';
        }
    }
}

// Get all expenses
$expenses = $pdo->query("SELECT e.*, COALESCE(e.created_by_name, u.username) AS creator_name FROM expenses e LEFT JOIN users u ON e.created_by = u.id ORDER BY e.expense_date DESC")->fetchAll();

// Get expense statistics
$expenseStats = $pdo->query("SELECT category, SUM(amount) as total FROM expenses GROUP BY category")->fetchAll(PDO::FETCH_KEY_PAIR);
$totalExpenses = array_sum($expenseStats);
?>

<?php include '../includes/header.php'; ?>

<h2>Expense Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>Expense Summary</h3>
        <p><strong>Total Expenses:</strong> <?php echo number_format($totalExpenses, 2); ?> XAF</p>
        <?php foreach ($expenseStats as $category => $total): ?>
            <p><strong><?php echo ucfirst($category); ?>:</strong> <?php echo number_format($total, 2); ?> XAF</p>
        <?php endforeach; ?>
    </div>
</div>

<!-- Add Expense Form -->
<div class="card">
    <h3>Add New Expense</h3>
    <form method="POST" action="">
        <div class="form-group">
            <label for="description">Description:</label>
            <input type="text" id="description" name="description" required placeholder="Enter expense description">
        </div>

        <div class="form-group">
            <label for="paid_to">Paid To (Receiver):</label>
            <input type="text" id="paid_to" name="paid_to" required placeholder="Enter receiver name">
        </div>

        <div class="form-group">
            <label for="amount">Amount (XAF):</label>
            <input type="number" id="amount" name="amount" step="0.01" min="0" required placeholder="Enter amount in XAF">
        </div>

        <div class="form-group">
            <label for="category">Category:</label>
            <select id="category" name="category" required>
                <option value="">Select Category</option>
                <option value="utilities">Utilities</option>
                <option value="rent">Rent</option>
                <option value="supplies">Supplies</option>
                <option value="maintenance">Maintenance</option>
                <option value="transportation">Transportation</option>
                <option value="marketing">Marketing</option>
                <option value="other">Other</option>
            </select>
        </div>

        <div class="form-group">
            <label for="expense_date">Expense Date:</label>
            <input type="date" id="expense_date" name="expense_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <button type="submit" name="add_expense" class="btn btn-primary">Add Expense</button>
    </form>
</div>

<!-- Expenses List -->
<div class="card">
    <h3>All Expenses</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Description</th>
                <th>Category</th>
                <th>Amount</th>
                <th>Date</th>
                <th>Created By</th>
                <th>Payment Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($expenses as $expense): ?>
            <tr>
                <td><?php echo $expense['id']; ?></td>
                <td><?php echo htmlspecialchars($expense['description']); ?></td>
                <td><?php echo ucfirst($expense['category']); ?></td>
                <td><?php echo number_format($expense['amount'], 2); ?> XAF</td>
                <td><?php echo date('Y-m-d', strtotime($expense['expense_date'])); ?></td>
                <td><?php echo htmlspecialchars($expense['creator_name'] ?? 'Unknown'); ?></td>
                <td><?php echo (int)$expense['is_paid'] === 1 ? 'Paid' : 'Unpaid'; ?></td>
                <td>
                    <a href="../generate_expense_receipt.php?expense_id=<?php echo (int)$expense['id']; ?>" class="btn btn-primary" style="font-size: 12px; padding: 4px 8px;">Download PDF</a>
                    <a href="../generate_expense_receipt.php?expense_id=<?php echo (int)$expense['id']; ?>&amp;preview=1" target="_blank" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px;">Print Receipt</a>
                    <?php if (!(int)$expense['is_paid']): ?>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="expense_id" value="<?php echo (int)$expense['id']; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($expenseCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                        <button type="submit" name="mark_expense_paid" class="btn btn-success" style="font-size: 12px; padding: 4px 8px;">Mark as Paid</button>
                    </form>
                    <?php endif; ?>
                    <?php if (hasRole('admin')): ?>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="expense_id" value="<?php echo $expense['id']; ?>">
                        <button type="submit" name="delete_expense" class="btn btn-danger" style="font-size: 12px; padding: 4px 8px;" onclick="return confirm('Are you sure you want to delete this expense?')">Delete</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php include '../includes/footer.php'; ?>