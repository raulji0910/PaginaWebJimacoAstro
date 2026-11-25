<?php
// Pedidos guardados por el checkout y actualizados por el webhook de Wompi.
require __DIR__ . '/../lib/auth.php';
jimaco_require_admin();

$dir = dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders';
$files = is_dir($dir) ? glob("$dir/*.json") : [];

$orders = [];
foreach ($files as $file) {
    $o = json_decode(file_get_contents($file), true);
    if (!is_array($o)) continue;
    $orders[] = $o;
}
usort($orders, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));

// Detalle de un pedido
if (!empty($_GET['ref'])) {
    $ref = preg_replace('/[^A-Za-z0-9\-]/', '', $_GET['ref']);
    foreach ($orders as $o) {
        if (($o['reference'] ?? '') === $ref) jimaco_json_out(200, ['order' => $o]);
    }
    jimaco_json_out(404, ['error' => 'Pedido no encontrado']);
}

// Lista resumida
$list = array_map(fn($o) => [
    'reference' => $o['reference'] ?? '',
    'created_at' => $o['created_at'] ?? '',
    'status' => $o['status'] ?? 'DESCONOCIDO',
    'total' => $o['total'] ?? 0,
    'customer' => $o['customer']['name'] ?? '',
    'email' => $o['customer']['email'] ?? '',
    'items' => count($o['items'] ?? []),
], array_slice($orders, 0, 300));

jimaco_json_out(200, ['orders' => $list]);
