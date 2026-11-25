<?php
// Estado de sesión (GET) y cierre de sesión (POST ?logout=1).
require __DIR__ . '/../lib/auth.php';

jimaco_session_start();
if (($_GET['logout'] ?? '') === '1') {
    $_SESSION = [];
    session_destroy();
    jimaco_json_out(200, ['ok' => true, 'admin' => false]);
}
jimaco_json_out(200, ['admin' => !empty($_SESSION['admin'])]);
