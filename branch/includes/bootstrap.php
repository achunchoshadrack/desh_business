<?php
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/../../includes/db_connect.php';
require_once __DIR__ . '/../../includes/company_helper.php';
if (!isset($_SESSION['branch_csrf_token'])) $_SESSION['branch_csrf_token'] = bin2hex(random_bytes(32));
/** @param mixed $v */
function branch_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function branch_csrf_field(): string { return '<input type="hidden" name="csrf_token" value="' . branch_h($_SESSION['branch_csrf_token']) . '">'; }
function branch_verify_csrf() {
    return isset($_POST['csrf_token'], $_SESSION['branch_csrf_token']) &&
        hash_equals($_SESSION['branch_csrf_token'], (string)$_POST['csrf_token']);
}
function branch_is_central() {
    return isset($_SESSION['user_id']) && in_array($_SESSION['role'] ?? '', ['admin','boss_ceo'], true)
        && empty($_SESSION['branch_user_id']);
}
function branch_is_staff() { return !empty($_SESSION['branch_user_id']) && !empty($_SESSION['branch_id']); }
function branch_role() {
    if (branch_is_central()) return 'central_admin';
    return $_SESSION['branch_role'] ?? '';
}
function branch_require_roles(array $roles) {
    if (!branch_is_central() && !branch_is_staff()) {
        header('Location: login.php'); exit;
    }
    if (branch_is_staff()) {
        global $pdo;
        $stmt = $pdo->prepare("SELECT u.status, b.status AS branch_status FROM branch_users u JOIN branches b ON b.id = u.branch_id WHERE u.id = ? AND u.branch_id = ?");
        $stmt->execute([(int)$_SESSION['branch_user_id'], (int)$_SESSION['branch_id']]);
        $account = $stmt->fetch();
        if (!$account || $account['status'] !== 'active' || $account['branch_status'] !== 'active') {
            unset($_SESSION['branch_id'], $_SESSION['branch_name'], $_SESSION['branch_db'], $_SESSION['branch_user_id'], $_SESSION['branch_role'], $_SESSION['branch_username'], $_SESSION['branch_central_access'], $_SESSION['branch_otp_user_id']);
            header('Location: login.php'); exit;
        }
    }
    if (!in_array(branch_role(), $roles, true)) {
        http_response_code(403); exit('Access denied for this branch role.');
    }
}
function branch_db(): PDO {
    global $pdo;
    if (!branch_is_staff() && !branch_is_central()) {
        header('Location: login.php'); exit;
    }
    $id = (int)($_SESSION['branch_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT id, branch_name, database_name, status FROM branches WHERE id=?");
    $stmt->execute([$id]);
    $branch = $stmt->fetch();
    if (!$branch || $branch['status'] !== 'active') {
        unset($_SESSION['branch_id'], $_SESSION['branch_name'], $_SESSION['branch_db']);
        http_response_code(403); exit('This branch is unavailable.');
    }
    $cfg = require __DIR__ . '/../../config/database.php';
    $dbName = $branch['database_name'];
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbName)) throw new RuntimeException('Invalid branch database configuration.');
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $cfg['host'] ?? 'localhost', (int)($cfg['port'] ?? 3306), $dbName);
    $branchPdo = new PDO($dsn, $cfg['username'] ?? 'root', $cfg['password'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
    if ($branchPdo->query("SHOW TABLES LIKE 'sales'")->fetchColumn()) {
        $discountColumn = $branchPdo->query("SHOW COLUMNS FROM sales LIKE 'discount'")->fetch();
        if (!$discountColumn) {
            $branchPdo->exec('ALTER TABLE sales ADD COLUMN discount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER amount_paid');
        }
    }
    return $branchPdo;
}
function branch_page_header(string $title): void {
    $name = $_SESSION['branch_name'] ?? 'Branch';
    global $pdo;
    $company = getCompanyInfo($pdo);
    $logo = '../' . getCompanyLogoPath($company);
    $role = branch_role();
    $canManage = in_array($role, ['central_admin','branch_boss','branch_admin'], true);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.branch_h($title).' - '.branch_h($name).'</title><link rel="stylesheet" href="../css/style.css?v=' . filemtime(__DIR__ . '/../../css/style.css') . '"><link rel="stylesheet" href="../css/branch-main-office.css"></head><body>';
    echo '<div class="buildmart-utility-bar"><div>Delivery &amp; Building Services</div><div class="buildmart-utility-links"><span>Secure Service</span><span>Support</span></div></div>';
    echo '<nav class="nav"><div class="container"><div style="display:flex;align-items:center;gap:10px;"><img src="'.branch_h($logo).'" alt="Company logo" style="height:40px;max-width:100px;object-fit:contain;"><h1>'.branch_h($name).' - Branch Office</h1></div><button class="hamburger" aria-label="Toggle menu"><span></span><span></span><span></span></button><ul class="nav-links"><li><a href="logout.php">Logout</a></li></ul></div><button type="button" class="sidebar-toggle" aria-controls="app-sidebar" aria-expanded="false" aria-label="Show sidebar">&gt;</button></nav>';
    echo '<div class="layout"><aside class="sidebar" id="app-sidebar" aria-label="Branch navigation"><div class="sidebar-header"><h2>Branch Panel</h2></div><ul class="sidebar-menu">';
    echo '<li><a href="dashboard.php">📊 Dashboard</a></li>';
    if ($canManage) echo '<li><a href="products.php">📦 Products</a></li>';
    if ($canManage) echo '<li><a href="categories.php">🏷️ Categories</a></li>';
    if ($canManage) echo '<li><a href="suppliers.php">🏭 Suppliers</a></li>';
    if ($canManage) echo '<li><a href="purchases.php">🛒 Purchases</a></li>';
    echo '<li><a href="inventory.php">📋 Inventory</a></li>';
    if ($canManage) echo '<li><a href="stock_correction.php">⚖️ Stocks Correction</a></li>';
    if (in_array($role, ['central_admin','branch_boss','branch_admin','sales_agent'], true)) echo '<li><a href="stock_transfers.php">↔️ Stock Transfers</a></li>';
    echo '<li><a href="record_sales.php">💰 Record Sales</a></li>';
    echo '<li><a href="sales.php">💰 Sales</a></li>';
    if (in_array($role, ['central_admin','branch_boss','branch_admin','cashier'], true)) echo '<li><a href="payments.php">💳 Payments</a></li>';
    if (in_array($role, ['central_admin','branch_boss','branch_admin'], true)) echo '<li><a href="worker_payments.php">💳 Worker Payments</a></li>';
    echo '<li><a href="debts.php">💸 Debts</a></li>';
    if ($canManage) echo '<li><a href="supplies.php">🔧 Supplies</a></li>';
    if ($canManage) echo '<li><a href="workers.php">👥 Workers</a></li>';
    if ($canManage) echo '<li><a href="production.php">🏭 Production</a></li>';
    if ($canManage) echo '<li><a href="assets.php">🏢 Assets</a></li>';
    echo '<li><a href="monitoring.php">📈 Sales Monitoring</a></li>';
    if ($canManage || $role === 'cashier') echo '<li><a href="expenses.php">💸 Expenses</a></li>';
    if ($canManage) echo '<li><a href="reports.php">📑 Financial Reports</a></li>';
    if ($canManage) echo '<li><a href="financial_statements.php">📑 Financial Statements</a></li>';
    if ($canManage) echo '<li><a href="action_log.php">🕘 System Action Log</a></li>';
    if ($canManage) echo '<li><a href="company_setup.php">🏢 Branch Setup</a></li>';
    if (in_array($role, ['central_admin','branch_boss','branch_admin','cashier'], true)) echo '<li><a href="cashier.php">💳 Cashier</a></li>';
    if ($canManage) echo '<li><a href="users.php">👤 Branch Users</a></li>';
    echo '<li><a href="profile.php">👤 Profile</a></li>';
    if (branch_is_central()) echo '<li><a href="../admin/branches.php">🏢 Branch Management</a></li>';
    echo '<li><a href="logout.php">🚪 Logout</a></li>';
    echo '</ul></aside><main class="main-content">';
}
function branch_page_footer() {
    echo '</main></div>';
    echo '<footer class="site-footer"><div class="site-footer-bottom">&copy; ' . date('Y') . ' ' . branch_h(($_SESSION['branch_name'] ?? 'Branch') . ' Branch') . '</div></footer>';
    echo '<script src="../js/searchable-dropdown.js"></script><script>
document.addEventListener("DOMContentLoaded", function() {
 const sidebarToggle=document.querySelector(".sidebar-toggle"), sidebar=document.querySelector("#app-sidebar"), layout=sidebar&&sidebar.closest(".layout"), hamburger=document.querySelector(".hamburger"), navLinks=document.querySelector(".nav-links");
 if(sidebarToggle&&sidebar&&layout){const mq=window.matchMedia("(max-width:1100px)");const setOpen=(open)=>{if(!mq.matches){layout.classList.toggle("sidebar-collapsed",!open);document.body.classList.toggle("sidebar-collapsed",!open);layout.classList.remove("sidebar-open")}else{layout.classList.toggle("sidebar-open",open);layout.classList.remove("sidebar-collapsed");document.body.classList.remove("sidebar-collapsed")}sidebarToggle.setAttribute("aria-expanded",String(open));sidebarToggle.textContent=open?"<":">";};sidebarToggle.addEventListener("click",()=>{const isOpen=!mq.matches?!layout.classList.contains("sidebar-collapsed"):layout.classList.contains("sidebar-open");setOpen(!isOpen)});document.addEventListener("keydown",(e)=>{if(e.key==="Escape")setOpen(false)});setOpen(!mq.matches);mq.addEventListener("change",()=>setOpen(!mq.matches));}
 if(hamburger&&navLinks){hamburger.addEventListener("click",()=>{hamburger.classList.toggle("active");navLinks.classList.toggle("active")});}
 document.querySelectorAll(".main-content table").forEach(table=>{
   table.classList.add("table");
 });
 if(window.matchMedia("(max-width:768px)").matches){
   document.querySelectorAll("table.table").forEach(table=>{
     const headers=[...table.querySelectorAll("thead th")].map(h=>h.textContent.trim());
     table.querySelectorAll("tbody tr").forEach(row=>[...row.children].forEach((cell,i)=>{
       if(!cell.hasAttribute("colspan"))cell.setAttribute("data-label",headers[i]||"");
     }))
   })
 }
});
</script></body></html>';
}
