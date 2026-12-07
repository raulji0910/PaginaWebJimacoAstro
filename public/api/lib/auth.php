<?php
// Acceso del panel admin: una sola cuenta, contraseña guardada como PBKDF2-SHA256.

function jimaco_session_start() {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function jimaco_json_out($code, $obj) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($obj, JSON_UNESCAPED_UNICODE);
    exit;
}

function jimaco_require_admin() {
    jimaco_session_start();
    if (empty($_SESSION['admin'])) jimaco_json_out(401, ['error' => 'No autorizado']);
}

function jimaco_admin_config() {
    require_once __DIR__ . '/storage.php';
    $file = (jimaco_staging_path('jimaco-data') ?? (dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-data')) . '/admin-config.php';
    if (!file_exists($file)) jimaco_json_out(500, ['error' => 'Panel no configurado']);
    return require $file;
}
