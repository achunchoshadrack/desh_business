<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','sales_agent','cashier']);
$db=branch_db();
require_once __DIR__ . '/../includes/sales_payment_schema.php';
ensureSalesPaymentSchema($db);
$salesCount=(int)$db->query("SELECT COUNT(*) FROM sales")->fetchColumn();
$salesValue=(float)$db->query("SELECT COALESCE(SUM(quantity*sale_price),0) FROM sales")->fetchColumn();
$paid=(float)$db->query("SELECT COALESCE(SUM(amount_paid),0) FROM sales")->fetchColumn();
$owed=(float)$db->query("SELECT COALESCE(SUM(GREATEST(quantity*sale_price+COALESCE(debts,0)-COALESCE(amount_paid,0)-COALESCE(discount,0),0)),0) FROM sales")->fetchColumn();
$rows=$db->query("SELECT s.id,s.sale_date,p.name AS product_name,s.quantity,s.amount_paid,s.amount_owed,s.payment_status,s.created_by_name FROM sales s LEFT JOIN products p ON p.id=s.product_id ORDER BY s.id DESC LIMIT 100")->fetchAll();
branch_page_header('Sales Monitoring');
echo'<h2>Branch Sales Monitoring</h2><div class="dashboard"><div class="card"><h3>Sales Records</h3><p>'.$salesCount.'</p></div><div class="card"><h3>Sales Value</h3><p>'.number_format($salesValue,2).' XAF</p></div><div class="card"><h3>Payments Received</h3><p>'.number_format($paid,2).' XAF</p></div><div class="card"><h3>Amount Owed</h3><p>'.number_format($owed,2).' XAF</p></div></div>';
echo'<div class="card" style="margin-top:20px"><h3>Recent Sales</h3><table class="table"><thead><tr><th>Sale</th><th>Date</th><th>Created By</th><th>Product</th><th>Quantity</th><th>Paid</th><th>Owed</th><th>Status</th></tr></thead><tbody>';foreach($rows as$r)echo'<tr><td>#'.(int)$r['id'].'</td><td>'.branch_h($r['sale_date']).'</td><td>'.branch_h($r['created_by_name']??'Unknown').'</td><td>'.branch_h($r['product_name']).'</td><td>'.(int)$r['quantity'].'</td><td>'.number_format((float)$r['amount_paid'],2).' XAF</td><td>'.number_format((float)$r['amount_owed'],2).' XAF</td><td>'.branch_h($r['payment_status']).'</td></tr>';if(!$rows)echo'<tr><td colspan="8">No sales recorded.</td></tr>';echo'</tbody></table></div>';branch_page_footer();
