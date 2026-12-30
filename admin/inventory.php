<?php
require_once '../includes/auth.php';
requireRole(['admin', 'production_manager', 'sales_agent']);
require_once '../includes/db_connect.php';

$pageTitle = 'Inventory Management';
$currentInventoryFilter = "
    EXISTS (SELECT 1 FROM purchases pu WHERE pu.product_id = products.id)
    OR EXISTS (SELECT 1 FROM production pr WHERE pr.product_id = products.id)
";

// Product stock is the current quantity; inventory rows provide optional location details.
$inventory = $pdo->query("
    SELECT p.id AS product_id, p.name AS product_name, p.price,
           COALESCE(p.stock_quantity, 0) AS quantity,
           CASE
               WHEN i.location IS NOT NULL THEN i.location
               WHEN EXISTS (
                   SELECT 1 FROM production pr WHERE pr.product_id = p.id
               ) THEN 'Main Warehouse'
               ELSE NULL
           END AS location,
           i.last_updated,
           (
               SELECT MAX(pr.production_date)
               FROM production pr
               WHERE pr.product_id = p.id
           ) AS latest_production_date
    FROM products p
    LEFT JOIN inventory i ON i.id = (
        SELECT i2.id
        FROM inventory i2
        WHERE i2.product_id = p.id
        ORDER BY i2.last_updated DESC, i2.id DESC
        LIMIT 1
    )
    WHERE EXISTS (
        SELECT 1 FROM purchases pu WHERE pu.product_id = p.id
    ) OR EXISTS (
        SELECT 1 FROM production pr WHERE pr.product_id = p.id
    )
    ORDER BY p.name
")->fetchAll();

// Keep products with no purchase or production history separate from current inventory.
$missingInventory = $pdo->query("
    SELECT p.id, p.name, p.stock_quantity
    FROM products p
    WHERE NOT EXISTS (
        SELECT 1 FROM purchases pu WHERE pu.product_id = p.id
    ) AND NOT EXISTS (
        SELECT 1 FROM production pr WHERE pr.product_id = p.id
    )
")->fetchAll();

$lowStockProducts = $pdo->query("
    SELECT id, name, COALESCE(stock_quantity, 0) AS stock_quantity
    FROM products
    WHERE COALESCE(stock_quantity, 0) < 10
      AND ($currentInventoryFilter)
    ORDER BY stock_quantity, name
")->fetchAll();
?>

<?php include '../includes/header.php'; ?>

<h2>Inventory Management</h2>

<div class="card">
    <h3>Current Inventory</h3>
    <div class="form-group" style="margin-bottom: 20px;">
        <input type="text" id="inventorySearch" placeholder="Search inventory by product name, location, or value..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
    </div>
    <table class="table" id="inventoryTable">
        <thead>
            <tr>
                <th>Product</th>
                <th>Quantity</th>
                <th>Location</th>
                <th>Value</th>
                <th>Last Updated</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($inventory as $item): ?>
            <tr>
                <td><?php echo htmlspecialchars($item['product_name']); ?></td>
                <td><?php echo $item['quantity']; ?></td>
                <td><?php echo htmlspecialchars($item['location'] ?? 'Not specified'); ?></td>
                <td><?php echo number_format($item['quantity'] * $item['price'], 2); ?> XAF</td>
                <td>
                    <?php if ($item['last_updated']): ?>
                        <?php echo date('Y-m-d H:i', strtotime($item['last_updated'])); ?>
                    <?php elseif ($item['latest_production_date']): ?>
                        <?php echo date('Y-m-d', strtotime($item['latest_production_date'])); ?>
                    <?php else: ?>
                        Not recorded
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h3>Low Stock Alert</h3>
    <?php if (!empty($lowStockProducts)): ?>
        <div class="error-message">These current inventory products have fewer than 10 units and may need restocking.</div>
        <table class="table">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Quantity Remaining</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lowStockProducts as $product): ?>
                <tr>
                    <td><?php echo htmlspecialchars($product['name']); ?></td>
                    <td style="color: red;"><?php echo $product['stock_quantity']; ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="success-message">No current inventory products are below 10 units.</div>
    <?php endif; ?>
</div>

<?php if (!empty($missingInventory)): ?>
<div class="card">
    <h3>Products Without Location Records</h3>
    <p>These products have never been purchased or produced, so they are kept separate from current inventory.</p>
    <div class="form-group" style="margin-bottom: 20px;">
        <input type="text" id="missingInventorySearch" placeholder="Search missing products by name..." style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
    </div>
    <table class="table" id="missingInventoryTable">
        <thead>
            <tr>
                <th>Product</th>
                <th>Current Stock</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($missingInventory as $product): ?>
            <tr>
                <td><?php echo htmlspecialchars($product['name']); ?></td>
                <td><?php echo $product['stock_quantity']; ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div class="card">
    <h3>Inventory Summary</h3>
    <?php
    $totalItems = $pdo->query("SELECT COALESCE(SUM(stock_quantity), 0) FROM products WHERE $currentInventoryFilter")->fetchColumn();
    $totalValue = $pdo->query("SELECT COALESCE(SUM(COALESCE(stock_quantity, 0) * price), 0) FROM products WHERE $currentInventoryFilter")->fetchColumn();
    $lowStock = count($lowStockProducts);
    ?>
    <p><strong>Total Items in Inventory:</strong> <?php echo $totalItems ?? 0; ?></p>
    <p><strong>Total Inventory Value:</strong> <?php echo number_format((float)($totalValue ?? 0), 2); ?> XAF</p>
    <p><strong>Products with Low Stock (< 10):</strong> <?php echo $lowStock ?? 0; ?></p>
</div>

<script>
// Search functionality for inventory tables
document.addEventListener('DOMContentLoaded', function() {
    // Main inventory search
    const inventorySearch = document.getElementById('inventorySearch');
    const inventoryTable = document.getElementById('inventoryTable');
    
    if (inventorySearch && inventoryTable) {
        inventorySearch.addEventListener('keyup', function() {
            const searchTerm = this.value.toLowerCase();
            const rows = inventoryTable.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
            
            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                const cells = row.getElementsByTagName('td');
                let found = false;
                
                // Search in product name, location, and value columns
                for (let j = 0; j < cells.length; j++) {
                    const cellText = cells[j].textContent.toLowerCase();
                    if (cellText.includes(searchTerm)) {
                        found = true;
                        break;
                    }
                }
                
                row.style.display = found ? '' : 'none';
            }
            
            // Show "No results found" message if no rows are visible
            updateNoResultsMessage(inventoryTable, rows, 'No inventory items found matching your search.');
        });
    }
    
    // Missing inventory search
    const missingInventorySearch = document.getElementById('missingInventorySearch');
    const missingInventoryTable = document.getElementById('missingInventoryTable');
    
    if (missingInventorySearch && missingInventoryTable) {
        missingInventorySearch.addEventListener('keyup', function() {
            const searchTerm = this.value.toLowerCase();
            const rows = missingInventoryTable.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
            
            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                const cells = row.getElementsByTagName('td');
                let found = false;
                
                // Search in product name and stock columns
                for (let j = 0; j < cells.length; j++) {
                    const cellText = cells[j].textContent.toLowerCase();
                    if (cellText.includes(searchTerm)) {
                        found = true;
                        break;
                    }
                }
                
                row.style.display = found ? '' : 'none';
            }
            
            // Show "No results found" message if no rows are visible
            updateNoResultsMessage(missingInventoryTable, rows, 'No missing products found matching your search.');
        });
    }
    
    // Function to show/hide "No results found" message
    function updateNoResultsMessage(table, rows, message) {
        let visibleRows = 0;
        for (let i = 0; i < rows.length; i++) {
            if (rows[i].style.display !== 'none') {
                visibleRows++;
            }
        }
        
        // Remove existing "no results" row
        const existingNoResults = table.querySelector('.no-results-row');
        if (existingNoResults) {
            existingNoResults.remove();
        }
        
        // Add "no results" row if needed
        if (visibleRows === 0 && rows.length > 0) {
            const tbody = table.getElementsByTagName('tbody')[0];
            const noResultsRow = document.createElement('tr');
            noResultsRow.className = 'no-results-row';
            noResultsRow.innerHTML = `<td colspan="100%" style="text-align: center; padding: 20px; color: #666; font-style: italic;">${message}</td>`;
            tbody.appendChild(noResultsRow);
        }
    }
    
    // Add search result counter
    function addSearchCounter(searchInput, table, itemName) {
        const counter = document.createElement('div');
        counter.style.cssText = 'margin-top: 10px; font-size: 14px; color: #666;';
        counter.id = searchInput.id + '_counter';
        searchInput.parentNode.appendChild(counter);
        
        function updateCounter() {
            const rows = table.getElementsByTagName('tbody')[0].getElementsByTagName('tr');
            let visibleCount = 0;
            let totalCount = 0;
            
            for (let i = 0; i < rows.length; i++) {
                if (!rows[i].classList.contains('no-results-row')) {
                    totalCount++;
                    if (rows[i].style.display !== 'none') {
                        visibleCount++;
                    }
                }
            }
            
            if (searchInput.value.trim() === '') {
                counter.textContent = `Showing all ${totalCount} ${itemName}`;
            } else {
                counter.textContent = `Showing ${visibleCount} of ${totalCount} ${itemName}`;
            }
        }
        
        searchInput.addEventListener('keyup', updateCounter);
        updateCounter(); // Initial count
    }
    
    // Add counters for both search inputs
    if (inventorySearch && inventoryTable) {
        addSearchCounter(inventorySearch, inventoryTable, 'inventory items');
    }
    
    if (missingInventorySearch && missingInventoryTable) {
        addSearchCounter(missingInventorySearch, missingInventoryTable, 'missing products');
    }
});
</script>

<?php include '../includes/footer.php'; ?>