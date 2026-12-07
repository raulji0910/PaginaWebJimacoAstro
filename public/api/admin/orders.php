<?php
// Pedidos guardados por el checkout y actualizados por el webhook de Wompi.
require __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/storage.php';
jimaco_require_admin();

// Buscar el directorio jimaco-orders en varias ubicaciones posibles (cPanel varía)
$candidates = [
    dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders',
    $_SERVER['DOCUMENT_ROOT'] . '/../jimaco-orders',
    dirname(dirname($_SERVER['DOCUMENT_ROOT'])) . '/jimaco-orders',
];
$dir = jimaco_staging_path('jimaco-orders') ?? '';
if (!$dir) foreach ($candidates as $c) {
    if (is_dir($c)) { $dir = $c; break; }
}
// Si no existe, intentar crear en la ubicación principal
if (!$dir) {
    $dir = $candidates[0];
    @mkdir($dir, 0750, true);
}
// Detalle de un pedido
if (!empty($_GET['ref'])) {
    $ref = preg_replace('/[^A-Za-z0-9\-]/', '', $_GET['ref']);
    $file = "$dir/$ref.json";
    if (is_file($file)) {
        $o = json_decode(file_get_contents($file), true);
        if (is_array($o) && ($o['reference'] ?? '') === $ref) jimaco_json_out(200, ['order' => $o]);
    }
    jimaco_json_out(404, ['error' => 'Pedido no encontrado']);
}

$files = glob("$dir/*.json") ?: [];
// Más recientes primero según la fecha de creación del pedido (la fecha del archivo cambia al actualizar el estado).
// Cada archivo se lee una sola vez por petición; ordenar, buscar y armar la página usan esta copia en memoria.
$orders = [];
$createdAt = [];
foreach ($files as $f) {
    $o = json_decode((string)@file_get_contents($f), true);
    $orders[$f] = is_array($o) ? $o : null;
    $t = is_array($o) && !empty($o['created_at']) ? strtotime((string)$o['created_at']) : false;
    $createdAt[$f] = $t ?: (filemtime($f) ?: 0);
}
usort($files, fn($a, $b) => $createdAt[$b] <=> $createdAt[$a]);


// Buscar por referencia o ID de transacción Wompi; devolver únicamente la página solicitada.
$query = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = min(100, max(1, (int)($_GET['per_page'] ?? 5)));
$matched = [];
if ($query === '') {
    $matched = $files;
} else {
    foreach ($files as $file) {
        $o = $orders[$file];
        if (!is_array($o)) continue;
        $reference = (string)($o['reference'] ?? '');
        $transaction = (string)($o['wompi_transaction_id'] ?? '');
        if (stripos($reference, $query) !== false || stripos($transaction, $query) !== false) $matched[] = $file;
    }
}
$total = count($matched);
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$pageFiles = array_slice($matched, ($page - 1) * $perPage, $perPage);
$list = [];
foreach ($pageFiles as $file) {
    $o = $orders[$file];
    if (!is_array($o)) continue;
    $list[] = [
        'reference' => $o['reference'] ?? '',
        'created_at' => $o['created_at'] ?? '',
        'status' => $o['status'] ?? 'DESCONOCIDO',
        'total' => $o['total'] ?? 0,
        'customer' => $o['customer']['name'] ?? '',
        'email' => $o['customer']['email'] ?? '',
        'items' => count($o['items'] ?? []),
        'wompi_transaction_id' => $o['wompi_transaction_id'] ?? '',
        'sandbox' => !empty($o['sandbox']),
    ];
}

jimaco_json_out(200, ['orders' => $list, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'pages' => $pages, '_dir' => $dir, '_count' => count($files)]);
