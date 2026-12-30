<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
if (branch_is_central()) {
    $message = '';
    $error = '';
    $selectedBranchId = max(0, (int)($_GET['branch_id'] ?? $_POST['branch_id'] ?? 0));
    $branches = $pdo->query('SELECT id, branch_code, branch_name FROM branches ORDER BY branch_name')->fetchAll();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!branch_verify_csrf()) {
            $error = 'Session expired. Reload the page and try again.';
        } else {
            $userId = (int)($_POST['user_id'] ?? 0);
            try {
                $branchExists = $pdo->prepare('SELECT id FROM branches WHERE id = ?');
                $branchExists->execute([$selectedBranchId]);
                if (!$branchExists->fetch()) {
                    throw new RuntimeException('Select a valid branch.');
                }

                if (isset($_POST['update_branch_user'])) {
                    $username = trim($_POST['username'] ?? '');
                    $fullName = trim($_POST['full_name'] ?? '');
                    $email = trim($_POST['email'] ?? '');
                    $role = $_POST['role'] ?? '';
                    if ($userId < 1 || !preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username) ||
                        strlen($fullName) > 150 || strlen($email) > 120 ||
                        ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) ||
                        !in_array($role, ['branch_boss', 'branch_admin', 'sales_agent', 'cashier'], true)) {
                        throw new RuntimeException('Enter a valid username, email, and branch role.');
                    }
                    $stmt = $pdo->prepare('UPDATE branch_users SET username = ?, full_name = ?, email = ?, role = ?, otp_code = NULL, otp_expiry = NULL WHERE id = ? AND branch_id = ?');
                    $stmt->execute([$username, $fullName ?: null, $email ?: null, $role, $userId, $selectedBranchId]);
                    if ($stmt->rowCount() < 1) {
                        $exists = $pdo->prepare('SELECT id FROM branch_users WHERE id = ? AND branch_id = ?');
                        $exists->execute([$userId, $selectedBranchId]);
                        if (!$exists->fetch()) throw new RuntimeException('Branch user not found.');
                    }
                    $message = 'Branch user account updated.';
                } elseif (isset($_POST['reset_branch_user_password'])) {
                    $password = (string)($_POST['new_password'] ?? '');
                    $confirmation = (string)($_POST['confirm_password'] ?? '');
                    if ($userId < 1 || strlen($password) < 10) {
                        throw new RuntimeException('Branch passwords must be at least 10 characters.');
                    }
                    if ($password !== $confirmation) {
                        throw new RuntimeException('The password confirmation does not match.');
                    }
                    $stmt = $pdo->prepare('UPDATE branch_users SET password_hash = ?, otp_code = NULL, otp_expiry = NULL WHERE id = ? AND branch_id = ?');
                    $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $userId, $selectedBranchId]);
                    if ($stmt->rowCount() < 1) throw new RuntimeException('Branch user not found.');
                    $message = 'Branch user password reset.';
                } elseif (isset($_POST['toggle_branch_user_status'])) {
                    $status = $_POST['new_status'] ?? '';
                    if ($userId < 1 || !in_array($status, ['active', 'inactive'], true)) {
                        throw new RuntimeException('Invalid branch user status request.');
                    }
                    if ($status === 'inactive') {
                        $stmt = $pdo->prepare("UPDATE branch_users SET status = 'inactive', otp_code = NULL, otp_expiry = NULL WHERE id = ? AND branch_id = ?");
                    } else {
                        $stmt = $pdo->prepare("UPDATE branch_users SET status = 'active' WHERE id = ? AND branch_id = ?");
                    }
                    $stmt->execute([$userId, $selectedBranchId]);
                    $exists = $pdo->prepare('SELECT id FROM branch_users WHERE id = ? AND branch_id = ?');
                    $exists->execute([$userId, $selectedBranchId]);
                    if (!$exists->fetch()) throw new RuntimeException('Branch user not found.');
                    $message = 'Branch user status updated.';
                } elseif (isset($_POST['delete_branch_user'])) {
                    if ($userId < 1) throw new RuntimeException('Select a valid branch user.');
                    $stmt = $pdo->prepare('DELETE FROM branch_users WHERE id = ? AND branch_id = ?');
                    $stmt->execute([$userId, $selectedBranchId]);
                    if ($stmt->rowCount() < 1) throw new RuntimeException('Branch user not found.');
                    $message = 'Branch user account deleted.';
                }
            } catch (Throwable $e) {
                $error = $e instanceof PDOException && $e->getCode() === '23000'
                    ? 'That username is already used in this branch.'
                    : $e->getMessage();
            }
        }
    }

    $branchUsers = [];
    $selectedBranch = null;
    if ($selectedBranchId > 0) {
        $stmt = $pdo->prepare('SELECT id, branch_code, branch_name FROM branches WHERE id = ?');
        $stmt->execute([$selectedBranchId]);
        $selectedBranch = $stmt->fetch();
        if ($selectedBranch) {
            $stmt = $pdo->prepare('SELECT id, username, full_name, email, role, status FROM branch_users WHERE branch_id = ? ORDER BY id DESC');
            $stmt->execute([$selectedBranchId]);
            $branchUsers = $stmt->fetchAll();
        }
    }
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Main Office - Branch Accounts</title>
        <link rel="stylesheet" href="../css/style.css">
        <link rel="stylesheet" href="../css/branch-main-office.css?v=<?=filemtime(__DIR__ . '/../css/branch-main-office.css')?>">
    </head>
    <body class="branch-central-user-management">
    <div class="container" style="max-width:1200px;padding:24px 12px">
        <h2>Manage Branch User Accounts</h2>
        <p><a href="../admin/branches.php">Back to Branch Management</a></p>
        <?php if ($message): ?><div class="success-message"><?=branch_h($message)?></div><?php endif; ?>
        <?php if ($error): ?><div class="error-message"><?=branch_h($error)?></div><?php endif; ?>
        <section class="card">
            <h3>Select branch</h3>
            <form method="get">
                <div class="form-group">
                    <label for="branch_id">Branch</label>
                    <select id="branch_id" name="branch_id" required>
                        <option value="">Choose a branch</option>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?=(int)$branch['id']?>" <?=(int)$branch['id'] === $selectedBranchId ? 'selected' : ''?>>
                                <?=branch_h($branch['branch_code'].' - '.$branch['branch_name'])?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-primary">View branch accounts</button>
            </form>
        </section>
        <?php if ($selectedBranch): ?>
        <section class="card" style="margin-top:20px">
            <h3><?=branch_h($selectedBranch['branch_code'].' - '.$selectedBranch['branch_name'])?> accounts</h3>
            <div style="overflow-x:auto">
                <table class="table">
                    <thead><tr><th>Username</th><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Account controls</th></tr></thead>
                    <tbody>
                    <?php foreach ($branchUsers as $user): ?>
                        <tr>
                            <td data-label="Username"><?=branch_h($user['username'])?></td>
                            <td data-label="Name"><?=branch_h($user['full_name'] ?? '')?></td>
                            <td data-label="Email"><?=branch_h($user['email'] ?? '')?></td>
                            <td data-label="Role"><?=branch_h($user['role'])?></td>
                            <td data-label="Status"><?=branch_h(ucfirst($user['status']))?></td>
                            <td class="branch-account-actions-cell" data-label="Account controls">
                                <div class="branch-account-buttons">
                                    <button type="button" class="btn branch-account-edit-button" onclick="toggleBranchAccountForm('edit-<?=$user['id']?>')">Edit</button>
                                    <button type="button" class="btn branch-account-reset-button" onclick="toggleBranchAccountForm('reset-<?=$user['id']?>')">Reset password</button>
                                    <form method="post">
                                        <?=branch_csrf_field()?>
                                        <input type="hidden" name="branch_id" value="<?=$selectedBranchId?>">
                                        <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
                                        <input type="hidden" name="new_status" value="<?=$user['status'] === 'active' ? 'inactive' : 'active'?>">
                                        <button class="btn <?=$user['status'] === 'active' ? 'branch-account-deactivate-button' : 'branch-account-activate-button'?>" name="toggle_branch_user_status" value="1"><?=$user['status'] === 'active' ? 'Deactivate' : 'Activate'?></button>
                                    </form>
                                    <form method="post">
                                        <?=branch_csrf_field()?>
                                        <input type="hidden" name="branch_id" value="<?=$selectedBranchId?>">
                                        <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
                                        <button class="btn branch-account-delete-button" name="delete_branch_user" value="1" onclick="return confirm('Permanently delete this branch account?')">Delete</button>
                                    </form>
                                </div>
                                <div id="edit-<?=$user['id']?>" class="branch-account-panel" hidden>
                                    <button type="button" class="branch-account-panel-close" onclick="toggleBranchAccountForm('edit-<?=$user['id']?>')">Close</button>
                                    <h4>Edit branch account details</h4>
                                    <form method="post">
                                        <?=branch_csrf_field()?>
                                        <input type="hidden" name="branch_id" value="<?=$selectedBranchId?>">
                                        <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
                                        <div class="form-group"><label>Username</label><input name="username" value="<?=branch_h($user['username'])?>" required minlength="3" maxlength="50"></div>
                                        <div class="form-group"><label>Full name</label><input name="full_name" value="<?=branch_h($user['full_name'] ?? '')?>" maxlength="150"></div>
                                        <div class="form-group"><label>Email</label><input type="email" name="email" value="<?=branch_h($user['email'] ?? '')?>" maxlength="120"></div>
                                        <div class="form-group"><label>Role</label><select name="role" required><?php foreach (['branch_boss' => 'Branch Boss', 'branch_admin' => 'Branch Admin', 'sales_agent' => 'Sales Agent', 'cashier' => 'Cashier'] as $roleValue => $roleLabel): ?><option value="<?=branch_h($roleValue)?>" <?=$user['role'] === $roleValue ? 'selected' : ''?>><?=branch_h($roleLabel)?></option><?php endforeach; ?></select></div>
                                        <button class="btn branch-account-save-button" name="update_branch_user" value="1">Save changes</button>
                                    </form>
                                </div>
                                <div id="reset-<?=$user['id']?>" class="branch-account-panel" hidden>
                                    <button type="button" class="branch-account-panel-close" onclick="toggleBranchAccountForm('reset-<?=$user['id']?>')">Close</button>
                                    <h4>Set a new password</h4>
                                    <form method="post">
                                        <?=branch_csrf_field()?>
                                        <input type="hidden" name="branch_id" value="<?=$selectedBranchId?>">
                                        <input type="hidden" name="user_id" value="<?=(int)$user['id']?>">
                                        <div class="form-group"><label>New password (minimum 10 characters)</label><input type="password" name="new_password" minlength="10" autocomplete="new-password" required></div>
                                        <div class="form-group"><label>Confirm password</label><input type="password" name="confirm_password" minlength="10" autocomplete="new-password" required></div>
                                        <button class="btn branch-account-reset-submit-button" name="reset_branch_user_password" value="1">Save new password</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$branchUsers): ?><tr><td colspan="6">No branch user accounts found.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php elseif ($selectedBranchId > 0): ?>
            <div class="error-message">The selected branch was not found.</div>
        <?php endif; ?>
    </div>
    <script>
    function toggleBranchAccountForm(panelId) {
        const panel = document.getElementById(panelId);
        const shouldOpen = panel.hidden;
        document.querySelectorAll('.branch-account-panel').forEach(item => item.hidden = true);
        panel.hidden = !shouldOpen;
        if (shouldOpen) {
            panel.querySelector('input:not([type="hidden"])').focus();
        }
    }
    </script>
    </body>
    </html>
    <?php
    exit;
}

$db=branch_db(); $message=''; $error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!branch_verify_csrf()) $error='Session expired.';
    else {
        $username=trim($_POST['username']??''); $password=(string)($_POST['password']??'');
        $fullName=trim($_POST['full_name']??''); $email=trim($_POST['email']??'');
        $role=$_POST['role']??'';
        if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/',$username) || strlen($password)<10 ||
            !in_array($role,['branch_admin','sales_agent','cashier'],true)) {
            $error='Use a valid username, a password of at least 10 characters, and an allowed staff role.';
        } else {
            try {
                $ins=$pdo->prepare("INSERT INTO branch_users (branch_id,username,password_hash,full_name,email,role) VALUES (?,?,?,?,?,?)");
                $ins->execute([(int)$_SESSION['branch_id'],$username,password_hash($password,PASSWORD_DEFAULT),$fullName?:null,$email?:null,$role]);
                $message='Branch staff account created.';
            } catch (Throwable $e) { $error='Could not create account. Check that the username is not already used in this branch.'; }
        }
    }
}
$st=$pdo->prepare("SELECT id,username,full_name,email,role,status,created_at FROM branch_users WHERE branch_id=? ORDER BY id DESC");
$st->execute([(int)$_SESSION['branch_id']]); $rows=$st->fetchAll();
branch_page_header('Branch Staff');
echo '<h2>Branch Staff Accounts</h2>';
if($message) echo '<div class="success-message">'.branch_h($message).'</div>';
if($error) echo '<div class="error-message">'.branch_h($error).'</div>';
?>
<div class="card">
    <h3>Create Staff Account</h3>
    <form method="post">
        <?=branch_csrf_field()?>
        <div class="form-group"><label>Full name</label><input name="full_name"></div>
        <div class="form-group"><label>Username</label><input name="username" required></div>
        <div class="form-group"><label>Email</label><input type="email" name="email"></div>
        <div class="form-group"><label>Password (minimum 10 characters)</label><input type="password" name="password" minlength="10" required></div>
        <div class="form-group"><label>Role</label><select name="role"><option value="sales_agent">Sales Agent</option><option value="cashier">Cashier</option><option value="branch_admin">Branch Admin</option></select></div>
        <button class="btn btn-primary">Create Account</button>
    </form>
</div>
<p>Branch Boss/Admin can create staff for this branch only. Only Main Office can create a Branch Boss account.</p>
<div class="card">
    <h3>Staff List</h3>
    <div class="branch-staff-list-wrap">
        <table class="branch-staff-list">
            <thead>
                <tr><th scope="col">Name</th><th scope="col">Username</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Status</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td data-label="Name"><?=branch_h($row['full_name'])?></td>
                    <td data-label="Username"><?=branch_h($row['username'])?></td>
                    <td data-label="Email"><?=branch_h($row['email'])?></td>
                    <td data-label="Role"><?=branch_h($row['role'])?></td>
                    <td data-label="Status"><?=branch_h($row['status'])?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="5">No staff accounts.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
branch_page_footer();
