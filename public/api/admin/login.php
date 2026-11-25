<?php
require __DIR__ . '/../lib/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jimaco_json_out(405, ['error' => 'Método no permitido']);

$body = json_decode(file_get_contents('php://input'), true);
$user = (string)($body['user'] ?? '');
$pass = (string)($body['password'] ?? '');

$cfg = jimaco_admin_config();
// Mismo cálculo que scripts/crear-clave-admin.mjs (PBKDF2-SHA256, 200.000 iteraciones, 32 bytes).
$hash = hash_pbkdf2('sha256', $pass, $cfg['salt'], 200000, 64);
$ok = hash_equals((string)$cfg['user'], $user) && hash_equals((string)$cfg['hash'], $hash);

if (!$ok) {
    sleep(1); // frena intentos repetidos
    jimaco_json_out(401, ['error' => 'Usuario o contraseña incorrectos']);
}

jimaco_session_start();
session_regenerate_id(true);
$_SESSION['admin'] = true;
jimaco_json_out(200, ['ok' => true]);
