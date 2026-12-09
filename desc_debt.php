<?php
require_once 'includes/db_connect.php';
$s = $pdo->query('DESCRIBE debt_management');
while ($r = $s->fetch()) {
    echo $r['Field'] . '|' . $r['Type'] . '|' . $r['Null'] . '|' . ($r['Default']===null?'NULL':$r['Default']) . PHP_EOL;
}