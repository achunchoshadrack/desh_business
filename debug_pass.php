<?php
require_once 'includes/db_connect.php';
$s = $pdo->prepare('SELECT password FROM users WHERE username=?');
$s->execute(['pas4']);
$r = $s->fetch();
echo $r['password'];
