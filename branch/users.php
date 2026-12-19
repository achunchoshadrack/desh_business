<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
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
echo '<div class="card"><h3>Create Staff Account</h3><form method="post">'.branch_csrf_field().'<div class="form-group"><label>Full name</label><input name="full_name"></div><div class="form-group"><label>Username</label><input name="username" required></div><div class="form-group"><label>Email</label><input type="email" name="email"></div><div class="form-group"><label>Password (minimum 10 characters)</label><input type="password" name="password" minlength="10" required></div><div class="form-group"><label>Role</label><select name="role"><option value="sales_agent">Sales Agent</option><option value="cashier">Cashier</option><option value="branch_admin">Branch Admin</option></select></div><button class="btn btn-primary">Create Account</button></form></div><p>Branch Boss/Admin can create staff for this branch only. Only Main Office can create a Branch Boss account.</p><div class="card"><h3>Staff List</h3><table><thead><tr><th>Name</th><th>Username</th><th>Email</th><th>Role</th><th>Status</th></tr></thead><tbody>';
foreach($rows as $r) echo '<tr><td>'.branch_h($r['full_name']).'</td><td>'.branch_h($r['username']).'</td><td>'.branch_h($r['email']).'</td><td>'.branch_h($r['role']).'</td><td>'.branch_h($r['status']).'</td></tr>';
if(!$rows) echo '<tr><td colspan="5">No staff accounts.</td></tr>';
echo '</tbody></table></div>';
branch_page_footer();
