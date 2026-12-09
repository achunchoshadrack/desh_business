<?php
// Database update script to add production_materials table
// Run this once to add the production materials tracking system

$host = 'localhost';
$dbname = 'desh_business';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Create production_materials table
    $sql = "CREATE TABLE IF NOT EXISTS production_materials (
        id INT PRIMARY KEY AUTO_INCREMENT,
        production_id INT NOT NULL,
        material_id INT NOT NULL,
        quantity_used INT NOT NULL,
        FOREIGN KEY (production_id) REFERENCES production(id) ON DELETE CASCADE,
        FOREIGN KEY (material_id) REFERENCES products(id) ON DELETE CASCADE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )";

    $pdo->exec($sql);

    // Add index for better performance
    $pdo->exec("CREATE INDEX idx_production_materials_production_id ON production_materials(production_id)");
    $pdo->exec("CREATE INDEX idx_production_materials_material_id ON production_materials(material_id)");

    echo "Database updated successfully!<br>";
    echo "Created production_materials table to track material usage in production.<br>";
    echo "Added indexes for optimal performance.<br>";
    echo "You can now use the updated production system that deducts materials from inventory.";

} catch(PDOException $e) {
    echo "Database update failed: " . $e->getMessage() . "<br>";
    echo "Please make sure the database exists and you have the correct permissions.";
}
?>