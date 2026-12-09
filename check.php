<?php
require_once 'includes/db_connect.php';
$s = $pdo->query('SELECT id, username, role, email FROM users ORDER BY id DESC LIMIT 5');
while($r = $s->fetch()){ echo $r['id'].'|'.$r['username'].'|'.$r['role'].PHP_EOL; }
