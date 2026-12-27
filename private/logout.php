<?php
require_once __DIR__ . '/includes/auth.php';

if (!empty($_SESSION['admin_id'])) {
    adminLog($db, 'admin_logout', 'Administrator signed out');
}

adminDestroySession();
header('Location: /VITACITY/private/login.php');
exit;
