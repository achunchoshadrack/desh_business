<?php
require_once 'includes/auth.php';
requireRole('admin');
if (!isAccountCreatingAdmin()) {
    http_response_code(403);
    exit('Only an administrator can create accounts.');
}
require_once 'includes/db_connect.php';
require_once 'includes/company_helper.php';
$company = getCompanyInfo($pdo);
$companyLogoPath = getCompanyLogoPath($company);

$registerError = '';
$registerSuccess = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim(isset($_POST['username']) ? $_POST['username'] : '');
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    $confirmPassword = isset($_POST['confirm_password']) ? $_POST['confirm_password'] : '';
    $email = trim(isset($_POST['email']) ? $_POST['email'] : '');
    $role = isset($_POST['role']) ? $_POST['role'] : 'customer';

    if (!isValidUserRole($role)) {
        $role = 'customer';
    }

    if ($password !== $confirmPassword) {
        $registerError = 'Passwords do not match';
    } elseif (strlen($password) < 6) {
        $registerError = 'Password must be at least 6 characters long';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $registerError = 'Invalid email address';
    } else {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
        $stmt->execute(array($username, $email));
        if ($stmt->fetch()) {
            $registerError = 'Username or email already exists';
        } else {
            $pdo->beginTransaction();
            try {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (username, password, email, role) VALUES (?, ?, ?, ?)");
                $stmt->execute(array($username, $hashedPassword, $email, $role));
                $user_id = $pdo->lastInsertId();

                if (isAdminRole($role) || in_array($role, array('worker', 'sales_agent', 'production_manager'), true)) {
                    $salary = isset($_POST['salary']) ? floatval($_POST['salary']) : 0;
                    $position = isset($_POST['position']) ? trim($_POST['position']) : '';
                    
                    if ($salary <= 0) {
                        throw new Exception('Salary is required for this role.');
                    }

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
                    $stmt->execute(array($user_id, $username, $position, $salary));
                }

                $pdo->commit();
                $registerSuccess = 'User created successfully!';
            } catch (Exception $e) {
                $pdo->rollBack();
                $registerError = 'Failed to create user: ' . $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create User - Gods Firm Ltd</title>
    <link rel="stylesheet" href="css/style.css?v=<?php echo filemtime(__DIR__ . '/css/style.css'); ?>">
</head>
<body>
    <div class="buildmart-utility-bar">
        <div>Delivery &amp; Building Services</div>
        <div class="buildmart-utility-links"><span>Secure Service</span><span>Support</span></div>
    </div>
    <div class="container">
        <div class="register-form">
            <img src="<?php echo htmlspecialchars($companyLogoPath); ?>" alt="Company logo" style="display: block; width: auto; height: 64px; max-width: 180px; margin: 0 auto 16px;">
            <h2>Create User (Admin Only)</h2>
            <?php if ($registerError): ?>
                <div class="error-message"><?php echo htmlspecialchars($registerError); ?></div>
            <?php endif; ?>
            <?php if ($registerSuccess): ?>
                <div class="success-message"><?php echo htmlspecialchars($registerSuccess); ?></div>
            <?php endif; ?>

            <form method="POST" action="">
                <div class="form-group">
                    <label for="username">Username:</label>
                    <input type="text" id="username" name="username" required>
                </div>

                <div class="form-group">
                    <label for="email">Email:</label>
                    <input type="email" id="email" name="email" required>
                </div>

                <div class="form-group">
                    <label for="role">Role:</label>
                    <select id="role" name="role" required onchange="toggleWorkerFields()">
                        <option value="customer">Customer</option>
                        <option value="worker">Worker</option>
                        <option value="sales_agent">Sales Agent</option>
                        <option value="production_manager">Production Manager</option>
                        <option value="boss_ceo">BOSS (CEO)</option>
                        <option value="secretary">Secretary</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>

                <div id="workerFields" style="display:none;">
                    <div class="form-group">
                        <label for="position">Position:</label>
                        <input type="text" id="position" name="position">
                    </div>
                    <div class="form-group">
                        <label for="salary">Salary:</label>
                        <input type="number" id="salary" name="salary" step="0.01" min="0">
                    </div>
                </div>

                <div class="form-group">
                    <label for="password">Password:</label>
                    <div style="position: relative;">
                        <input type="password" id="password" name="password" required style="width: 100%; padding-right: 40px;">
                        <span onclick="togglePassword('password', this)" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer;">???</span>
                    </div>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm Password:</label>
                    <div style="position: relative;">
                        <input type="password" id="confirm_password" name="confirm_password" required style="width: 100%; padding-right: 40px;">
                        <span onclick="togglePassword('confirm_password', this)" style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); cursor: pointer;">???</span>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary">Create User</button>
            </form>

            <p><a href="admin/users.php">Back to User Management</a> | <a href="admin/dashboard.php">Admin Dashboard</a></p>
        </div>
    </div>
    <script>
    function togglePassword(fieldId, eye) {
        const field = document.getElementById(fieldId);
        if (field.type === 'password') {
            field.type = 'text';
            eye.textContent = '??';
        } else {
            field.type = 'password';
            eye.textContent = '???';
        }
    }
    function toggleWorkerFields() {
        const role = document.getElementById('role').value;
        const workerFields = document.getElementById('workerFields');
        if (role === 'admin' || role === 'boss_ceo' || role === 'secretary' || role === 'worker' || role === 'sales_agent' || role === 'production_manager') {
            workerFields.style.display = 'block';
        } else {
            workerFields.style.display = 'none';
        }
    }
    </script>
</body>
</html>
