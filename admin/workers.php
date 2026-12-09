<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';

$pageTitle = 'Worker Management';

$message = '';
$error = '';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_worker'])) {
        $name = trim($_POST['name']);
        $position = trim($_POST['position']);
        $salary = floatval($_POST['salary']);
        $hire_date = $_POST['hire_date'];
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($name && $position) {
            $pdo->beginTransaction();
            try {
                // Insert worker
                $stmt = $pdo->prepare("INSERT INTO workers (name, position, salary, hire_date) VALUES (?, ?, ?, ?)");
                $stmt->execute([$name, $position, $salary, $hire_date]);
                $worker_id = $pdo->lastInsertId();

                // Create user account if username and password provided
                if (!empty($username) && !empty($password)) {
                    // Check if username already exists
                    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
                    $stmt->execute([$username]);
                    if ($stmt->fetch()) {
                        throw new Exception('Username already exists');
                    }

                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("INSERT INTO users (username, password, email, role) VALUES (?, ?, ?, 'worker')");
                    $stmt->execute([$username, $hashedPassword, $username . '@deshbusiness.com']); // Default email

                    $user_id = $pdo->lastInsertId();

                    // Link user to worker
                    $stmt = $pdo->prepare("UPDATE workers SET user_id = ? WHERE id = ?");
                    $stmt->execute([$user_id, $worker_id]);
                }

                $pdo->commit();
                $message = 'Worker added successfully!' . (!empty($username) ? ' Login credentials created.' : '');
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = 'Failed to add worker: ' . $e->getMessage();
            }
        } else {
            $error = 'Please fill in required fields.';
        }
    } elseif (isset($_POST['edit_worker'])) {
        $id = intval($_POST['id']);
        $name = trim($_POST['name']);
        $position = trim($_POST['position']);
        $salary = floatval($_POST['salary']);
        $hire_date = $_POST['hire_date'];

        if ($name && $position) {
            $stmt = $pdo->prepare("UPDATE workers SET name = ?, position = ?, salary = ?, hire_date = ? WHERE id = ?");
            if ($stmt->execute([$name, $position, $salary, $hire_date, $id])) {
                $message = 'Worker updated successfully!';
            } else {
                $error = 'Failed to update worker.';
            }
        } else {
            $error = 'Please fill in required fields.';
        }
    } elseif (isset($_POST['delete_worker'])) {
        $id = intval($_POST['id']);
        $stmt = $pdo->prepare("DELETE FROM workers WHERE id = ?");
        if ($stmt->execute([$id])) {
            $message = 'Worker deleted successfully!';
        } else {
            $error = 'Failed to delete worker.';
        }
    }
}

// Get all workers with user account info
$workers = $pdo->query("SELECT w.*, u.username FROM workers w LEFT JOIN users u ON w.user_id = u.id ORDER BY w.name")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Worker Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<!-- Add Worker Form -->
<div class="card">
    <h3>Add New Worker</h3>
    <form method="POST" action="">
        <div class="form-group">
            <label for="name">Full Name:</label>
            <input type="text" id="name" name="name" required>
        </div>

        <div class="form-group">
            <label for="position">Position:</label>
            <input type="text" id="position" name="position" required>
        </div>

        <div class="form-group">
            <label for="salary">Salary:</label>
            <input type="number" id="salary" name="salary" step="0.01" min="0">
        </div>

        <div class="form-group">
            <label for="hire_date">Hire Date:</label>
            <input type="date" id="hire_date" name="hire_date" value="<?php echo date('Y-m-d'); ?>" required>
        </div>

        <div style="background-color: #f8f9fa; padding: 15px; border-radius: 5px; margin-bottom: 15px;">
            <h4 style="margin-top: 0; color: #666;">Optional: Create Login Account</h4>
            <p style="margin-bottom: 10px; font-size: 14px; color: #666;">Fill these fields to create login credentials for the worker.</p>

            <div class="form-group">
                <label for="username">Username (optional):</label>
                <input type="text" id="username" name="username" placeholder="Leave empty if not creating account">
            </div>

            <div class="form-group">
                <label for="password">Password (optional):</label>
                <input type="password" id="password" name="password" placeholder="Leave empty if not creating account">
            </div>
        </div>

        <button type="submit" name="add_worker" class="btn btn-primary">Add Worker</button>
    </form>
</div>

<!-- Workers List -->
<div class="card">
    <h3>Existing Workers</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Name</th>
                <th>Position</th>
                <th>Salary</th>
                <th>Hire Date</th>
                <th>Login Access</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($workers as $worker): ?>
            <tr>
                <td><?php echo $worker['id']; ?></td>
                <td><?php echo htmlspecialchars($worker['name']); ?></td>
                <td><?php echo htmlspecialchars($worker['position']); ?></td>
                <td>$<?php echo number_format($worker['salary'], 2); ?></td>
                <td><?php echo date('Y-m-d', strtotime($worker['hire_date'])); ?></td>
                <td>
                    <?php if ($worker['user_id']): ?>
                        <span style="color: green;">✓ Has Account</span>
                    <?php else: ?>
                        <span style="color: orange;">✗ No Account</span>
                    <?php endif; ?>
                </td>
                <td>
                    <button onclick="editWorker(<?php echo $worker['id']; ?>, '<?php echo addslashes($worker['name']); ?>', '<?php echo addslashes($worker['position']); ?>', <?php echo $worker['salary']; ?>, '<?php echo $worker['hire_date']; ?>')" class="btn btn-secondary">Edit</button>
                    <form method="POST" action="" style="display: inline;">
                        <input type="hidden" name="id" value="<?php echo $worker['id']; ?>">
                        <button type="submit" name="delete_worker" class="btn btn-danger" onclick="return confirm('Are you sure you want to delete this worker?')">Delete</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<!-- Edit Worker Modal -->
<div id="editForm" style="display: none;" class="card">
    <h3>Edit Worker</h3>
    <form method="POST" action="">
        <input type="hidden" id="edit_id" name="id">
        <div class="form-group">
            <label for="edit_name">Full Name:</label>
            <input type="text" id="edit_name" name="name" required>
        </div>

        <div class="form-group">
            <label for="edit_position">Position:</label>
            <input type="text" id="edit_position" name="position" required>
        </div>

        <div class="form-group">
            <label for="edit_salary">Salary:</label>
            <input type="number" id="edit_salary" name="salary" step="0.01" min="0">
        </div>

        <div class="form-group">
            <label for="edit_hire_date">Hire Date:</label>
            <input type="date" id="edit_hire_date" name="hire_date" required>
        </div>

        <button type="submit" name="edit_worker" class="btn btn-primary">Update Worker</button>
        <button type="button" onclick="cancelEdit()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<script>
function editWorker(id, name, position, salary, hire_date) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_name').value = name;
    document.getElementById('edit_position').value = position;
    document.getElementById('edit_salary').value = salary;
    document.getElementById('edit_hire_date').value = hire_date;
    document.getElementById('editForm').style.display = 'block';
    window.scrollTo(0, document.getElementById('editForm').offsetTop);
}

function cancelEdit() {
    document.getElementById('editForm').style.display = 'none';
}
</script>

<?php include '../includes/footer.php'; ?>