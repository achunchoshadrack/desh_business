<?php
function ensureCustomerEmailIsOptional(PDO $pdo): void
{
    $stmt = $pdo->query("
        SELECT IS_NULLABLE
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'users'
          AND COLUMN_NAME = 'email'
    ");
    $isNullable = $stmt->fetchColumn();

    if ($isNullable === false) {
        throw new RuntimeException('The users.email column was not found.');
    }

    if ($isNullable !== 'YES') {
        $pdo->exec('ALTER TABLE users MODIFY email VARCHAR(100) NULL');
    }

    $pdo->exec("UPDATE users SET email = NULL WHERE role = 'customer' AND email LIKE '%@customer.com'");
}
