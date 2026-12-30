<?php
require_once '../includes/auth.php';
requireRole('admin');
require_once '../includes/db_connect.php';
require_once '../includes/mailer.php';
require_once '../includes/customer_account_helper.php';

$pageTitle = 'User Management';
ensureCustomerEmailIsOptional($pdo);

// Ensure status column
try { $pdo->exec("ALTER TABLE users ADD COLUMN status VARCHAR(10) DEFAULT 'active'"); } catch(Exception $e){}

$message = '';
$error = '';

// Handle multiple user creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_users']) && isAccountCreatingAdmin()) {
    $usernames = $_POST['usernames'] ?? [];
    $emails = $_POST['emails'] ?? [];
    $passwords = $_POST['passwords'] ?? [];
    $roles = $_POST['roles'] ?? [];
    $positions = $_POST['positions'] ?? [];
    $salaries = $_POST['salaries'] ?? [];
    $fullNames = $_POST['full_names'] ?? [];
    $idNumbers = $_POST['id_numbers'] ?? [];
    $addresses = $_POST['addresses'] ?? [];

    $createdCount = 0;
    $errors = [];

    for ($i = 0; $i < count($usernames); $i++) {
        $username = trim($usernames[$i]);
        $email = trim($emails[$i]);
        $password = $passwords[$i];
        $role = $roles[$i];
        $salary = isset($salaries[$i]) ? floatval($salaries[$i]) : 0;
        $position = isset($positions[$i]) ? trim($positions[$i]) : '';
        $fullName = trim($fullNames[$i] ?? '');
        $idNumber = trim($idNumbers[$i] ?? '');
        $address = trim($addresses[$i] ?? '');

        if (empty($username) || ($email === '' && $role !== 'customer') || empty($password) || !isValidUserRole($role)) {
            $errors[] = "User " . ($i + 1) . ": Please fill in all required fields.";
            continue;
        }

        // Check if username or email already exists
        $duplicateQuery = $email === ''
            ? "SELECT id FROM users WHERE username = ?"
            : "SELECT id FROM users WHERE username = ? OR email = ?";
        $stmt = $pdo->prepare($duplicateQuery);
        $stmt->execute($email === '' ? [$username] : [$username, $email]);
        if ($stmt->fetch()) {
            $errors[] = "User " . ($i + 1) . ": Username or email already exists.";
            continue;
        }

        $pdo->beginTransaction();
        try {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (username, password, email, role, full_name, id_number, address) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$username, $hashedPassword, $email !== '' ? $email : null, $role, $fullName, $idNumber, $address]);
            $user_id = $pdo->lastInsertId();

            // For employee roles, create a worker record
            if (isAdminRole($role) || in_array($role, ['worker', 'sales_agent', 'production_manager', 'production_sales_delivery_manager', 'cashier'], true)) {
                if ($salary <= 0) {
                    throw new Exception('Salary is required for this role.');
                }

                // Set default position if not provided
                if (empty($position)) {
                    switch($role) {
                        case 'admin':
                            $position = 'Administrator';
                            break;
                        case 'boss_ceo':
                            $position = 'BOSS (CEO)';
                            break;
                        case 'secretary':
                            $position = 'Secretary';
                            break;
                        case 'production_manager':
                            $position = 'Production Manager';
                            break;
                        case 'production_sales_delivery_manager':
                            $position = 'Production / Sales Delivery Manager';
                            break;
                        case 'cashier':
                            $position = 'Cashier';
                            break;
                        case 'worker':
                            $position = 'Worker';
                            break;
                        case 'sales_agent':
                            $position = 'Sales Agent';
                            break;
                        default:
                            $position = 'Employee';
                    }
                }

                $stmt = $pdo->prepare("INSERT INTO workers (user_id, name, position, salary, hire_date) VALUES (?, ?, ?, ?, CURDATE())");
                $stmt->execute([$user_id, $fullName !== '' ? $fullName : $username, $position, $salary]);
            }

            $pdo->commit();
            $createdCount++;
        } catch (Exception $e) {
            $pdo->rollBack();
            $errors[] = "User " . ($i + 1) . ": Failed to create user - " . $e->getMessage();
        }
    }

    if ($createdCount > 0) {
        $message = $createdCount . ' user(s) created successfully!';
    }
    if (!empty($errors)) {
        $error = implode('<br>', $errors);
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_users'])) {
    $error = 'Only an administrator can create accounts.';
}

// Handle user update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_user'])) {
    $user_id = intval($_POST['user_id']);
    $username = trim($_POST['username']);
    $email = trim($_POST['email']);
    $role = $_POST['role'];
    $salary = isset($_POST['salary']) ? floatval($_POST['salary']) : 0;
    $position = isset($_POST['position']) ? trim($_POST['position']) : '';

    if (isValidUserRole($role) && isAdminRole($role) && !isAccountCreatingAdmin()) {
        $error = 'Only an administrator can assign admin-level roles.';
    } elseif ($username && ($email !== '' || $role === 'customer') && isValidUserRole($role)) {
        // Check if username or email already exists (excluding current user)
        $duplicateQuery = $email === ''
            ? "SELECT id FROM users WHERE username = ? AND id != ?"
            : "SELECT id FROM users WHERE (username = ? OR email = ?) AND id != ?";
        $stmt = $pdo->prepare($duplicateQuery);
        $stmt->execute($email === '' ? [$username, $user_id] : [$username, $email, $user_id]);
        if ($stmt->fetch()) {
            $error = 'Username or email already exists.';
        } else {
            $pdo->beginTransaction();
            try {
                // Update user record
                $stmt = $pdo->prepare("UPDATE users SET username = ?, email = ?, role = ? WHERE id = ?");
                $stmt->execute([$username, $email !== '' ? $email : null, $role, $user_id]);

                // Handle worker record
                if (isAdminRole($role) || in_array($role, ['worker', 'sales_agent', 'production_manager', 'production_sales_delivery_manager', 'cashier'], true)) {
                    if ($salary <= 0) {
                        throw new Exception('Salary is required for this role.');
                    }

                    // Set default position if not provided
                    if (empty($position)) {
                        switch($role) {
                            case 'admin':
                                $position = 'Administrator';
                                break;
                            case 'boss_ceo':
                                $position = 'BOSS (CEO)';
                                break;
                            case 'secretary':
                                $position = 'Secretary';
                                break;
                            case 'production_manager':
                                $position = 'Production Manager';
                                break;
                            case 'production_sales_delivery_manager':
                                $position = 'Production / Sales Delivery Manager';
                                break;
                            case 'cashier':
                                $position = 'Cashier';
                                break;
                            case 'worker':
                                $position = 'Worker';
                                break;
                            case 'sales_agent':
                                $position = 'Sales Agent';
                                break;
                            default:
                                $position = 'Employee';
                        }
                    }

                    // Check if worker record exists
                    $stmt = $pdo->prepare("SELECT id FROM workers WHERE user_id = ?");
                    $stmt->execute([$user_id]);
                    $worker = $stmt->fetch();

                    if ($worker) {
                        // Update existing worker record
                        $stmt = $pdo->prepare("UPDATE workers SET name = ?, position = ?, salary = ? WHERE user_id = ?");
                        $stmt->execute([$username, $position, $salary, $user_id]);
                    } else {
                        // Create new worker record
                        $stmt = $pdo->prepare("INSERT INTO workers (user_id, name, position, salary, hire_date) VALUES (?, ?, ?, ?, CURDATE())");
                        $stmt->execute([$user_id, $username, $position, $salary]);
                    }
                } else {
                    // Remove worker record if role changed to customer
                    $stmt = $pdo->prepare("DELETE FROM workers WHERE user_id = ?");
                    $stmt->execute([$user_id]);
                }

                $pdo->commit();
                $message = 'User updated successfully!';
            } catch (Exception $e) {
                $pdo->rollBack();
                $error = 'Failed to update user: ' . $e->getMessage();
            }
        }
    } else {
        $error = 'Please fill in all fields and choose a valid role.';
    }
}

// Handle administrator password reset
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_password'])) {
    $user_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $password = $_POST['new_password'] ?? '';
    $passwordConfirmation = $_POST['confirm_password'] ?? '';

    if (!$user_id || !is_string($password) || strlen($password) < 6) {
        $error = 'Choose a password with at least 6 characters.';
    } elseif (!is_string($passwordConfirmation) || $password !== $passwordConfirmation) {
        $error = 'The password confirmation does not match.';
    } else {
        $stmt = $pdo->prepare('UPDATE users SET password = ?, otp_code = NULL, otp_expiry = NULL WHERE id = ?');
        if ($stmt->execute([password_hash($password, PASSWORD_DEFAULT), $user_id]) && $stmt->rowCount() > 0) {
            $message = 'Password reset successfully.';
        } else {
            $error = 'Unable to reset the password for the selected user.';
        }
    }
}

// Handle user deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    $user_id = intval($_POST['user_id']);
    $current_user_id = $_SESSION['user_id'];

    if ($user_id !== (int)$current_user_id) { // Prevent deleting own account
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("UPDATE workers SET user_id = NULL WHERE user_id = ?");
            $stmt->execute([$user_id]);

            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$user_id]);

            $pdo->commit();
            $message = 'User deleted successfully!';
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Failed to delete user: ' . $e->getMessage();
        }
    } else {
        $error = 'You cannot delete your own account.';
    }
}

// Handle toggle active/inactive
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_status'])) {
    $user_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
    $new_status = ($_POST['new_status'] ?? '') === 'active' ? 'active' : 'inactive';
    if (!$user_id || $user_id === (int)$_SESSION['user_id']) {
        $error = 'You cannot change your own account status.';
    } else {
        $targetStmt = $pdo->prepare('SELECT role FROM users WHERE id = ?');
        $targetStmt->execute([$user_id]);
        $targetUser = $targetStmt->fetch();

        if (!$targetUser) {
            $error = 'User not found.';
        } elseif ($targetUser['role'] === 'admin' && ($_SESSION['role'] ?? '') !== 'boss_ceo') {
            $error = 'Only the BOSS (CEO) can change an administrator account status.';
        } else {
            if ($new_status === 'inactive') {
                $stmt = $pdo->prepare("UPDATE users SET status = 'inactive', otp_code = NULL, otp_expiry = NULL WHERE id = ?");
            } else {
                $stmt = $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ?");
            }
            if ($stmt->execute([$user_id]) && $stmt->rowCount() > 0) {
                $message = 'User status updated.';
            } else {
                $error = 'Failed to update status.';
            }
        }
    }
}

$users = $pdo->query("
    SELECT u.id, u.username, u.email, u.role, u.created_at, u.status, w.salary, w.position
    FROM users u
    LEFT JOIN workers w ON u.id = w.user_id
    ORDER BY u.created_at DESC
")->fetchAll();

// Get user statistics
$userStats = $pdo->query("SELECT role, COUNT(*) as count FROM users GROUP BY role")->fetchAll(PDO::FETCH_KEY_PAIR);
?>

<?php include '../includes/header.php'; ?>

<h2>User Management</h2>

<?php if ($message): ?>
    <div class="success-message"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>
<?php if ($error): ?>
    <div class="error-message"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>

<div class="dashboard">
    <div class="card">
        <h3>User Statistics</h3>
        <p><strong>Total Users:</strong> <?php echo array_sum($userStats); ?></p>
        <p><strong>Admins:</strong> <?php echo $userStats['admin'] ?? 0; ?></p>
        <p><strong>BOSS (CEO):</strong> <?php echo $userStats['boss_ceo'] ?? 0; ?></p>
        <p><strong>Secretaries:</strong> <?php echo $userStats['secretary'] ?? 0; ?></p>
        <p><strong>Production Managers:</strong> <?php echo $userStats['production_manager'] ?? 0; ?></p>
        <p><strong>Production / Sales Delivery Managers:</strong> <?php echo $userStats['production_sales_delivery_manager'] ?? 0; ?></p>
        <p><strong>Cashiers:</strong> <?php echo $userStats['cashier'] ?? 0; ?></p>
        <p><strong>Workers:</strong> <?php echo $userStats['worker'] ?? 0; ?></p>
        <p><strong>Sales Agents:</strong> <?php echo $userStats['sales_agent'] ?? 0; ?></p>
        <p><strong>Customers:</strong> <?php echo $userStats['customer'] ?? 0; ?></p>
    </div>
</div>

<!-- Create Users Form -->
<?php if (isAccountCreatingAdmin()): ?>
<div class="card">
    <h3>Create New Users</h3>
    <form method="POST" action="" id="usersForm">
        <h4>Users <button type="button" onclick="addUserRow()" class="btn btn-secondary" style="font-size: 12px; padding: 5px 10px;">Add User</button></h4>

        <div id="usersContainer">
            <div class="user-row" style="border: 1px solid #ddd; padding: 15px; margin-bottom: 10px; border-radius: 5px;">
                <div style="display: flex; gap: 10px; align-items: start; flex-wrap: wrap;">
                    <div style="flex: 1; min-width: 150px;">
                        <label>Username:</label><br>
                        <input type="text" name="usernames[]" required>
                    </div>
                    <div style="flex: 1; min-width: 200px;">
                        <label>Email (not required for customers):</label><br>
                        <input type="email" name="emails[]" required>
                    </div>
                    <div style="flex: 1; min-width: 150px;">
                        <label>Password:</label><br>
                        <div style="position: relative;">
                            <input type="password" name="passwords[]" required minlength="6" style="width: 100%; padding-right: 35px;">
                            <span onclick="togglePasswordInput(this)" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); cursor: pointer;">👁️</span>
                        </div>
                    </div>
                    <div style="flex: 1; min-width: 150px;">
                        <label>Role:</label><br>
                        <select name="roles[]" required class="no-searchable" onchange="toggleSalaryFields(this); toggleCustomerEmail(this)">
                            <option value="">Select Role</option>
                            <option value="admin">Administrator</option>
                            <option value="boss_ceo">BOSS (CEO)</option>
                            <option value="secretary">Secretary</option>
                            <option value="production_manager">Production Manager</option>
                            <option value="production_sales_delivery_manager">Production / Sales Delivery Manager</option>
                            <option value="cashier">Cashier</option>
                            <option value="worker">Worker</option>
                            <option value="sales_agent">Sales Agent</option>
                            <option value="customer">Customer</option>
                        </select>
                    </div>
                    <div style="flex: 0;">
                        <button type="button" onclick="removeUserRow(this)" class="btn btn-danger" style="font-size: 12px; padding: 5px 10px;">Remove</button>
                    </div>
                </div>
                <div style="display: flex; gap: 10px; align-items: start; flex-wrap: wrap; margin-top: 10px;">
                    <div style="flex: 1; min-width: 180px;">
                        <label>Full Name:</label><br>
                        <input type="text" name="full_names[]" autocomplete="name">
                    </div>
                    <div style="flex: 1; min-width: 180px;">
                        <label>ID Card Number:</label><br>
                        <input type="text" name="id_numbers[]" autocomplete="off">
                    </div>
                    <div style="flex: 1; min-width: 220px;">
                        <label>Address:</label><br>
                        <input type="text" name="addresses[]" autocomplete="street-address">
                    </div>
                        <div style="flex: 1; min-width: 180px;">
                            <label>Base Salary (XAF):</label><br>
                            <input type="number" name="salaries[]" step="0.01" min="0" placeholder="Monthly base salary">
                        </div>
                </div>
                <div class="salary-fields" style="display: none; margin-top: 10px;">
                    <div style="display: flex; gap: 10px; align-items: start; flex-wrap: wrap;">
                        <div style="flex: 1; min-width: 200px;">
                            <label>Position:</label><br>
                            <select name="positions[]">
                                <option value="">Select Position</option>
                                <option value="Administrator">Administrator</option>
                                <option value="BOSS (CEO)">BOSS (CEO)</option>
                                <option value="Secretary">Secretary</option>
                                <option value="Production Manager">Production Manager</option>
                                <option value="Production / Sales Delivery Manager">Production / Sales Delivery Manager</option>
                                <option value="Cashier">Cashier</option>
                                <option value="Production Supervisor">Production Supervisor</option>
                                <option value="Quality Control Inspector">Quality Control Inspector</option>
                                <option value="Warehouse Manager">Warehouse Manager</option>
                                <option value="Inventory Clerk">Inventory Clerk</option>
                                <option value="Sales Representative">Sales Representative</option>
                                <option value="Customer Service Agent">Customer Service Agent</option>
                                <option value="Accountant">Accountant</option>
                                <option value="HR Manager">HR Manager</option>
                                <option value="Maintenance Technician">Maintenance Technician</option>
                                <option value="Security Guard">Security Guard</option>
                                <option value="Driver">Driver</option>
                                <option value="Cleaner">Cleaner</option>
                                <option value="Worker">Worker</option>
                                <option value="Sales Agent">Sales Agent</option>
                                <option value="Assistant">Assistant</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <button type="submit" name="create_users" class="btn btn-primary">Create Users</button>
        <button type="button" onclick="clearUsersForm()" class="btn btn-secondary">Clear Form</button>
    </form>
</div>
<?php endif; ?>

<!-- Edit User Form -->
<div id="editForm" style="display: none;" class="card">
    <h3>Edit User</h3>
    <form method="POST" action="">
        <input type="hidden" id="edit_user_id" name="user_id">
        <div class="form-group">
            <label for="edit_username">Username:</label>
            <input type="text" id="edit_username" name="username" required>
        </div>

        <div class="form-group">
            <label for="edit_email">Email (not required for customers):</label>
            <input type="email" id="edit_email" name="email" required>
        </div>

        <div class="form-group">
            <label for="edit_role">Role:</label>
            <select id="edit_role" name="role" required class="no-searchable" onchange="toggleEditSalaryFields(); toggleEditCustomerEmail()">
                <option value="">Select Role</option>
                <option value="admin">Administrator</option>
                <option value="boss_ceo">BOSS (CEO)</option>
                <option value="secretary">Secretary</option>
                <option value="production_manager">Production Manager</option>
                <option value="production_sales_delivery_manager">Production / Sales Delivery Manager</option>
                <option value="cashier">Cashier</option>
                <option value="worker">Worker</option>
                <option value="sales_agent">Sales Agent</option>
                <option value="customer">Customer</option>
            </select>
        </div>

        <!-- Salary and Position fields (shown for admin, worker, production_manager) -->
        <div id="editSalaryFields" style="display: none;">
            <div class="form-group">
                <label for="edit_position">Position/Job Title:</label>
                <select id="edit_position" name="position">
                    <option value="">Select Position</option>
                    <option value="Administrator">Administrator</option>
                    <option value="BOSS (CEO)">BOSS (CEO)</option>
                    <option value="Secretary">Secretary</option>
                    <option value="Production Manager">Production Manager</option>
                    <option value="Production Supervisor">Production Supervisor</option>
                    <option value="Quality Control Inspector">Quality Control Inspector</option>
                    <option value="Warehouse Manager">Warehouse Manager</option>
                    <option value="Inventory Clerk">Inventory Clerk</option>
                    <option value="Sales Representative">Sales Representative</option>
                    <option value="Customer Service Agent">Customer Service Agent</option>
                    <option value="Accountant">Accountant</option>
                    <option value="HR Manager">HR Manager</option>
                    <option value="Maintenance Technician">Maintenance Technician</option>
                    <option value="Security Guard">Security Guard</option>
                    <option value="Driver">Driver</option>
                    <option value="Cleaner">Cleaner</option>
                    <option value="Worker">Worker</option>
                    <option value="Sales Agent">Sales Agent</option>
                    <option value="Assistant">Assistant</option>
                </select>
            </div>

            <div class="form-group">
                <label for="edit_salary">Monthly Salary (XAF):</label>
                <input type="number" id="edit_salary" name="salary" step="0.01" min="0" placeholder="Enter monthly salary in XAF">
            </div>
        </div>

        <button type="submit" name="update_user" class="btn btn-primary">Update User</button>
        <button type="button" onclick="cancelEdit()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<div id="passwordForm" style="display: none;" class="card">
    <h3>Set / Reset User Password</h3>
    <p>Changing this password signs out any pending OTP login for this user.</p>
    <form method="POST" action="">
        <input type="hidden" id="password_user_id" name="user_id">
        <p>Account: <strong id="password_username"></strong></p>
        <div class="form-group">
            <label for="new_password">New password:</label>
            <input type="password" id="new_password" name="new_password" required minlength="6" autocomplete="new-password">
        </div>
        <div class="form-group">
            <label for="confirm_password">Confirm new password:</label>
            <input type="password" id="confirm_password" name="confirm_password" required minlength="6" autocomplete="new-password">
        </div>
        <button type="submit" name="reset_password" class="btn btn-primary">Save New Password</button>
        <button type="button" onclick="cancelPasswordReset()" class="btn btn-secondary">Cancel</button>
    </form>
</div>

<!-- Users List -->
<div class="card">
    <h3>Existing Users</h3>
    <table class="table">
        <thead>
            <tr>
                <th>ID</th>
                <th>Username</th>
                <th>Email</th>
                <th>Role</th>
                <th>Status</th>
                <th>Position</th>
                <th>Salary</th>
                <th>Created</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($users as $user): ?>
            <tr>
                <td><?php echo $user['id']; ?></td>
                <td><?php echo htmlspecialchars($user['username']); ?></td>
                <td><?php echo !empty($user['email']) ? htmlspecialchars($user['email']) : 'Not provided'; ?></td>
                <td><?php echo htmlspecialchars([
                    'admin' => 'Administrator',
                    'boss_ceo' => 'BOSS (CEO)',
                    'secretary' => 'Secretary',
                    'production_manager' => 'Production Manager',
                    'production_sales_delivery_manager' => 'Production / Sales Delivery Manager',
                    'cashier' => 'Cashier',
                    'worker' => 'Worker',
                    'sales_agent' => 'Sales Agent',
                    'customer' => 'Customer',
                ][$user['role']] ?? $user['role']); ?></td>
                <td><?php echo htmlspecialchars(ucfirst($user['status'] ?? 'active')); ?></td>
                <td><?php echo htmlspecialchars($user['position'] ?? 'N/A'); ?></td>
                <td><?php echo $user['salary'] ? number_format($user['salary'], 2) . ' XAF' : 'N/A'; ?></td>
                <td><?php echo date('Y-m-d', strtotime($user['created_at'])); ?></td>
                <td>
                    <button type="button" onclick="showPasswordReset(<?php echo (int)$user['id']; ?>, <?php echo htmlspecialchars(json_encode($user['username']), ENT_QUOTES, 'UTF-8'); ?>)" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Set / Reset Password</button>
                    <?php if ((int)$user['id'] !== (int)$_SESSION['user_id']): ?>
                        <button onclick="editUser(<?php echo $user['id']; ?>, '<?php echo addslashes($user['username']); ?>', '<?php echo addslashes($user['email']); ?>', '<?php echo $user['role']; ?>', '<?php echo addslashes($user['position'] ?? ''); ?>', <?php echo $user['salary'] ?? 0; ?>)" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;">Edit</button>
                        <?php if ($user['role'] !== 'admin' || ($_SESSION['role'] ?? '') === 'boss_ceo'): ?>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                <input type="hidden" name="new_status" value="<?php echo ($user['status'] ?? 'active') === 'active' ? 'inactive' : 'active'; ?>">
                                <button type="submit" name="toggle_status" class="btn btn-secondary" style="font-size: 12px; padding: 4px 8px; margin-right: 5px;"><?php echo ($user['status'] ?? 'active') === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                            </form>
                        <?php endif; ?>
                        <form method="POST" action="" style="display: inline;">
                            <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                            <button type="submit" name="delete_user" class="btn btn-danger" style="font-size: 12px; padding: 4px 8px;" onclick="return confirm('Are you sure you want to delete this user?')">Delete</button>
                        </form>
                    <?php else: ?>
                        <span style="color: #6c757d;">Current User</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
function addUserRow() {
    const container = document.getElementById('usersContainer');
    const firstRow = container.querySelector('.user-row');
    const newRow = firstRow.cloneNode(true);

    // Clear values in the new row
    const inputs = newRow.querySelectorAll('input');
    const selects = newRow.querySelectorAll('select');

    selects.forEach(select => {
        select.selectedIndex = 0;
        // Remove the converted class so it can be processed again
        select.classList.remove('searchable-converted');

        // Find and remove ALL existing wrappers before the select
        let sibling = select.previousElementSibling;
        while (sibling && sibling.classList.contains('searchable-dropdown-wrapper')) {
            const toRemove = sibling;
            sibling = sibling.previousElementSibling;
            toRemove.remove();
        }
        // Reset select styles to make it submittable
        select.style.visibility = '';
    });

    inputs.forEach(input => {
        input.value = '';
    });

    // Hide salary fields initially
    const salaryFields = newRow.querySelector('.salary-fields');
    if (salaryFields) {
        salaryFields.style.display = 'none';
    }

    container.appendChild(newRow);

    // Refresh searchable dropdowns for the new select elements
    if (typeof refreshSearchableDropdowns === 'function') {
        refreshSearchableDropdowns();
    }

    // Initialize salary fields for the new row
    const newRoleSelect = newRow.querySelector('select[name="roles[]"]');
    if (newRoleSelect) {
        toggleSalaryFields(newRoleSelect);
        toggleCustomerEmail(newRoleSelect);
    }
}

function removeUserRow(button) {
    const container = document.getElementById('usersContainer');
    const rows = container.querySelectorAll('.user-row');

    if (rows.length > 1) {
        button.closest('.user-row').remove();
    } else {
        alert('You must have at least one user.');
    }
}

function clearUsersForm() {
    if (confirm('Are you sure you want to clear the form?')) {
        document.getElementById('usersForm').reset();
        // Reset to single row
        const container = document.getElementById('usersContainer');
        const rows = container.querySelectorAll('.user-row');
        for (let i = 1; i < rows.length; i++) {
            rows[i].remove();
        }
        // Hide salary fields for the first row
        const firstRow = rows[0];
        const salaryFields = firstRow.querySelector('.salary-fields');
        if (salaryFields) {
            salaryFields.style.display = 'none';
        }
    }
}

function toggleSalaryFields(roleSelect) {
    const row = roleSelect.closest('.user-row');
    const salaryFields = row.querySelector('.salary-fields');
    const salaryInput = row.querySelector('input[name="salaries[]"]');
    const positionSelect = row.querySelector('select[name="positions[]"]');

    const selectedRole = roleSelect.value;
    const isEmployeeRole = selectedRole === 'admin' || selectedRole === 'boss_ceo' || selectedRole === 'secretary' || selectedRole === 'worker' || selectedRole === 'sales_agent' || selectedRole === 'production_manager' || selectedRole === 'production_sales_delivery_manager' || selectedRole === 'cashier';

    // Show position fields for employee roles; base salary remains visible for every role.
    if (isEmployeeRole) {
        salaryFields.style.display = 'block';
        salaryInput.required = true;
        positionSelect.required = false; // Position is optional, will use defaults

        // Set default position based on role
        if (!positionSelect.value) {
            switch(selectedRole) {
                case 'admin':
                    positionSelect.value = 'Administrator';
                    break;
                case 'boss_ceo':
                    positionSelect.value = 'BOSS (CEO)';
                    break;
                case 'secretary':
                    positionSelect.value = 'Secretary';
                    break;
                case 'production_manager':
                    positionSelect.value = 'Production Manager';
                    break;
                case 'production_sales_delivery_manager':
                    positionSelect.value = 'Production / Sales Delivery Manager';
                    break;
                case 'cashier':
                    positionSelect.value = 'Cashier';
                    break;
                case 'worker':
                    positionSelect.value = 'Worker';
                    break;
                case 'sales_agent':
                    positionSelect.value = 'Sales Agent';
                    break;
            }
        }
    } else {
        salaryFields.style.display = 'none';
        salaryInput.required = false;
        positionSelect.required = false;
        positionSelect.value = '';
    }
}

function toggleCustomerEmail(roleSelect) {
    const emailInput = roleSelect.closest('.user-row').querySelector('input[name="emails[]"]');
    emailInput.required = roleSelect.value !== 'customer';
}

function toggleEditCustomerEmail() {
    const roleSelect = document.getElementById('edit_role');
    document.getElementById('edit_email').required = roleSelect.value !== 'customer';
}

function toggleEditSalaryFields() {
    const roleSelect = document.getElementById('edit_role');
    const salaryFields = document.getElementById('editSalaryFields');
    const salaryInput = document.getElementById('edit_salary');
    const positionInput = document.getElementById('edit_position');

    const selectedRole = roleSelect.value;

    // Show salary fields for admin, worker, and production_manager roles
    if (selectedRole === 'admin' || selectedRole === 'boss_ceo' || selectedRole === 'secretary' || selectedRole === 'worker' || selectedRole === 'sales_agent' || selectedRole === 'production_manager' || selectedRole === 'production_sales_delivery_manager' || selectedRole === 'cashier') {
        salaryFields.style.display = 'block';
        salaryInput.required = true;
        positionInput.required = false; // Position is optional, will use defaults

        // Set default position based on role if not already set
        if (!positionInput.value) {
            switch(selectedRole) {
                case 'admin':
                    positionInput.value = 'Administrator';
                    break;
                case 'boss_ceo':
                    positionInput.value = 'BOSS (CEO)';
                    break;
                case 'secretary':
                    positionInput.value = 'Secretary';
                    break;
                case 'production_manager':
                    positionInput.value = 'Production Manager';
                    break;
                case 'production_sales_delivery_manager':
                    positionInput.value = 'Production / Sales Delivery Manager';
                    break;
                case 'worker':
                    positionInput.value = 'Worker';
                    break;
                case 'sales_agent':
                    positionInput.value = 'Sales Agent';
                    break;
                case 'cashier':
                    positionInput.value = 'Cashier';
                    break;
            }
        }
    } else {
        salaryFields.style.display = 'none';
        salaryInput.required = false;
        positionInput.required = false;
        // Clear values when hiding
        salaryInput.value = '';
        positionInput.value = '';
    }
}

function editUser(id, username, email, role, position, salary) {
    document.getElementById('passwordForm').style.display = 'none';
    document.getElementById('edit_user_id').value = id;
    document.getElementById('edit_username').value = username;
    document.getElementById('edit_email').value = email;
    document.getElementById('edit_role').value = role;
    document.getElementById('edit_position').value = position || '';
    document.getElementById('edit_salary').value = salary || '';

    // Show/hide salary fields based on role
    toggleEditSalaryFields();
    toggleEditCustomerEmail();

    document.getElementById('editForm').style.display = 'block';
    window.scrollTo(0, document.getElementById('editForm').offsetTop);
}

function showPasswordReset(id, username) {
    document.getElementById('editForm').style.display = 'none';
    document.getElementById('password_user_id').value = id;
    document.getElementById('password_username').textContent = username;
    document.getElementById('passwordForm').style.display = 'block';
    document.getElementById('new_password').value = '';
    document.getElementById('confirm_password').value = '';
    window.scrollTo(0, document.getElementById('passwordForm').offsetTop);
}

function cancelPasswordReset() {
    document.getElementById('passwordForm').style.display = 'none';
}

function cancelEdit() {
    document.getElementById('editForm').style.display = 'none';
}

function togglePasswordInput(eye) {
    const input = eye.previousElementSibling;
    if (input.type === 'password') {
        input.type = 'text';
        eye.textContent = '🙈';
    } else {
        input.type = 'password';
        eye.textContent = '👁️';
    }
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    // Initialize salary fields for existing rows
    const roleSelects = document.querySelectorAll('select[name="roles[]"]');
    roleSelects.forEach(select => {
        toggleSalaryFields(select);
        toggleCustomerEmail(select);
    });
    toggleEditCustomerEmail();
});
</script>

<?php include '../includes/footer.php'; ?>
