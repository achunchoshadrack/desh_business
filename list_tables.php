<?php
require_once 'includes/db_connect.php';
$s = $pdo->query('SHOW TABLES');
while ($r = $s->fetch(PDO::FETCH_NUM)) {
    echo $r[0].PHP_EOL;
}