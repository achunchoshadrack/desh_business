<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/../includes/expense_schema.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','cashier']);
$db=branch_db(); $message=''; $error='';
ensureExpenseSchema($db);
$createdByName=branch_is_central()?($_SESSION['username']??'Unknown'):($_SESSION['branch_username']??'Unknown');
$canDeleteExpenses=in_array(branch_role(),['central_admin','branch_boss','branch_admin'],true);
if($_SERVER['REQUEST_METHOD']==='POST') {
 if(!branch_verify_csrf()) $error='Session expired.';
 else {
  if(isset($_POST['mark_expense_paid'])){$st=$db->prepare("UPDATE expenses SET is_paid=1 WHERE id=? AND is_paid=0");$st->execute([(int)($_POST['expense_id']??0)]);if($st->rowCount()>0)$message='Expense marked as paid.';else$error='Expense was not found or is already paid.';}
  elseif(isset($_POST['delete_expense'])){if(!$canDeleteExpenses)$error='Only branch administrators can delete expenses.';else{$db->prepare("DELETE FROM expenses WHERE id=?")->execute([(int)($_POST['expense_id']??0)]);$message='Expense deleted successfully.';}}
  else{
   $desc=trim($_POST['description']??''); $paidTo=trim($_POST['paid_to']??''); $amount=(float)($_POST['amount']??0); $category=trim($_POST['category']??''); $date=$_POST['expense_date']??date('Y-m-d');
   if($desc===''||$paidTo===''||$amount<=0||$category==='') $error='Complete all fields, including the receiver name, with a positive amount.';
   else { $st=$db->prepare("INSERT INTO expenses (description,amount,category,expense_date,created_by,created_by_name,paid_to) VALUES (?,?,?,?,NULL,?,?)"); $st->execute([$desc,$amount,$category,$date,$createdByName,$paidTo]); $message='Expense recorded.'; }
  }
 }
}
$rows=$db->query("SELECT id,description,amount,category,expense_date,created_by_name,is_paid FROM expenses ORDER BY expense_date DESC,id DESC LIMIT 200")->fetchAll();
$stats=$db->query("SELECT category,COALESCE(SUM(amount),0) total FROM expenses GROUP BY category")->fetchAll();
$total=array_sum(array_column($stats,'total'));
branch_page_header('Expenses');
echo '<h2>Branch Expenses</h2>'; if($message) echo '<div class="success-message">'.branch_h($message).'</div>'; if($error) echo '<div class="error-message">'.branch_h($error).'</div>';
echo '<div class="card"><h3>Record Expense</h3><form method="post">'.branch_csrf_field().'<div class="form-group"><label>Description</label><input name="description" required></div><div class="form-group"><label>Paid To (Receiver)</label><input name="paid_to" required></div><div class="form-group"><label>Category</label><input name="category" required></div><div class="form-group"><label>Amount (XAF)</label><input type="number" step="0.01" min="0.01" name="amount" required></div><div class="form-group"><label>Date</label><input type="date" name="expense_date" value="'.date('Y-m-d').'" required></div><button class="btn btn-primary">Save Expense</button></form></div>';
echo '<div class="dashboard"><div class="card"><h3>Expense Summary</h3><p><strong>Total Expenses:</strong> '.number_format((float)$total,2).' XAF</p>';foreach($stats as$s)echo'<p>'.branch_h($s['category']).': '.number_format((float)$s['total'],2).' XAF</p>';echo'</div></div>';
echo '<div class="card" style="margin-top:20px"><h3>Recent Expenses</h3><table class="table"><thead><tr><th>Date</th><th>Description</th><th>Category</th><th>Amount</th><th>Created By</th><th>Payment Status</th><th>Actions</th></tr></thead><tbody>';
foreach($rows as $r) echo '<tr><td>'.branch_h($r['expense_date']).'</td><td>'.branch_h($r['description']).'</td><td>'.branch_h($r['category']).'</td><td>'.number_format((float)$r['amount'],2).'</td><td>'.branch_h($r['created_by_name']??'Unknown').'</td><td>'.((int)$r['is_paid']===1?'Paid':'Unpaid').'</td><td>'.((int)$r['is_paid']===0?'<form method="post" style="display:inline">'.branch_csrf_field().'<input type="hidden" name="expense_id" value="'.(int)$r['id'].'"><button class="btn btn-success" name="mark_expense_paid">Mark as Paid</button></form>':'').($canDeleteExpenses?'<form method="post" style="display:inline">'.branch_csrf_field().'<input type="hidden" name="expense_id" value="'.(int)$r['id'].'"><button class="btn btn-danger" name="delete_expense" onclick="return confirm(\'Delete this expense?\')">Delete</button></form>':'').'</td></tr>';
if(!$rows) echo '<tr><td colspan="7">No expenses recorded.</td></tr>';
echo '</tbody></table></div>';
branch_page_footer();
