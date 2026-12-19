<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db=branch_db(); $message=''; $error='';
if($_SERVER['REQUEST_METHOD']==='POST') {
 if(!branch_verify_csrf()) $error='Session expired.';
 else {
  if(isset($_POST['delete_expense'])){$db->prepare("DELETE FROM expenses WHERE id=?")->execute([(int)($_POST['expense_id']??0)]);$message='Expense deleted successfully.';}
  else{
   $desc=trim($_POST['description']??''); $amount=(float)($_POST['amount']??0); $category=trim($_POST['category']??''); $date=$_POST['expense_date']??date('Y-m-d');
   if($desc===''||$amount<=0||$category==='') $error='Complete all fields with a positive amount.';
   else { $st=$db->prepare("INSERT INTO expenses (description,amount,category,expense_date,created_by) VALUES (?,?,?,?,NULL)"); $st->execute([$desc,$amount,$category,$date]); $message='Expense recorded.'; }
  }
 }
}
$rows=$db->query("SELECT id,description,amount,category,expense_date FROM expenses ORDER BY expense_date DESC,id DESC LIMIT 200")->fetchAll();
$stats=$db->query("SELECT category,COALESCE(SUM(amount),0) total FROM expenses GROUP BY category")->fetchAll();
$total=array_sum(array_column($stats,'total'));
branch_page_header('Expenses');
echo '<h2>Branch Expenses</h2>'; if($message) echo '<div class="success-message">'.branch_h($message).'</div>'; if($error) echo '<div class="error-message">'.branch_h($error).'</div>';
echo '<div class="card"><h3>Record Expense</h3><form method="post">'.branch_csrf_field().'<div class="form-group"><label>Description</label><input name="description" required></div><div class="form-group"><label>Category</label><input name="category" required></div><div class="form-group"><label>Amount (XAF)</label><input type="number" step="0.01" min="0.01" name="amount" required></div><div class="form-group"><label>Date</label><input type="date" name="expense_date" value="'.date('Y-m-d').'" required></div><button class="btn btn-primary">Save Expense</button></form></div>';
echo '<div class="dashboard"><div class="card"><h3>Expense Summary</h3><p><strong>Total Expenses:</strong> '.number_format((float)$total,2).' XAF</p>';foreach($stats as$s)echo'<p>'.branch_h($s['category']).': '.number_format((float)$s['total'],2).' XAF</p>';echo'</div></div>';
echo '<div class="card" style="margin-top:20px"><h3>Recent Expenses</h3><table class="table"><thead><tr><th>Date</th><th>Description</th><th>Category</th><th>Amount</th><th>Actions</th></tr></thead><tbody>';
foreach($rows as $r) echo '<tr><td>'.branch_h($r['expense_date']).'</td><td>'.branch_h($r['description']).'</td><td>'.branch_h($r['category']).'</td><td>'.number_format((float)$r['amount'],2).'</td><td><form method="post">'.branch_csrf_field().'<input type="hidden" name="expense_id" value="'.(int)$r['id'].'"><button class="btn btn-danger" name="delete_expense" onclick="return confirm(\'Delete this expense?\')">Delete</button></form></td></tr>';
if(!$rows) echo '<tr><td colspan="5">No expenses recorded.</td></tr>';
echo '</tbody></table></div>';
branch_page_footer();
