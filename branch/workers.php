<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db=branch_db();$message='';$error='';
$db->exec("CREATE TABLE IF NOT EXISTS workers (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(100) NOT NULL, position VARCHAR(100) NULL, phone VARCHAR(50) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active')");
$workerColumns=$db->query("SHOW COLUMNS FROM workers")->fetchAll(PDO::FETCH_COLUMN);
foreach([
    'position'=>"ALTER TABLE workers ADD COLUMN position VARCHAR(100) NULL",
    'phone'=>"ALTER TABLE workers ADD COLUMN phone VARCHAR(50) NULL",
    'status'=>"ALTER TABLE workers ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'"
] as $column=>$sql) {
    if(!in_array($column,$workerColumns,true)) $db->exec($sql);
}
if($_SERVER['REQUEST_METHOD']==='POST'){if(!branch_verify_csrf())$error='Session expired.';else{$name=trim($_POST['name']??'');if($name==='')$error='Worker name is required.';else{$db->prepare("INSERT INTO workers (name,position,phone) VALUES (?,?,?)")->execute([$name,trim($_POST['position']??''),trim($_POST['phone']??'')]);$message='Worker added.';}}}
$rows=$db->query("SELECT * FROM workers ORDER BY name")->fetchAll();branch_page_header('Workers');
echo'<h2>Branch Workers</h2>';if($message)echo'<div class="success-message">'.branch_h($message).'</div>';if($error)echo'<div class="error-message">'.branch_h($error).'</div>';
echo'<div class="card"><h3>Add Worker</h3><form method="post">'.branch_csrf_field().'<div class="form-group"><label>Name</label><input name="name" required></div><div class="form-group"><label>Position</label><input name="position"></div><div class="form-group"><label>Phone</label><input name="phone"></div><button class="btn btn-primary">Save Worker</button></form></div>';
echo'<div class="card" style="margin-top:20px"><h3>Workers</h3><table class="table"><thead><tr><th>Name</th><th>Position</th><th>Phone</th><th>Status</th></tr></thead><tbody>';foreach($rows as$r)echo'<tr><td>'.branch_h($r['name']??'').'</td><td>'.branch_h($r['position']??'').'</td><td>'.branch_h($r['phone']??'').'</td><td>'.branch_h($r['status']??'active').'</td></tr>';if(!$rows)echo'<tr><td colspan="4">No workers recorded.</td></tr>';echo'</tbody></table></div>';branch_page_footer();
