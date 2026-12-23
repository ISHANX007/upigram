<?php
require __DIR__ . '/app/bootstrap.php';
header('Location: ' . (is_installed() ? 'admin/' : 'install.php'));
exit;
