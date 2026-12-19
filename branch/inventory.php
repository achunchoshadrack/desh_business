<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin','sales_agent','cashier']);
$db=branch_db();
$db->exec("CREATE TABLE IF NOT EXISTS inventory (id INT PRIMARY KEY AUTO_INCREMENT, product_id INT NULL, quantity INT NOT NULL, location VARCHAR(100) NULL, last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$rows=$db->query("
    SELECT p.id AS product_id,p.name AS product_name,p.price,
           COALESCE(p.stock_quantity,0) AS quantity,
           i.location,i.last_updated
    FROM products p
    LEFT JOIN inventory i ON i.id=(SELECT i2.id FROM inventory i2 WHERE i2.product_id=p.id ORDER BY i2.last_updated DESC,i2.id DESC LIMIT 1)
    ORDER BY p.name
")->fetchAll();
$missingInventory=$db->query("SELECT id,name,stock_quantity FROM products p WHERE NOT EXISTS (SELECT 1 FROM purchases pu WHERE pu.product_id=p.id) AND NOT EXISTS (SELECT 1 FROM production pr WHERE pr.product_id=p.id)")->fetchAll();
$lowStock=$db->query("SELECT id,name,COALESCE(stock_quantity,0) stock_quantity FROM products WHERE COALESCE(stock_quantity,0)<10 ORDER BY stock_quantity,name")->fetchAll();
branch_page_header('Inventory');
echo '<h2>Branch Inventory</h2>';
echo '<div class="dashboard"><div class="card"><h3>Low Stock Products</h3>';
foreach($lowStock as$r)echo'<p>'.branch_h($r['name']).': <strong>'.(int)$r['stock_quantity'].'</strong></p>';if(!$lowStock)echo'<p>No low stock products.</p>';
echo '</div></div>';
echo '<div class="card"><h3>Stock on Hand</h3><table class="table"><thead><tr><th>Product</th><th>Stock</th><th>Location</th><th>Unit Price</th><th>Stock Value</th><th>Last Updated</th></tr></thead><tbody>';
foreach($rows as $r){$value=(float)$r['quantity']*(float)$r['price'];echo'<tr><td>'.branch_h($r['product_name']).'</td><td>'.(int)$r['quantity'].'</td><td>'.branch_h($r['location']??'Not set').'</td><td>'.number_format((float)$r['price'],2).' XAF</td><td>'.number_format($value,2).' XAF</td><td>'.branch_h($r['last_updated']??'').'</td></tr>';}if(!$rows)echo'<tr><td colspan="6">No inventory recorded.</td></tr>';
echo '</tbody></table></div>';
echo '<div class="card" style="margin-top:20px"><h3>Products with No Purchase or Production History</h3><table class="table"><thead><tr><th>Product</th><th>Stock</th></tr></thead><tbody>';foreach($missingInventory as$r)echo'<tr><td>'.branch_h($r['name']).'</td><td>'.(int)$r['stock_quantity'].'</td></tr>';if(!$missingInventory)echo'<tr><td colspan="2">No products in this category.</td></tr>';echo'</tbody></table></div>';
branch_page_footer();
