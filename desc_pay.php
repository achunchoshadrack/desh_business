<?php
require_once "includes/db_connect.php";
$s = $pdo->query("DESCRIBE payments");
while ($r = $s->fetch()) {
    echo $r['Field']."|".$r['Type']."\n";
}