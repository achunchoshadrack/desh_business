<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
if (!in_array($_SESSION['role'] ?? '', ['admin', 'boss_ceo'], true)) {
    http_response_code(403);
    exit('Access denied. Only the Main Office Admin or Boss can manage branches.');
}
require_once __DIR__ . '/../includes/db_connect.php';

/** @param mixed $v */
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function branchCsrf(): string {
    if (empty($_SESSION['branch_csrf'])) $_SESSION['branch_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['branch_csrf'];
}
function branchPostValid(): bool {
    return isset($_POST['csrf']) && isset($_SESSION['branch_csrf']) &&
        hash_equals($_SESSION['branch_csrf'], (string)$_POST['csrf']);
}
function branchDbIdentifier(string $name): string {
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) throw new RuntimeException('Invalid database identifier.');
    return '`' . $name . '`';
}
function provisionBranchDatabase(PDO $pdo, string $sourceDb, string $targetDb): void {
    $target = branchDbIdentifier($targetDb);
    $source = branchDbIdentifier($sourceDb);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS $target CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $stmt = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'");
    $stmt->execute([$sourceDb]);
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $excluded = [
        'production', 'production_materials', 'production_batches',
        'production_logs', 'production_orders', 'production_outputs',
        'production_inputs', 'production_waste'
    ];
    foreach ($tables as $table) {
        $lower = strtolower($table);
        if (in_array($lower, $excluded, true) || strpos($lower, 'production_') === 0) continue;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) continue;
        $tableId = '`' . $table . '`';
        $pdo->exec("CREATE TABLE IF NOT EXISTS $target.$tableId LIKE $source.$tableId");
    }
}
$message = ''; $error = '';
$manageBranchId = max(0, (int)($_GET['manage_branch'] ?? $_POST['manage_branch'] ?? 0));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!branchPostValid()) {
        $error = 'Your form session expired. Reload and try again.';
    } else {
        try {
            if (isset($_POST['create_branch'])) {
                $name = trim($_POST['branch_name'] ?? '');
                $code = strtoupper(trim($_POST['branch_code'] ?? ''));
                $address = trim($_POST['address'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $email = trim($_POST['email'] ?? '');
                if ($name === '' || !preg_match('/^[A-Z0-9_-]{2,30}$/', $code)) throw new RuntimeException('Enter a branch name and a code (2–30 letters/numbers/_/-).');
                $cfg = require __DIR__ . '/../config/database.php';
                $sourceDb = $cfg['database'] ?? 'desh_business';
                $databaseName = $sourceDb . '_branch_' . strtolower(preg_replace('/[^A-Z0-9]/', '', $code));
                if (strlen($databaseName) > 64) $databaseName = substr($databaseName, 0, 64);
                $check = $pdo->prepare('SELECT id FROM branches WHERE branch_code = ? OR database_name = ?');
                $check->execute([$code, $databaseName]);
                if ($check->fetch()) throw new RuntimeException('That branch code/database already exists.');
                provisionBranchDatabase($pdo, $sourceDb, $databaseName);
                $stmt = $pdo->prepare("INSERT INTO branches (branch_code, branch_name, address, phone, email, database_name, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$code, $name, $address ?: null, $phone ?: null, $email ?: null, $databaseName, (int)$_SESSION['user_id']]);
                $message = 'Branch created. Its database has been provisioned with an empty copy of the non-production table structure.';
            } elseif (isset($_POST['create_branch_user'])) {
                $branchId = (int)($_POST['branch_id'] ?? 0);
                $username = trim($_POST['username'] ?? '');
                $password = (string)($_POST['password'] ?? '');
                $fullName = trim($_POST['full_name'] ?? '');
                $email = trim($_POST['user_email'] ?? '');
                $role = $_POST['role'] ?? '';
                if ($branchId < 1 || !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username) || strlen($password) < 10 || !in_array($role, ['branch_boss','branch_admin','sales_agent','cashier'], true)) {
                    throw new RuntimeException('Provide a valid branch, username, password (at least 10 characters), and branch role.');
                }
                $stmt = $pdo->prepare("INSERT INTO branch_users (branch_id, username, password_hash, full_name, email, role) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$branchId, $username, password_hash($password, PASSWORD_DEFAULT), $fullName ?: null, $email ?: null, $role]);
                $message = 'Branch user created successfully.';
                $manageBranchId = $branchId;
            } elseif (isset($_POST['update_branch_user'])) {
                $branchId = (int)($_POST['branch_id'] ?? 0);
                $userId = (int)($_POST['user_id'] ?? 0);
                $username = trim($_POST['username'] ?? '');
                $fullName = trim($_POST['full_name'] ?? '');
                $email = trim($_POST['user_email'] ?? '');
                $role = $_POST['role'] ?? '';
                if ($branchId < 1 || $userId < 1 ||
                    !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username) ||
                    strlen($fullName) > 150 || strlen($email) > 120 ||
                    ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) ||
                    !in_array($role, ['branch_boss', 'branch_admin', 'sales_agent', 'cashier'], true)) {
                    throw new RuntimeException('Enter a valid username, email, and branch role.');
                }
                $stmt = $pdo->prepare('SELECT id FROM branch_users WHERE id = ? AND branch_id = ?');
                $stmt->execute([$userId, $branchId]);
                if (!$stmt->fetch()) throw new RuntimeException('Branch user not found.');
                $stmt = $pdo->prepare('UPDATE branch_users SET username = ?, full_name = ?, email = ?, role = ?, otp_code = NULL, otp_expiry = NULL WHERE id = ? AND branch_id = ?');
                $stmt->execute([$username, $fullName ?: null, $email ?: null, $role, $userId, $branchId]);
                $message = 'Branch user account updated.';
                $manageBranchId = $branchId;
            } elseif (isset($_POST['reset_branch_user_password'])) {
                $branchId = (int)($_POST['branch_id'] ?? 0);
                $userId = (int)($_POST['user_id'] ?? 0);
                $password = (string)($_POST['new_password'] ?? '');
                $passwordConfirmation = (string)($_POST['confirm_password'] ?? '');
                if ($branchId < 1 || $userId < 1 || strlen($password) < 10) {
                    throw new RuntimeException('Branch passwords must be at least 10 characters.');
                }
                if ($password !== $passwordConfirmation) throw new RuntimeException('The password confirmation does not match.');
                $stmt = $pdo->prepare('UPDATE branch_users SET password_hash = ?, otp_code = NULL, otp_expiry = NULL WHERE id = ? AND branch_id = ?');
                $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $userId, $branchId]);
                if ($stmt->rowCount() < 1) throw new RuntimeException('Branch user not found.');
                $message = 'Branch user password reset.';
                $manageBranchId = $branchId;
            } elseif (isset($_POST['toggle_branch_user_status'])) {
                $branchId = (int)($_POST['branch_id'] ?? 0);
                $userId = (int)($_POST['user_id'] ?? 0);
                $status = $_POST['new_status'] ?? '';
                if ($branchId < 1 || $userId < 1 || !in_array($status, ['active', 'inactive'], true)) {
                    throw new RuntimeException('Invalid branch user status request.');
                }
                if ($status === 'inactive') {
                    $stmt = $pdo->prepare("UPDATE branch_users SET status = 'inactive', otp_code = NULL, otp_expiry = NULL WHERE id = ? AND branch_id = ?");
                } else {
                    $stmt = $pdo->prepare("UPDATE branch_users SET status = 'active' WHERE id = ? AND branch_id = ?");
                }
                $stmt->execute([$userId, $branchId]);
                $exists = $pdo->prepare('SELECT id FROM branch_users WHERE id = ? AND branch_id = ?');
                $exists->execute([$userId, $branchId]);
                if (!$exists->fetch()) throw new RuntimeException('Branch user not found.');
                $message = 'Branch user status updated.';
                $manageBranchId = $branchId;
            } elseif (isset($_POST['toggle_branch'])) {
                $id = (int)($_POST['branch_id'] ?? 0);
                $stmt = $pdo->prepare("UPDATE branches SET status = IF(status='active','inactive','active') WHERE id = ?");
                $stmt->execute([$id]);
                $message = 'Branch status updated.';
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}
$branches = $pdo->query("SELECT b.*, (SELECT COUNT(*) FROM branch_users u WHERE u.branch_id=b.id) AS user_count FROM branches b ORDER BY b.id DESC")->fetchAll();
$managedBranch = null;
$branchUsers = [];
if ($manageBranchId > 0) {
    $stmt = $pdo->prepare('SELECT id, branch_code, branch_name FROM branches WHERE id = ?');
    $stmt->execute([$manageBranchId]);
    $managedBranch = $stmt->fetch();
    if ($managedBranch) {
        $stmt = $pdo->prepare('SELECT id, username, full_name, email, role, status FROM branch_users WHERE branch_id = ? ORDER BY id DESC');
        $stmt->execute([$manageBranchId]);
        $branchUsers = $stmt->fetchAll();
    }
}
?>
<?php include __DIR__ . '/../includes/header.php'; ?>
<div class="container" style="max-width:1100px;padding:24px 12px">
  <h2>Branch Management</h2>
  <p>Create independent branch databases and manage branch staff.</p>
  <?php if ($message): ?><div class="success-message"><?=h($message)?></div><?php endif; ?>
  <?php if ($error): ?><div class="error-message"><?=h($error)?></div><?php endif; ?>
  <section class="card">
    <h3>Register New Branch</h3>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=h(branchCsrf())?>">
      <div class="form-group"><label>Branch name</label><input name="branch_name" required maxlength="150"></div>
      <div class="form-group"><label>Branch code</label><input name="branch_code" required maxlength="30" placeholder="e.g. BUEA01"></div>
      <div class="form-group"><label>Address</label><input name="address"></div>
      <div class="form-group"><label>Phone</label><input name="phone"></div>
      <div class="form-group"><label>Email</label><input type="email" name="email"></div>
      <button class="btn btn-primary" name="create_branch" value="1">Create Branch &amp; Database</button>
    </form>
  </section>
  <section class="card" style="margin-top:20px">
    <h3>Create Branch Staff Account</h3>
    <form method="post">
      <input type="hidden" name="csrf" value="<?=h(branchCsrf())?>">
      <div class="form-group"><label>Branch</label><select name="branch_id" required><?php foreach($branches as $b): if($b['status']!=='active') continue; ?><option value="<?=$b['id']?>"><?=h($b['branch_code'].' - '.$b['branch_name'])?></option><?php endforeach; ?></select></div>
      <div class="form-group"><label>Full name</label><input name="full_name"></div>
      <div class="form-group"><label>Username</label><input name="username" required></div>
      <div class="form-group"><label>Email</label><input type="email" name="user_email"></div>
      <div class="form-group"><label>Temporary password (minimum 10 characters)</label><input type="password" name="password" minlength="10" required></div>
      <div class="form-group"><label>Role</label><select name="role" required><option value="branch_boss">Branch Boss</option><option value="branch_admin">Branch Admin</option><option value="sales_agent">Sales Agent</option><option value="cashier">Cashier</option></select></div>
      <button class="btn btn-primary" name="create_branch_user" value="1">Create Branch User</button>
    </form>
  </section>
  <section class="card" style="margin-top:20px">
    <h3>Registered Branches</h3>
    <div style="overflow-x:auto"><table><thead><tr><th>Code</th><th>Branch</th><th>Database</th><th>Staff</th><th>Status</th><th>Actions</th></tr></thead><tbody>
    <?php foreach($branches as $b): ?><tr>
      <td><?=h($b['branch_code'])?></td><td><?=h($b['branch_name'])?></td><td><?=h($b['database_name'])?></td><td><?= (int)$b['user_count']?></td><td><?=h($b['status'])?></td>
      <td><a class="btn btn-primary" href="?manage_branch=<?=$b['id']?>">Manage accounts</a>
      <a class="btn btn-primary" href="../branch/enter.php?id=<?=$b['id']?>">Open</a>
      <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?=h(branchCsrf())?>"><input type="hidden" name="branch_id" value="<?=$b['id']?>"><button class="btn btn-secondary" name="toggle_branch" value="1">Toggle</button></form></td>
    </tr><?php endforeach; ?>
    <?php if (!$branches): ?><tr><td colspan="6">No branches registered.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
  <?php if ($managedBranch): ?>
  <section class="card" style="margin-top:20px">
    <h3>Branch Accounts: <?=h($managedBranch['branch_code'].' - '.$managedBranch['branch_name'])?></h3>
    <div style="overflow-x:auto"><table><thead><tr><th>Username</th><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Manage account</th></tr></thead><tbody>
    <?php foreach ($branchUsers as $user): ?>
      <tr>
        <td><?=h($user['username'])?></td><td><?=h($user['full_name'] ?? '')?></td><td><?=h($user['email'] ?? '')?></td><td><?=h($user['role'])?></td><td><?=h($user['status'])?></td>
        <td>
          <details>
            <summary>Edit account / reset password</summary>
            <form method="post" style="min-width:240px">
              <input type="hidden" name="csrf" value="<?=h(branchCsrf())?>">
              <input type="hidden" name="branch_id" value="<?=$manageBranchId?>">
              <input type="hidden" name="manage_branch" value="<?=$manageBranchId?>">
              <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
              <div class="form-group"><label>Username</label><input name="username" value="<?=h($user['username'])?>" required minlength="3" maxlength="50"></div>
              <div class="form-group"><label>Full name</label><input name="full_name" maxlength="150" value="<?=h($user['full_name'] ?? '')?>"></div>
              <div class="form-group"><label>Email</label><input type="email" name="user_email" maxlength="120" value="<?=h($user['email'] ?? '')?>"></div>
              <div class="form-group"><label>Role</label><select name="role" required><?php foreach (['branch_boss' => 'Branch Boss', 'branch_admin' => 'Branch Admin', 'sales_agent' => 'Sales Agent', 'cashier' => 'Cashier'] as $roleValue => $roleLabel): ?><option value="<?=h($roleValue)?>" <?=$user['role'] === $roleValue ? 'selected' : ''?>><?=h($roleLabel)?></option><?php endforeach; ?></select></div>
              <button class="btn btn-primary" name="update_branch_user" value="1">Save account changes</button>
            </form>
            <form method="post" style="min-width:240px">
              <input type="hidden" name="csrf" value="<?=h(branchCsrf())?>">
              <input type="hidden" name="branch_id" value="<?=$manageBranchId?>">
              <input type="hidden" name="manage_branch" value="<?=$manageBranchId?>">
              <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
              <div class="form-group"><label>New password (minimum 10 characters)</label><input type="password" name="new_password" minlength="10" autocomplete="new-password" required></div>
              <div class="form-group"><label>Confirm password</label><input type="password" name="confirm_password" minlength="10" autocomplete="new-password" required></div>
              <button class="btn btn-primary" name="reset_branch_user_password" value="1">Reset password</button>
            </form>
            <form method="post">
              <input type="hidden" name="csrf" value="<?=h(branchCsrf())?>">
              <input type="hidden" name="branch_id" value="<?=$manageBranchId?>">
              <input type="hidden" name="manage_branch" value="<?=$manageBranchId?>">
              <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
              <input type="hidden" name="new_status" value="<?=$user['status'] === 'active' ? 'inactive' : 'active'?>">
              <button class="btn btn-secondary" name="toggle_branch_user_status" value="1"><?=$user['status'] === 'active' ? 'Deactivate' : 'Activate'?> account</button>
            </form>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$branchUsers): ?><tr><td colspan="6">No accounts in this branch.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
  <?php elseif ($manageBranchId > 0): ?>
    <div class="error-message">The selected branch was not found.</div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
