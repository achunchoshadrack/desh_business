<?php
require_once 'includes/auth.php';
require_once 'includes/db_connect.php';
$res = loginUser('pas4','password123');
var_dump($res);
