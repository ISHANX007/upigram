<?php
require __DIR__ . '/_inc.php';
admin_session_start();
$_SESSION = [];
session_destroy();
redirect('login.php');
