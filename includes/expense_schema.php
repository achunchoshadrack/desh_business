<?php
function ensureExpenseSchema(PDO $pdo): void
{
    $expenseColumns = $pdo->query('SHOW COLUMNS FROM expenses')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('created_by_name', $expenseColumns, true)) {
        $pdo->exec('ALTER TABLE expenses ADD COLUMN created_by_name VARCHAR(255) NULL');
    }
    if (!in_array('is_paid', $expenseColumns, true)) {
        $pdo->exec('ALTER TABLE expenses ADD COLUMN is_paid TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!in_array('paid_to', $expenseColumns, true)) {
        $pdo->exec('ALTER TABLE expenses ADD COLUMN paid_to VARCHAR(255) NULL');
    }
}
