<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../includes/sales_payment_schema.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','cashier']);
$db=branch_db(); ensureSalesPaymentSchema($db); $message=''; $error='';
if($_SERVER['REQUEST_METHOD']==='POST') {
 if(!branch_verify_csrf()) $error='Session expired.';
 else {
  $saleId=(int)($_POST['sale_id']??0); $amount=(float)($_POST['amount']??0); $method=$_POST['method']??'cash';
  if($saleId<1||$amount<=0||!in_array($method,['cash','bank_transfer','mobile_money'],true)) $error='Enter a valid payment.';
  else {
   try {
    $db->beginTransaction();
    $st=$db->prepare("SELECT id,quantity,sale_price,amount_paid,discount,debts FROM sales WHERE id=? FOR UPDATE"); $st->execute([$saleId]); $sale=$st->fetch();
    if(!$sale) throw new RuntimeException('Sale not found.');
    $balance=max(0,((float)$sale['quantity']*(float)$sale['sale_price'])+(float)$sale['debts']-(float)$sale['amount_paid']-(float)$sale['discount']);
    if($amount>$balance) throw new RuntimeException('Payment exceeds outstanding balance.');
    $newPaid=(float)$sale['amount_paid']+$amount; $newBalance=$balance-$amount;
    $status=$newBalance<=0.00001?'paid':'partial';
    $db->prepare("UPDATE sales SET amount_paid=?, amount_owed=?, payment_status=? WHERE id=?")->execute([$newPaid,$newBalance,$status,$saleId]);
    $db->prepare("INSERT INTO payments (sale_id,amount,payment_method,payment_date,description) VALUES (?,?,?,?,?)")->execute([$saleId,$amount,$method,date('Y-m-d H:i:s'),'Branch sale payment']);
    $db->commit(); $message='Payment recorded successfully.';
   } catch(Throwable $e) { if($db->inTransaction()) $db->rollBack(); $error=$e->getMessage(); }
  }
 }
}
$due=$db->query("SELECT s.id,s.sale_date,p.name,s.quantity,s.sale_price,s.amount_paid,GREATEST(s.quantity*s.sale_price+COALESCE(s.debts,0)-COALESCE(s.amount_paid,0)-COALESCE(s.discount,0),0) AS balance FROM sales s LEFT JOIN products p ON p.id=s.product_id WHERE GREATEST(s.quantity*s.sale_price+COALESCE(s.debts,0)-COALESCE(s.amount_paid,0)-COALESCE(s.discount,0),0)>0 ORDER BY s.id DESC")->fetchAll();
branch_page_header('Cashier');
echo '<h2>Branch Cashier</h2>'; if($message) echo '<div class="success-message">'.branch_h($message).'</div>'; if($error) echo '<div class="error-message">'.branch_h($error).'</div>';
echo '<div class="card branch-cashier-card"><h3>Outstanding Payments</h3><div class="table-responsive branch-cashier-table-wrap"><table class="table branch-cashier-table"><thead><tr><th>Sale</th><th>Date</th><th>Product</th><th>Total</th><th>Paid</th><th>Balance</th><th>Collect payment</th></tr></thead><tbody>';
foreach($due as $r) {
 echo '<tr><td>#'.(int)$r['id'].'</td><td>'.branch_h($r['sale_date']).'</td><td>'.branch_h($r['name']).'</td><td>'.number_format($r['quantity']*$r['sale_price'],2).'</td><td>'.number_format((float)$r['amount_paid'],2).'</td><td>'.number_format((float)$r['balance'],2).'</td><td><form class="branch-cashier-payment-form" method="post">'.branch_csrf_field().'<input type="hidden" name="sale_id" value="'.(int)$r['id'].'"><label>Amount<input type="number" name="amount" min="0.01" max="'.(float)$r['balance'].'" step="0.01" required placeholder="Amount"></label><label>Method<select name="method"><option value="cash">Cash</option><option value="mobile_money">Mobile Money</option><option value="bank_transfer">Bank</option></select></label><button type="submit" class="btn btn-primary cashier-receive-button">Receive</button></form></td></tr>';
}
if(!$due) echo '<tr><td colspan="7">No outstanding payments.</td></tr>';
echo '</tbody></table></div></div>';
branch_page_footer();
