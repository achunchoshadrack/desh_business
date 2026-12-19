<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db=branch_db(); $message=''; $error='';
$db->exec("CREATE TABLE IF NOT EXISTS categories (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(100) NOT NULL UNIQUE, picture VARCHAR(255) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active')");
$cols=$db->query('SHOW COLUMNS FROM categories')->fetchAll(PDO::FETCH_COLUMN);if(!in_array('picture',$cols,true))$db->exec('ALTER TABLE categories ADD COLUMN picture VARCHAR(255) NULL');if(!in_array('status',$cols,true))$db->exec("ALTER TABLE categories ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");
if($_SERVER['REQUEST_METHOD']==='POST'){if(!branch_verify_csrf())$error='Session expired.';else{$name=trim($_POST['name']??'');$status=in_array($_POST['status']??'',['active','inactive'],true)?$_POST['status']:'active';if($name==='')$error='Category name is required.';else{try{$db->prepare("INSERT INTO categories (name,status) VALUES (?,?)")->execute([$name,$status]);$message='Category created.';}catch(Throwable $e){$error='Category could not be created.';}}}}
$rows=$db->query("SELECT id,name,status FROM categories ORDER BY name")->fetchAll();
$categorySummary=['total'=>count($rows),'active'=>0,'inactive'=>0];
foreach($rows as$row){$categorySummary[$row['status']=== 'inactive'?'inactive':'active']++;}
branch_page_header('Categories');
echo '<h2>Branch Categories</h2>'; if($message)echo'<div class="success-message">'.branch_h($message).'</div>';if($error)echo'<div class="error-message">'.branch_h($error).'</div>';
echo'<div class="dashboard"><div class="card"><h3>Category Summary</h3><p><strong>Total Categories:</strong> '.$categorySummary['total'].'</p><p>Active: '.$categorySummary['active'].'</p><p>Inactive: '.$categorySummary['inactive'].'</p></div></div>';
echo '<div class="card"><h3>Create Category</h3><form method="post">'.branch_csrf_field().'<div class="form-group"><label>Name</label><input name="name" required></div><div class="form-group"><label>Status</label><select name="status"><option value="active">Active</option><option value="inactive">Inactive</option></select></div><button class="btn btn-primary">Add Category</button></form></div>';
echo '<div class="card" style="margin-top:20px"><h3>Categories</h3><table class="table"><thead><tr><th>Name</th><th>Status</th></tr></thead><tbody>';
foreach($rows as $r)echo'<tr><td>'.branch_h($r['name']).'</td><td>'.branch_h($r['status']).'</td></tr>';if(!$rows)echo'<tr><td colspan="2">No categories recorded.</td></tr>';
echo '</tbody></table></div>';branch_page_footer();
