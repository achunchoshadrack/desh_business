<?php
require_once 'includes/db_connect.php';
$s = $pdo->query('SELECT * FROM sales LIMIT 3');
foreach ($s as $r) {
    print_r($r);
}