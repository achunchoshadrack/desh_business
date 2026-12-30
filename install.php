<?php
declare(strict_types=1);

session_start();
header('Cache-Control: no-store, private');

$remoteAddress = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
if (!in_array($remoteAddress, array('127.0.0.1', '::1', '::ffff:127.0.0.1'), true)) {
    http_response_code(403);
    exit('Run the installer from this computer.');
}

$configDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'config';
$configPath = $configDirectory . DIRECTORY_SEPARATOR . 'database.php';
$installed = is_file($configPath);
$csrfToken = isset($_SESSION['install_csrf_token'])
    ? $_SESSION['install_csrf_token']
    : bin2hex(random_bytes(32));
$_SESSION['install_csrf_token'] = $csrfToken;

$values = array(
    'host' => 'localhost',
    'port' => '3306',
    'database' => 'desh_business',
    'db_username' => 'root',
    'admin_username' => '',
    'admin_email' => ''
);
$errors = array();
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$installed) {
    foreach ($values as $key => $default) {
        if (isset($_POST[$key]) && is_string($_POST[$key])) {
            $values[$key] = trim($_POST[$key]);
        }
    }

    $dbPassword = isset($_POST['db_password']) && is_string($_POST['db_password'])
        ? $_POST['db_password']
        : '';
    $adminPassword = isset($_POST['admin_password']) && is_string($_POST['admin_password'])
        ? $_POST['admin_password']
        : '';
    $confirmPassword = isset($_POST['confirm_password']) && is_string($_POST['confirm_password'])
        ? $_POST['confirm_password']
        : '';
    $postedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : '';

    if (!hash_equals($csrfToken, $postedToken)) {
        $errors[] = 'Your installation session expired. Reload this page and try again.';
    }
    if ($values['host'] === '' || strlen($values['host']) > 253 ||
        preg_match('/[\s;\/\\\\]/', $values['host'])) {
        $errors[] = 'Enter a valid MySQL server host.';
    }
    $port = filter_var($values['port'], FILTER_VALIDATE_INT, array(
        'options' => array('min_range' => 1, 'max_range' => 65535)
    ));
    if ($port === false) {
        $errors[] = 'Enter a valid MySQL port between 1 and 65535.';
    }
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $values['database'])) {
        $errors[] = 'Use a database name with up to 64 letters, numbers, or underscores.';
    }
    if ($values['db_username'] === '' || strlen($values['db_username']) > 128) {
        $errors[] = 'Enter a valid MySQL username.';
    }
    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $values['admin_username'])) {
        $errors[] = 'The admin username must be 3–50 characters using letters, numbers, dots, underscores, or hyphens.';
    }
    if (strlen($values['admin_email']) > 100 ||
        filter_var($values['admin_email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'Enter a valid admin email address (maximum 100 characters).';
    }
    if (strlen($adminPassword) < 12 || strlen($adminPassword) > 72) {
        $errors[] = 'The admin password must be between 12 and 72 bytes.';
    }
    if ($adminPassword !== $confirmPassword) {
        $errors[] = 'The admin password and confirmation do not match.';
    }
    if (!extension_loaded('pdo_mysql') ||
        !in_array('mysql', PDO::getAvailableDrivers(), true)) {
        $errors[] = 'Enable the PDO MySQL extension in Laragon PHP, then restart Apache.';
    }
    if (is_file($configPath)) {
        $errors[] = 'This application is already configured.';
        $installed = true;
    }

    if (!$errors) {
        try {
            $serverDsn = sprintf(
                'mysql:host=%s;port=%d;charset=utf8mb4',
                $values['host'],
                $port
            );
            $serverPdo = new PDO($serverDsn, $values['db_username'], $dbPassword, array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ));

            $databaseIdentifier = '`' . $values['database'] . '`';
            $serverPdo->exec(
                'CREATE DATABASE IF NOT EXISTS ' . $databaseIdentifier .
                ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );

            $databaseDsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $values['host'],
                $port,
                $values['database']
            );
            $pdo = new PDO($databaseDsn, $values['db_username'], $dbPassword, array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ));

            $schema = array(
                <<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INT PRIMARY KEY AUTO_INCREMENT,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    email VARCHAR(100) NULL UNIQUE,
    role ENUM('admin', 'boss_ceo', 'secretary', 'production_manager', 'production_sales_delivery_manager', 'cashier', 'worker', 'sales_agent', 'customer') NOT NULL,
    full_name VARCHAR(255) NULL,
    id_number VARCHAR(100) NULL,
    date_of_birth DATE NULL,
    photo VARCHAR(255) NULL,
    phone VARCHAR(50) NULL,
    address TEXT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'active',
    otp_code VARCHAR(6) NULL,
    otp_expiry DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS action_audit (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(50) NOT NULL,
    entity_id INT NULL,
    details TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_action_audit_created_at (created_at),
    INDEX idx_action_audit_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS suppliers (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    contact_info VARCHAR(255) NULL,
    address TEXT NULL,
    payment_method ENUM('cash', 'momo', 'bank', 'both') NOT NULL DEFAULT 'cash',
    momo_provider VARCHAR(32) NULL,
    momo_account_number VARCHAR(100) NULL,
    momo_account_name VARCHAR(100) NULL,
    bank_name VARCHAR(100) NULL,
    bank_account_number VARCHAR(100) NULL,
    bank_account_name VARCHAR(100) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS categories (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL UNIQUE,
    picture VARCHAR(255) NULL,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS products (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    description TEXT NULL,
    price DECIMAL(10,2) NOT NULL,
    category VARCHAR(50) NULL,
    quality VARCHAR(100) DEFAULT 'good',
    minimum_selling_price DECIMAL(10,2) DEFAULT 0.00,
    stock_quantity DECIMAL(10,2) DEFAULT 0.00,
    supplier_id INT NULL,
    picture VARCHAR(255) NULL,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_products_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS purchases (
    id INT PRIMARY KEY AUTO_INCREMENT,
    purchase_order_id INT NULL,
    supplier_id INT NULL,
    product_id INT NULL,
    quantity INT NOT NULL,
    qty_received INT NOT NULL DEFAULT 0,
    qty_not_received INT NOT NULL DEFAULT 0,
    amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    amount_owed DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    purchase_price DECIMAL(10,2) NOT NULL,
    purchase_date DATE NOT NULL,
    payment_method ENUM('cash', 'momo', 'bank') NOT NULL DEFAULT 'cash',
    CONSTRAINT fk_purchases_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
    CONSTRAINT fk_purchases_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS inventory (
    id INT PRIMARY KEY AUTO_INCREMENT,
    product_id INT NULL,
    quantity INT NOT NULL,
    location VARCHAR(100) NULL,
    last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_inventory_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS stock_corrections (
    id INT PRIMARY KEY AUTO_INCREMENT,
    product_id INT NULL,
    product_name VARCHAR(100) NOT NULL,
    system_quantity_before INT NOT NULL,
    physical_quantity INT NOT NULL,
    adjustment INT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    corrected_by INT NULL,
    corrected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_stock_corrections_product_id (product_id),
    INDEX idx_stock_corrections_corrected_at (corrected_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS workers (
    id INT PRIMARY KEY AUTO_INCREMENT,
    user_id INT NULL,
    name VARCHAR(100) NOT NULL,
    position VARCHAR(50) NULL,
    salary DECIMAL(10,2) NULL,
    hire_date DATE NULL,
    full_name VARCHAR(255) NULL,
    id_number VARCHAR(100) NULL,
    date_of_birth DATE NULL,
    photo VARCHAR(255) NULL,
    phone VARCHAR(50) NULL,
    address TEXT NULL,
    CONSTRAINT fk_workers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS sales (
    id INT PRIMARY KEY AUTO_INCREMENT,
    sale_order_id INT NULL,
    customer_id INT NULL,
    product_id INT NULL,
    quantity INT NOT NULL,
    sale_price DECIMAL(10,2) NOT NULL,
    sale_date DATE NOT NULL,
    payment_status ENUM('pending', 'partial', 'paid', 'overdue') NOT NULL DEFAULT 'pending',
    amount_paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    discount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    debts DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    amount_owed DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    delivery_status ENUM('loading', 'on_road', 'delivered', 'pending', 'cancelled') NOT NULL DEFAULT 'loading',
    due_date DATE NULL,
    qty_received INT NOT NULL DEFAULT 0,
    qty_not_received INT NOT NULL DEFAULT 0,
    created_by_name VARCHAR(255) NULL,
    notes TEXT NULL,
    CONSTRAINT fk_sales_customer FOREIGN KEY (customer_id) REFERENCES users(id),
    CONSTRAINT fk_sales_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS sale_deletion_requests (
    id INT PRIMARY KEY AUTO_INCREMENT,
    sale_order_id INT NOT NULL,
    requested_by INT NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    reviewed_by INT NULL,
    requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_sale_deletion_requests_order_status (sale_order_id, status),
    INDEX idx_sale_deletion_requests_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS orders (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NULL,
    order_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    status ENUM('pending', 'processing', 'shipped', 'delivered', 'cancelled') DEFAULT 'pending',
    total_amount DECIMAL(10,2) NULL,
    CONSTRAINT fk_orders_customer FOREIGN KEY (customer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS order_items (
    id INT PRIMARY KEY AUTO_INCREMENT,
    order_id INT NULL,
    product_id INT NULL,
    quantity INT NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    CONSTRAINT fk_order_items_order FOREIGN KEY (order_id) REFERENCES orders(id),
    CONSTRAINT fk_order_items_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS payments (
    id INT PRIMARY KEY AUTO_INCREMENT,
    worker_id INT NULL,
    sale_id INT NULL,
    customer_id INT NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_method ENUM('cash', 'bank_transfer', 'mobile_money', 'credit') DEFAULT 'cash',
    payment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    received_by INT NULL,
    description TEXT NULL,
    notes TEXT NULL,
    payment_month VARCHAR(10) NULL,
    total_working_days INT NULL,
    days_worked INT NULL,
    debts_advance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    paid_by INT NULL,
    sanctions_fines DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    incentives DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    net_payable DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payments_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE SET NULL,
    CONSTRAINT fk_payments_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
    CONSTRAINT fk_payments_customer FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_payments_received_by FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS production (
    id INT PRIMARY KEY AUTO_INCREMENT,
    product_id INT NULL,
    materials_used JSON NULL,
    quantity_produced INT NOT NULL,
    production_date DATE NOT NULL,
    created_by_name VARCHAR(255) NULL,
    CONSTRAINT fk_production_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS production_materials (
    id INT PRIMARY KEY AUTO_INCREMENT,
    production_id INT NULL,
    material_id INT NULL,
    quantity_used INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_production_materials_production FOREIGN KEY (production_id) REFERENCES production(id),
    CONSTRAINT fk_production_materials_product FOREIGN KEY (material_id) REFERENCES products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS supplies (
    id INT PRIMARY KEY AUTO_INCREMENT,
    product_id INT NULL,
    supplier_id INT NULL,
    quantity_supplied INT NOT NULL,
    supply_date DATE NOT NULL,
    CONSTRAINT fk_supplies_product FOREIGN KEY (product_id) REFERENCES products(id),
    CONSTRAINT fk_supplies_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS receipts (
    id INT PRIMARY KEY AUTO_INCREMENT,
    order_id INT NULL UNIQUE,
    receipt_content TEXT NULL,
    generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_receipts_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS financial_reports (
    id INT PRIMARY KEY AUTO_INCREMENT,
    type ENUM('income_statement', 'balance_sheet') NOT NULL,
    period VARCHAR(20) NOT NULL,
    data JSON NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS expenses (
    id INT PRIMARY KEY AUTO_INCREMENT,
    description VARCHAR(255) NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    category VARCHAR(100) NOT NULL,
    expense_date DATE NOT NULL,
    created_by INT NULL,
    created_by_name VARCHAR(255) NULL,
    is_paid TINYINT(1) NOT NULL DEFAULT 0,
    paid_to VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_expenses_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS assets (
    id INT PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    description TEXT NULL,
    asset_type ENUM('fixed', 'current', 'intangible') NOT NULL DEFAULT 'fixed',
    category VARCHAR(50) NULL,
    acquisition_date DATE NOT NULL,
    acquisition_cost DECIMAL(15,2) NOT NULL,
    current_value DECIMAL(15,2) NULL,
    depreciation_method ENUM('straight_line', 'declining_balance', 'none') DEFAULT 'none',
    useful_life_years INT NULL,
    accumulated_depreciation DECIMAL(15,2) DEFAULT 0.00,
    location VARCHAR(100) NULL,
    status ENUM('active', 'disposed', 'sold') DEFAULT 'active',
    disposal_date DATE NULL,
    disposal_value DECIMAL(15,2) NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_assets_type (asset_type),
    KEY idx_assets_category (category),
    KEY idx_assets_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS company_settings (
    id INT PRIMARY KEY AUTO_INCREMENT,
    company_name VARCHAR(255) DEFAULT '',
    logo VARCHAR(255) DEFAULT '',
    slogan VARCHAR(255) DEFAULT '',
    contact_info VARCHAR(255) DEFAULT '',
    address TEXT NULL,
    registration_name VARCHAR(255) DEFAULT '',
    registration_documents VARCHAR(255) DEFAULT '',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS debt_management (
    id INT PRIMARY KEY AUTO_INCREMENT,
    customer_id INT NOT NULL UNIQUE,
    total_debt DECIMAL(10,2) DEFAULT 0.00,
    last_payment_date DATE NULL,
    payment_plan TEXT NULL,
    status ENUM('active', 'settled', 'defaulted') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_debt_customer FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS order_tracking (
    id INT PRIMARY KEY AUTO_INCREMENT,
    sale_id INT NOT NULL,
    status ENUM('ordered', 'confirmed', 'prepared', 'delivered', 'cancelled') DEFAULT 'ordered',
    quantity_delivered INT DEFAULT 0,
    delivery_date DATETIME NULL,
    worker_id INT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_order_tracking_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
    CONSTRAINT fk_order_tracking_worker FOREIGN KEY (worker_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS financial_year_opening_balances (
    fiscal_year INT PRIMARY KEY,
    opening_balance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
    imported_from_year INT NOT NULL,
    imported_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
                ,
                <<<'SQL'
CREATE TABLE IF NOT EXISTS software_license (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    activation_key TEXT NOT NULL,
    activated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL
            );

            foreach ($schema as $statement) {
                $pdo->exec($statement);
            }

            $companyCount = (int) $pdo->query('SELECT COUNT(*) FROM company_settings')->fetchColumn();
            if ($companyCount === 0) {
                $stmt = $pdo->prepare('
                    INSERT INTO company_settings (company_name, slogan, contact_info, address)
                    VALUES (?, ?, ?, ?)
                ');
                $stmt->execute([
                    'Gods Firm Ltd',
                    'Dealer in Roofing Sheets, Accessories of all qualities and thickness and building materials',
                    '+237 674 290 419 / 652 462 625 / 673 689 292',
                    'Meta Quarters (behind crystal hotel)'
                ]);
            }

            $existingAdminQuery = $pdo->prepare(
                'SELECT username, email, password, role FROM users WHERE username = ? OR email = ? LIMIT 1'
            );
            $existingAdminQuery->execute(array($values['admin_username'], $values['admin_email']));
            $existingAdmin = $existingAdminQuery->fetch();
            if ($existingAdmin) {
                if ($existingAdmin['username'] !== $values['admin_username'] ||
                    $existingAdmin['email'] !== $values['admin_email'] ||
                    $existingAdmin['role'] !== 'admin' ||
                    !password_verify($adminPassword, $existingAdmin['password'])) {
                    throw new RuntimeException(
                        'An account with that username or email already exists. Choose another account or use the existing admin credentials.'
                    );
                }
            } else {
                $passwordHash = password_hash($adminPassword, PASSWORD_DEFAULT);
                if ($passwordHash === false) {
                    throw new RuntimeException('The admin password could not be securely hashed.');
                }
                $createAdmin = $pdo->prepare(
                    'INSERT INTO users (username, password, email, role) VALUES (?, ?, ?, ?)'
                );
                $createAdmin->execute(array(
                    $values['admin_username'],
                    $passwordHash,
                    $values['admin_email'],
                    'admin'
                ));
            }

            if (!is_dir($configDirectory) &&
                !mkdir($configDirectory, 0755, true) &&
                !is_dir($configDirectory)) {
                throw new RuntimeException('Could not create the config directory. Check Laragon folder permissions.');
            }
            if (!is_writable($configDirectory)) {
                throw new RuntimeException('The config directory is not writable by PHP. Check Laragon folder permissions.');
            }

            $databaseConfig = array(
                'host' => $values['host'],
                'port' => (int) $port,
                'database' => $values['database'],
                'username' => $values['db_username'],
                'password' => $dbPassword
            );
            $configContents = "<?php\nreturn " . var_export($databaseConfig, true) . ";\n";
            $temporaryConfigPath = tempnam($configDirectory, '.database-');
            if ($temporaryConfigPath === false) {
                throw new RuntimeException('Could not create a temporary database configuration file.');
            }
            $bytesWritten = file_put_contents($temporaryConfigPath, $configContents, LOCK_EX);
            if ($bytesWritten !== strlen($configContents) ||
                !rename($temporaryConfigPath, $configPath)) {
                if (is_file($temporaryConfigPath)) {
                    unlink($temporaryConfigPath);
                }
                throw new RuntimeException('Could not save the database configuration. Check Laragon folder permissions.');
            }

            $installed = true;
            $success = true;
            unset($_SESSION['install_csrf_token']);
            session_regenerate_id(true);
            $values['admin_password'] = '';
        } catch (PDOException $e) {
            $errors[] = 'Database setup failed: ' . $e->getMessage();
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }
}

function installEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Install Gods Firm Ltd</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px; background: #f3f6fa; color: #202b3c; font: 16px/1.5 Arial, sans-serif; }
        main { max-width: 760px; margin: 0 auto; padding: 32px; background: #fff; border-radius: 12px; box-shadow: 0 8px 32px rgba(20, 40, 70, .1); }
        h1 { margin-top: 0; color: #183b66; }
        h2 { margin: 28px 0 12px; font-size: 1.15rem; }
        .intro, .hint { color: #5c6878; }
        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        label { display: block; margin-bottom: 5px; font-weight: 600; }
        input { width: 100%; padding: 10px 12px; border: 1px solid #c8d1dc; border-radius: 6px; font: inherit; }
        input:focus { outline: 2px solid #77a9e8; border-color: #3779c5; }
        button { margin-top: 22px; padding: 12px 20px; border: 0; border-radius: 6px; background: #1769aa; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        .message { margin: 18px 0; padding: 14px 16px; border-radius: 6px; }
        .error { background: #fff0ef; border: 1px solid #e9b5b1; color: #8d2922; }
        .success { background: #eaf7ed; border: 1px solid #add5b4; color: #245c2e; }
        .note { margin-top: 20px; padding: 12px 14px; background: #f0f5fb; border-left: 4px solid #4d86c6; }
        @media (max-width: 600px) { main { padding: 22px 18px; } .grid { grid-template-columns: 1fr; gap: 12px; } }
    </style>
</head>
<body>
<main>
    <img src="logo.png" alt="Gods Firm Ltd logo" style="display:block;width:auto;height:64px;max-width:180px;object-fit:contain;margin:0 auto 16px;">
    <h1>Install Gods Firm Ltd</h1>
    <p class="intro">This local installer creates the application database, sets up its tables, and creates your administrator account.</p>

    <?php if ($success): ?>
        <div class="message success">
            Installation completed. Your database settings are saved and the installer is locked.
        </div>
        <p><a href="login.php">Continue to sign in</a> using the admin account you created.</p>
        <p class="hint">For additional protection, delete <code>install.php</code> after installation.</p>
    <?php elseif ($installed): ?>
        <div class="message success">
            This application is already configured. The installer will not overwrite its database settings or data.
        </div>
        <p><a href="index.php">Open the application</a>. To change the database connection, edit <code>config/database.php</code>.</p>
    <?php else: ?>
        <?php if ($errors): ?>
            <div class="message error">
                <strong>Installation could not be completed:</strong>
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?php echo installEscape($error); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="install.php" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo installEscape($csrfToken); ?>">

            <h2>MySQL connection</h2>
            <p class="hint">Laragon defaults are usually host <code>localhost</code>, port <code>3306</code>, username <code>root</code>, and an empty password.</p>
            <div class="grid">
                <div>
                    <label for="host">MySQL host</label>
                    <input id="host" name="host" required value="<?php echo installEscape($values['host']); ?>">
                </div>
                <div>
                    <label for="port">MySQL port</label>
                    <input id="port" name="port" type="number" min="1" max="65535" required value="<?php echo installEscape($values['port']); ?>">
                </div>
                <div>
                    <label for="database">Database name</label>
                    <input id="database" name="database" required maxlength="64" value="<?php echo installEscape($values['database']); ?>">
                </div>
                <div>
                    <label for="db_username">MySQL username</label>
                    <input id="db_username" name="db_username" required maxlength="128" value="<?php echo installEscape($values['db_username']); ?>">
                </div>
                <div>
                    <label for="db_password">MySQL password</label>
                    <input id="db_password" name="db_password" type="password" autocomplete="new-password">
                </div>
            </div>

            <h2>Administrator account</h2>
            <div class="grid">
                <div>
                    <label for="admin_username">Admin username</label>
                    <input id="admin_username" name="admin_username" required maxlength="50" value="<?php echo installEscape($values['admin_username']); ?>">
                </div>
                <div>
                    <label for="admin_email">Admin email</label>
                    <input id="admin_email" name="admin_email" type="email" required maxlength="100" value="<?php echo installEscape($values['admin_email']); ?>">
                </div>
                <div>
                    <label for="admin_password">Admin password</label>
                    <input id="admin_password" name="admin_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
                </div>
                <div>
                    <label for="confirm_password">Confirm admin password</label>
                    <input id="confirm_password" name="confirm_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
                </div>
            </div>

            <div class="note">
                The installer is available only from this computer. For a fresh install, use a new or empty database. It creates missing tables and does not drop existing tables or records.
            </div>
            <button type="submit">Install application</button>
        </form>
    <?php endif; ?>
</main>
</body>
</html>
