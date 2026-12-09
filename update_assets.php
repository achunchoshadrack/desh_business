<?php
// Database update script to add assets table
// Run this once to add the assets tracking system

$host = 'localhost';
$dbname = 'desh_business';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Create assets table
    $sql = "CREATE TABLE IF NOT EXISTS assets (
        id INT PRIMARY KEY AUTO_INCREMENT,
        name VARCHAR(100) NOT NULL,
        description TEXT,
        asset_type ENUM('fixed', 'current', 'intangible') NOT NULL DEFAULT 'fixed',
        category VARCHAR(50),
        acquisition_date DATE NOT NULL,
        acquisition_cost DECIMAL(15,2) NOT NULL,
        current_value DECIMAL(15,2),
        depreciation_method ENUM('straight_line', 'declining_balance', 'none') DEFAULT 'none',
        useful_life_years INT,
        accumulated_depreciation DECIMAL(15,2) DEFAULT 0,
        location VARCHAR(100),
        status ENUM('active', 'disposed', 'sold') DEFAULT 'active',
        disposal_date DATE,
        disposal_value DECIMAL(15,2),
        notes TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )";

    $pdo->exec($sql);

    // Add indexes for better performance
    $pdo->exec("CREATE INDEX idx_assets_type ON assets(asset_type)");
    $pdo->exec("CREATE INDEX idx_assets_category ON assets(category)");
    $pdo->exec("CREATE INDEX idx_assets_status ON assets(status)");

    echo "Database updated successfully!<br>";
    echo "Created assets table to track fixed assets, current assets, and intangible assets.<br>";
    echo "Added indexes for optimal performance.<br>";
    echo "You can now manage company assets through the admin panel.";

} catch(PDOException $e) {
    echo "Database update failed: " . $e->getMessage() . "<br>";
    echo "Please make sure the database exists and you have the correct permissions.";
}
?>