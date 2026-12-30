<?php
function ensureSalesPaymentSchema(PDO $pdo): void
{
    $salesColumns = $pdo->query('SHOW COLUMNS FROM sales')->fetchAll(PDO::FETCH_COLUMN);
    $requiredSalesColumns = [
        'sale_order_id' => 'INT NULL',
        'qty_received' => 'INT NOT NULL DEFAULT 0',
        'qty_not_received' => 'INT NOT NULL DEFAULT 0',
        'amount_paid' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'discount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'debts' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'amount_owed' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'created_by_name' => 'VARCHAR(255) NULL',
    ];

    foreach ($requiredSalesColumns as $column => $definition) {
        if (!in_array($column, $salesColumns, true)) {
            $pdo->exec("ALTER TABLE sales ADD COLUMN `$column` $definition");
        }
    }

    $paymentColumns = $pdo->query('SHOW COLUMNS FROM payments')->fetchAll(PDO::FETCH_COLUMN);
    $requiredPaymentColumns = [
        'worker_id' => 'INT NULL',
        'sale_id' => 'INT NULL',
        'customer_id' => 'INT NULL',
        'amount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'payment_method' => "VARCHAR(30) NOT NULL DEFAULT 'cash'",
        'payment_date' => 'DATETIME NULL',
        'description' => 'TEXT NULL',
        'payment_month' => 'VARCHAR(10) NULL',
        'total_working_days' => 'INT NULL',
        'days_worked' => 'INT NULL',
        'debts_advance' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'paid_by' => 'INT NULL',
        'sanctions_fines' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'incentives' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'net_payable' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'validation_status' => "ENUM('pending','received') NOT NULL DEFAULT 'received'",
        'received_by' => 'INT NULL',
        'received_at' => 'DATETIME NULL',
    ];

    foreach ($requiredPaymentColumns as $column => $definition) {
        if (!in_array($column, $paymentColumns, true)) {
            $pdo->exec("ALTER TABLE payments ADD COLUMN `$column` $definition");
        }
    }
}
