<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db=branch_db();$message='';$error='';
$db->exec("CREATE TABLE IF NOT EXISTS branch_settings (id INT PRIMARY KEY AUTO_INCREMENT, setting_key VARCHAR(100) NOT NULL UNIQUE, setting_value TEXT NULL)");
if($_SERVER['REQUEST_METHOD']==='POST'){if(!branch_verify_csrf())$error='Session expired.';else{$address=trim($_POST['address']??'');$phone=trim($_POST['phone']??'');$db->prepare("INSERT INTO branch_settings (setting_key,setting_value) VALUES ('address',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$address]);$db->prepare("INSERT INTO branch_settings (setting_key,setting_value) VALUES ('phone',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([$phone]);$_SESSION['branch_name']=trim($_POST['branch_name']??($_SESSION['branch_name']??'')) ?: ($_SESSION['branch_name']??'Branch');$message='Branch setup saved.';}}
$settings=[];foreach($db->query("SELECT setting_key,setting_value FROM branch_settings")->fetchAll() as$r)$settings[$r['setting_key']]=$r['setting_value'];
branch_page_header('Branch Setup');
echo'<h2>Branch Setup</h2>';if($message)echo'<div class="success-message">'.branch_h($message).'</div>';if($error)echo'<div class="error-message">'.branch_h($error).'</div>';
echo'<div class="card"><form method="post">'.branch_csrf_field().'<div class="form-group"><label>Branch Name</label><input name="branch_name" value="'.branch_h($_SESSION['branch_name']??'').'" required></div><div class="form-group"><label>Address</label><textarea name="address">'.branch_h($settings['address']??'').'</textarea></div><div class="form-group"><label>Phone</label><input name="phone" value="'.branch_h($settings['phone']??'').'"></div><button class="btn btn-primary">Save Setup</button></form></div>';branch_page_footer();
