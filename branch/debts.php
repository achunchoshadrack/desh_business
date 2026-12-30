<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','cashier','sales_agent']);
$db=branch_db();
$rows=$db->query("SELECT s.id,s.sale_date,p.name AS product_name,s.quantity*s.sale_price AS total,COALESCE(s.amount_paid,0) amount_paid,GREATEST(s.quantity*s.sale_price+COALESCE(s.debts,0)-COALESCE(s.amount_paid,0)-COALESCE(s.discount,0),0) balance FROM sales s LEFT JOIN products p ON p.id=s.product_id HAVING balance>0 ORDER BY s.id DESC")->fetchAll();
branch_page_header('Debts');
echo '<h2>Branch Sales Debts</h2><div class="card"><table class="table"><thead><tr><th>Sale</th><th>Date</th><th>Product</th><th>Total</th><th>Paid</th><th>Balance</th></tr></thead><tbody>';
foreach($rows as$r)echo'<tr><td>#'.(int)$r['id'].'</td><td>'.branch_h($r['sale_date']).'</td><td>'.branch_h($r['product_name']).'</td><td>'.number_format((float)$r['total'],2).' XAF</td><td>'.number_format((float)$r['amount_paid'],2).' XAF</td><td>'.number_format((float)$r['balance'],2).' XAF</td></tr>';if(!$rows)echo'<tr><td colspan="6">No outstanding branch debts.</td></tr>';
echo'</tbody></table></div>';branch_page_footer();
