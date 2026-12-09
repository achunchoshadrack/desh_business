<?php
require_once 'includes/db_connect.php';
$s = $pdo->query('DESCRIBE sales');
while ($r = $s->fetch()) {
    print_r($r);
}