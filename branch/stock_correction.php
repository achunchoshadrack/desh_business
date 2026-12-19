<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db=branch_db();$message='';$error='';
$db->exec("CREATE TABLE IF NOT EXISTS stock_corrections (id INT PRIMARY KEY AUTO_INCREMENT, product_id INT NULL, product_name VARCHAR(100) NOT NULL, system_quantity_before INT NOT NULL, physical_quantity INT NOT NULL, adjustment INT NOT NULL, reason VARCHAR(500) NOT NULL, corrected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$correctionColumns = $db->query('SHOW COLUMNS FROM stock_corrections')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('adjustment', $correctionColumns, true)) $db->exec('ALTER TABLE stock_corrections ADD COLUMN adjustment INT NOT NULL DEFAULT 0');
if (!in_array('reason', $correctionColumns, true)) $db->exec("ALTER TABLE stock_corrections ADD COLUMN reason VARCHAR(500) NOT NULL DEFAULT ''");
if (!in_array('corrected_at', $correctionColumns, true)) $db->exec('ALTER TABLE stock_corrections ADD COLUMN corrected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP');
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!branch_verify_csrf())$error='Session expired.';
 else{
  $pid=(int)($_POST['product_id']??0);$physical=filter_var($_POST['physical_quantity']??null,FILTER_VALIDATE_INT);$reason=trim($_POST['reason']??'');
  $st=$db->prepare("SELECT id,name,stock_quantity FROM products WHERE id=?");$st->execute([$pid]);$p=$st->fetch();
  if(!$p||$physical===false||$physical<0||$reason==='')$error='Select a product, enter a valid physical quantity and provide a reason.';
  else{
   $before=(int)$p['stock_quantity'];$adjustment=$physical-$before;
   $db->prepare("INSERT INTO stock_corrections (product_id,product_name,system_quantity_before,physical_quantity,adjustment,reason) VALUES (?,?,?,?,?,?)")->execute([$pid,$p['name'],$before,$physical,$adjustment,$reason]);
   $db->prepare("UPDATE products SET stock_quantity=? WHERE id=?")->execute([$physical,$pid]);$message='Stock corrected successfully.';
  }
 }
}
$products=$db->query("SELECT id,name,stock_quantity FROM products ORDER BY name")->fetchAll();$rows=$db->query("SELECT * FROM stock_corrections ORDER BY id DESC LIMIT 100")->fetchAll();
branch_page_header('Stock Correction');
echo '<h2>Stock Correction</h2>';if($message)echo'<div class="success-message">'.branch_h($message).'</div>';if($error)echo'<div class="error-message">'.branch_h($error).'</div>';
echo '<div class="card"><h3>Record Physical Count</h3><form method="post">'.branch_csrf_field().'<div class="form-group"><label>Product</label><select name="product_id" required><option value="">Select product</option>';foreach($products as$p)echo'<option value="'.(int)$p['id'].'">'.branch_h($p['name']).' (System: '.(int)$p['stock_quantity'].')</option>';echo'</select></div><div class="form-group"><label>Physical Quantity</label><input type="number" min="0" name="physical_quantity" required></div><div class="form-group"><label>Reason</label><textarea name="reason"></textarea></div><button class="btn btn-primary">Correct Stock</button></form></div>';
echo '<div class="card" style="margin-top:20px"><h3>Correction History</h3><table class="table"><thead><tr><th>Product</th><th>System</th><th>Physical</th><th>Adjustment</th><th>Reason</th><th>Date</th></tr></thead><tbody>';
foreach($rows as$r)echo'<tr><td>'.branch_h($r['product_name']).'</td><td>'.(int)$r['system_quantity_before'].'</td><td>'.(int)$r['physical_quantity'].'</td><td>'.((int)$r['adjustment']>=0?'+':'').(int)$r['adjustment'].'</td><td>'.branch_h($r['reason']).'</td><td>'.branch_h($r['corrected_at']??$r['correction_date']??'').'</td></tr>';if(!$rows)echo'<tr><td colspan="6">No corrections recorded.</td></tr>';echo'</tbody></table></div>';branch_page_footer();
