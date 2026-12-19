<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db = branch_db(); $message=''; $error='';
$db->exec("CREATE TABLE IF NOT EXISTS categories (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) UNIQUE NOT NULL, picture VARCHAR(255) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active')");
$productColumns=$db->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_COLUMN);
foreach(['supplier_id'=>'INT NULL','picture'=>'VARCHAR(255) NULL','status'=>"VARCHAR(20) NOT NULL DEFAULT 'active'"] as$c=>$d){if(!in_array($c,$productColumns,true))$db->exec("ALTER TABLE products ADD COLUMN $c $d");}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!branch_verify_csrf()) $error='Session expired.';
    else {
        $name=trim($_POST['name']??''); $price=(float)($_POST['price']??0); $min=(float)($_POST['minimum_selling_price']??0); $qty=(int)($_POST['stock_quantity']??0); $category=trim($_POST['category']??''); $supplierId=filter_var($_POST['supplier_id']??null,FILTER_VALIDATE_INT);
        if ($name==='' || $price<=0 || $qty<0) $error='Enter a product name, valid price and non-negative stock.';
        else {
            $st=$db->prepare("INSERT INTO products (name, price, minimum_selling_price, stock_quantity, category, supplier_id, status) VALUES (?,?,?,?,?,?, 'active')");
            $st->execute([$name,$price,$min,$qty,$category?:null,$supplierId ?: null]); $message='Product added to this branch.';
        }
    }
}
$suppliers=$db->query("SELECT id,name FROM suppliers ORDER BY name")->fetchAll();
$categories=$db->query("SELECT name FROM categories WHERE status='active' ORDER BY name")->fetchAll();
$rows=$db->query("SELECT p.*,s.name AS supplier_name FROM products p LEFT JOIN suppliers s ON s.id=p.supplier_id ORDER BY p.name")->fetchAll();
$totalProducts=count($rows);
$totalStock=array_sum(array_map(static fn($row)=>(int)$row['stock_quantity'],$rows));
$lowStockCount=count(array_filter($rows,static fn($row)=>(int)$row['stock_quantity']<10));
branch_page_header('Products');
echo '<h2>Branch Products &amp; Inventory</h2>';
if($message) echo '<div class="success-message">'.branch_h($message).'</div>'; if($error) echo '<div class="error-message">'.branch_h($error).'</div>';
echo '<div class="dashboard"><div class="card"><h3>Product Summary</h3><p><strong>Total Products:</strong> '.$totalProducts.'</p><p><strong>Total Stock Units:</strong> '.$totalStock.'</p><p><strong>Low Stock Products:</strong> '.$lowStockCount.'</p></div></div>';
echo '<div class="card"><h3>Add Product</h3><form method="post">'.branch_csrf_field().'<div class="sale-customer-grid"><div class="form-group"><label>Product name</label><input name="name" required></div><div class="form-group"><label>Category</label><select name="category"><option value="">No category</option>';foreach($categories as$c)echo'<option value="'.branch_h($c['name']).'">'.branch_h($c['name']).'</option>';echo'</select></div></div><div class="sale-customer-grid"><div class="form-group"><label>Selling price (XAF)</label><input type="number" step="0.01" min="0.01" name="price" required></div><div class="form-group"><label>Minimum selling price (XAF)</label><input type="number" step="0.01" min="0" name="minimum_selling_price" value="0"></div></div><div class="sale-customer-grid"><div class="form-group"><label>Opening stock</label><input type="number" min="0" name="stock_quantity" value="0" required></div><div class="form-group"><label>Supplier</label><select name="supplier_id"><option value="">No supplier</option>';foreach($suppliers as$s)echo'<option value="'.(int)$s['id'].'">'.branch_h($s['name']).'</option>';echo'</select></div></div><button class="btn btn-primary">Save Product</button></form></div>';
echo '<div class="card" style="margin-top:20px"><h3>Branch Catalogue</h3><div style="overflow-x:auto"><table class="table"><thead><tr><th>Product</th><th>Category</th><th>Supplier</th><th>Price</th><th>Minimum</th><th>Stock</th><th>Status</th></tr></thead><tbody>';
foreach($rows as $r) echo '<tr><td>'.branch_h($r['name']).'</td><td>'.branch_h($r['category']).'</td><td>'.branch_h($r['supplier_name']??'').'</td><td>'.number_format((float)$r['price'],2).'</td><td>'.number_format((float)$r['minimum_selling_price'],2).'</td><td>'.(int)$r['stock_quantity'].'</td><td>'.branch_h($r['status']??'active').'</td></tr>';
if(!$rows) echo '<tr><td colspan="7">No branch products yet.</td></tr>';
echo '</tbody></table></div></div>';
branch_page_footer();
