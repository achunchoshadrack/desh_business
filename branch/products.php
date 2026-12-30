<?php
require_once __DIR__ . '/includes/bootstrap.php';
branch_require_roles(['central_admin','branch_boss','branch_admin']);
$db = branch_db(); $message=''; $error='';
$db->exec("CREATE TABLE IF NOT EXISTS categories (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) UNIQUE NOT NULL, picture VARCHAR(255) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active')");
$productColumnDetails=$db->query('SHOW COLUMNS FROM products')->fetchAll(PDO::FETCH_ASSOC);
$productColumns=array_column($productColumnDetails,'Field');
foreach(['supplier_id'=>'INT NULL','picture'=>'VARCHAR(255) NULL','status'=>"VARCHAR(20) NOT NULL DEFAULT 'active'"] as$c=>$d){if(!in_array($c,$productColumns,true))$db->exec("ALTER TABLE products ADD COLUMN $c $d");}
$stockColumn=array_values(array_filter($productColumnDetails,static fn($column)=>$column['Field']==='stock_quantity'))[0]??null;
if($stockColumn&&stripos((string)$stockColumn['Type'],'decimal')!==0)$db->exec('ALTER TABLE products MODIFY COLUMN stock_quantity DECIMAL(10,2) DEFAULT 0.00');
$editingProductId=filter_var($_SERVER['REQUEST_METHOD']==='POST'?(($_POST['action']??'')==='update_product'?($_POST['product_id']??null):null):($_GET['edit']??null),FILTER_VALIDATE_INT);
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!branch_verify_csrf()) $error='Session expired.';
    else {
        $action=$_POST['action']??'add_product';
        if ($action==='delete_product') {
            $deleteId=filter_var($_POST['product_id']??null,FILTER_VALIDATE_INT);
            if (!$deleteId) $error='Product not found.';
            else {
                try {
                    $delete=$db->prepare('DELETE FROM products WHERE id=?');
                    $delete->execute([$deleteId]);
                    if ($delete->rowCount()===0) $error='Product not found.';
                    else $message='Product deleted.';
                } catch (PDOException $exception) {
                    if ($exception->getCode()==='23000') $error='This product cannot be deleted because it has related records.';
                    else throw $exception;
                }
            }
        } else {
            $name=trim($_POST['name']??''); $price=filter_var($_POST['price']??null,FILTER_VALIDATE_FLOAT); $min=filter_var($_POST['minimum_selling_price']??null,FILTER_VALIDATE_FLOAT); $qty=filter_var($_POST['stock_quantity']??null,FILTER_VALIDATE_FLOAT); $category=trim($_POST['category']??''); $supplierValue=$_POST['supplier_id']??''; $supplierId=$supplierValue===''?null:filter_var($supplierValue,FILTER_VALIDATE_INT);
            $validInput=$name!=='' && $price!==false && $price>0 && $min!==false && $min>=0 && $qty!==false && $qty>=0 && ($supplierValue==='' || ($supplierId!==false && $supplierId>0));
            if (!$validInput) $error='Enter a product name, valid prices, non-negative stock and a valid supplier.';
            elseif ($action==='update_product') {
                $status=$_POST['status']??'';
                $exists=$db->prepare('SELECT id FROM products WHERE id=?');
                $exists->execute([$editingProductId]);
                if (!$editingProductId || !$exists->fetchColumn()) $error='Product not found.';
                elseif (!in_array($status,['active','inactive'],true)) $error='Select a valid product status.';
                else {
                    if ($supplierId!==null) {
                        $supplier=$db->prepare('SELECT id FROM suppliers WHERE id=?');
                        $supplier->execute([$supplierId]);
                        if (!$supplier->fetchColumn()) $error='Select a valid supplier.';
                    }
                    if (!$error) {
                        $update=$db->prepare('UPDATE products SET name=?, price=?, minimum_selling_price=?, stock_quantity=?, category=?, supplier_id=?, status=? WHERE id=?');
                        $update->execute([$name,$price,$min,$qty,$category?:null,$supplierId,$status,$editingProductId]);
                        $message='Product updated.';
                    }
                }
            } elseif ($action==='add_product') {
                $st=$db->prepare("INSERT INTO products (name, price, minimum_selling_price, stock_quantity, category, supplier_id, status) VALUES (?,?,?,?,?,?, 'active')");
                $st->execute([$name,$price,$min,$qty,$category?:null,$supplierId]); $message='Product added to this branch.';
            } else {
                $error='Invalid product action.';
            }
        }
    }
}
$suppliers=$db->query("SELECT id,name FROM suppliers ORDER BY name")->fetchAll();
$categories=$db->query("SELECT name FROM categories WHERE status='active' ORDER BY name")->fetchAll();
$rows=$db->query("SELECT p.*,s.name AS supplier_name FROM products p LEFT JOIN suppliers s ON s.id=p.supplier_id ORDER BY p.name")->fetchAll();
$editingProduct=null;
if ($editingProductId) {
    $editQuery=$db->prepare('SELECT * FROM products WHERE id=?');
    $editQuery->execute([$editingProductId]);
    $editingProduct=$editQuery->fetch()?:null;
    if (!$editingProduct && !$error) $error='Product not found.';
}
$totalProducts=count($rows);
$totalStock=array_sum(array_map(static fn($row)=>(float)$row['stock_quantity'],$rows));
$lowStockCount=count(array_filter($rows,static fn($row)=>(float)$row['stock_quantity']<10));
branch_page_header('Products');
echo '<h2>Branch Products &amp; Inventory</h2>';
if($message) echo '<div class="success-message">'.branch_h($message).'</div>'; if($error) echo '<div class="error-message">'.branch_h($error).'</div>';
echo '<div class="dashboard"><div class="card"><h3>Product Summary</h3><p><strong>Total Products:</strong> '.$totalProducts.'</p><p><strong>Total Stock Units:</strong> '.number_format($totalStock,2).'</p><p><strong>Low Stock Products:</strong> '.$lowStockCount.'</p></div></div>';
echo '<div class="card"><h3>Add Product</h3><form method="post">'.branch_csrf_field().'<div class="sale-customer-grid"><div class="form-group"><label>Product name</label><input name="name" required></div><div class="form-group"><label>Category</label><select name="category"><option value="">No category</option>';foreach($categories as$c)echo'<option value="'.branch_h($c['name']).'">'.branch_h($c['name']).'</option>';echo'</select></div></div><div class="sale-customer-grid"><div class="form-group"><label>Selling price (XAF)</label><input type="number" step="0.01" min="0.01" name="price" required></div><div class="form-group"><label>Minimum selling price (XAF)</label><input type="number" step="0.01" min="0" name="minimum_selling_price" value="0"></div></div><div class="sale-customer-grid"><div class="form-group"><label>Opening stock</label><input type="number" step="0.01" min="0" name="stock_quantity" value="0" required></div><div class="form-group"><label>Supplier</label><select name="supplier_id"><option value="">No supplier</option>';foreach($suppliers as$s)echo'<option value="'.(int)$s['id'].'">'.branch_h($s['name']).'</option>';echo'</select></div></div><button class="btn btn-primary">Save Product</button></form></div>';
if ($editingProduct): ?>
<div class="card"><h3>Edit Product</h3>
    <form method="post">
        <?= branch_csrf_field() ?>
        <input type="hidden" name="action" value="update_product">
        <input type="hidden" name="product_id" value="<?= (int)$editingProduct['id'] ?>">
        <div class="sale-customer-grid">
            <div class="form-group"><label>Product name</label><input name="name" value="<?= branch_h($editingProduct['name']) ?>" required></div>
            <div class="form-group"><label>Category</label><select name="category"><option value="">No category</option><?php if ($editingProduct['category'] && !in_array($editingProduct['category'],array_column($categories,'name'),true)): ?><option value="<?= branch_h($editingProduct['category']) ?>" selected><?= branch_h($editingProduct['category']) ?></option><?php endif; ?><?php foreach($categories as$c): ?><option value="<?= branch_h($c['name']) ?>" <?= $editingProduct['category']===$c['name']?'selected':'' ?>><?= branch_h($c['name']) ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="sale-customer-grid">
            <div class="form-group"><label>Selling price (XAF)</label><input type="number" step="0.01" min="0.01" name="price" value="<?= branch_h((string)$editingProduct['price']) ?>" required></div>
            <div class="form-group"><label>Minimum selling price (XAF)</label><input type="number" step="0.01" min="0" name="minimum_selling_price" value="<?= branch_h((string)$editingProduct['minimum_selling_price']) ?>" required></div>
        </div>
        <div class="sale-customer-grid">
            <div class="form-group"><label>Stock</label><input type="number" step="0.01" min="0" name="stock_quantity" value="<?= branch_h((string)$editingProduct['stock_quantity']) ?>" required></div>
            <div class="form-group"><label>Supplier</label><select name="supplier_id"><option value="">No supplier</option><?php foreach($suppliers as$s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$editingProduct['supplier_id']===(int)$s['id']?'selected':'' ?>><?= branch_h($s['name']) ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="form-group"><label>Status</label><select name="status"><option value="active" <?= ($editingProduct['status']??'active')==='active'?'selected':'' ?>>Active</option><option value="inactive" <?= ($editingProduct['status']??'')==='inactive'?'selected':'' ?>>Inactive</option></select></div>
        <button class="btn btn-primary">Update Product</button> <a class="btn btn-secondary" href="products.php">Cancel</a>
    </form>
</div>
<?php endif;
echo '<div class="card" style="margin-top:20px"><h3>Branch Catalogue</h3><div style="overflow-x:auto"><table class="table"><thead><tr><th>Product</th><th>Category</th><th>Supplier</th><th>Price</th><th>Minimum</th><th>Stock</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
foreach($rows as $r) echo '<tr><td>'.branch_h($r['name']).'</td><td>'.branch_h($r['category']).'</td><td>'.branch_h($r['supplier_name']??'').'</td><td>'.number_format((float)$r['price'],2).'</td><td>'.number_format((float)$r['minimum_selling_price'],2).'</td><td>'.number_format((float)$r['stock_quantity'],2).'</td><td>'.branch_h($r['status']??'active').'</td><td><a class="btn btn-secondary" href="products.php?edit='.(int)$r['id'].'">Edit</a> <form method="post" style="display:inline" onsubmit="return confirm(\'Delete this product? This cannot be undone.\')">'.branch_csrf_field().'<input type="hidden" name="action" value="delete_product"><input type="hidden" name="product_id" value="'.(int)$r['id'].'"><button class="btn btn-danger" type="submit">Delete</button></form></td></tr>';
if(!$rows) echo '<tr><td colspan="8">No branch products yet.</td></tr>';
echo '</tbody></table></div></div>';
branch_page_footer();
