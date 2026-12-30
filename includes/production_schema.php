<?php
function ensureProductionCreatorColumn(PDO $pdo): void
{
    $productionColumns = $pdo->query('SHOW COLUMNS FROM production')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('created_by_name', $productionColumns, true)) {
        $pdo->exec('ALTER TABLE production ADD COLUMN created_by_name VARCHAR(255) NULL');
    }
}
