<?php
function ensureAssetsSchema(PDO $pdo): void
{
    $existingColumns = $pdo->query('SHOW COLUMNS FROM assets')->fetchAll(PDO::FETCH_ASSOC);
    $columnNames = array_column($existingColumns, 'Field');
    $columnTypes = [];
    foreach ($existingColumns as $column) {
        $columnTypes[$column['Field']] = strtolower($column['Type']);
    }

    $requiredColumns = [
        'name' => 'VARCHAR(100) NULL',
        'description' => 'TEXT NULL',
        'asset_type' => "VARCHAR(30) NOT NULL DEFAULT 'fixed'",
        'category' => 'VARCHAR(50) NULL',
        'acquisition_date' => 'DATE NULL',
        'acquisition_cost' => 'DECIMAL(15,2) NULL',
        'current_value' => 'DECIMAL(15,2) NULL',
        'depreciation_method' => "VARCHAR(30) NOT NULL DEFAULT 'none'",
        'useful_life_years' => 'INT NULL',
        'accumulated_depreciation' => 'DECIMAL(15,2) NOT NULL DEFAULT 0.00',
        'location' => 'VARCHAR(100) NULL',
        'status' => "VARCHAR(20) NOT NULL DEFAULT 'active'",
        'disposal_date' => 'DATE NULL',
        'disposal_value' => 'DECIMAL(15,2) NULL',
        'notes' => 'TEXT NULL',
    ];

    foreach ($requiredColumns as $column => $definition) {
        if (!in_array($column, $columnNames, true)) {
            $pdo->exec("ALTER TABLE assets ADD COLUMN `$column` $definition");
        }
    }

    if (isset($columnTypes['asset_type']) &&
        strpos($columnTypes['asset_type'], 'enum(') === 0 &&
        strpos($columnTypes['asset_type'], 'intangible') === false) {
        $pdo->exec("ALTER TABLE assets MODIFY COLUMN asset_type VARCHAR(30) NOT NULL DEFAULT 'fixed'");
    }

    if (in_array('asset_name', $columnNames, true)) {
        $pdo->exec("UPDATE assets SET name = asset_name WHERE name IS NULL OR name = ''");
    }
    if (in_array('purchase_date', $columnNames, true)) {
        $pdo->exec('UPDATE assets SET acquisition_date = purchase_date WHERE acquisition_date IS NULL');
    }
    if (in_array('purchase_cost', $columnNames, true)) {
        $pdo->exec('UPDATE assets SET acquisition_cost = purchase_cost WHERE acquisition_cost IS NULL');
    }
}
