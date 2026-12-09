<?php
require_once "includes/db_connect.php";
$s = $pdo->query("SHOW INDEX FROM sales");
while ($r = $s->fetch()) {
    print_r($r);
}