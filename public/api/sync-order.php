<?php
// Servicio de retorno de Wompi. /pago-exitoso?id=<transacción> lo llama al volver del checkout
// (y el panel admin para sincronizar a mano). El retorno del navegador solo se registra como diagnóstico:
// el estado se toma siempre de la API de Wompi consultada desde el servidor. La confirmación principal es el webhook.
ob_start();
error_reporting(0);
ini_set('display_errors', 0);
require __DIR__ . '/lib/wompi.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function sync_respond($data) {
    ob_end_clean();
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$txId = preg_replace('/[^A-Za-z0-9\-]/', '', $_GET['id'] ?? '');
if (!$txId) sync_respond(['ok' => false, 'error' => 'Falta el id de la transacción']);

// Bitácora del retorno: solo los nombres de los parámetros recibidos, nunca sus valores completos.
wompi_record('returns', $txId, [
    'transaction_id' => $txId,
    'params' => array_keys($_GET),
    'source' => ($_GET['from'] ?? '') === 'admin' ? 'admin' : 'browser_return',
]);

$found = wompi_fetch_transaction($txId);
if (!$found) {
    wompi_record('returns', $txId, ['lookup' => 'NOT_FOUND'], false);
    sync_respond(['ok' => false, 'status' => 'NOT_FOUND', 'error' => 'Transacción no encontrada en Wompi']);
}
$tx = $found['tx'];
$orderRef = preg_replace('/[^A-Za-z0-9\-]/', '', $tx['reference'] ?? '');
wompi_record('returns', $txId, [
    'reference' => $orderRef,
    'lookup' => $tx['status'] ?? null,
    'verified_with_key' => $found['verified_with_key'],
], false);

// Datos del navegador: solo completan campos vacíos del pedido; nunca deciden el estado.
$body         = json_decode(file_get_contents('php://input'), true) ?: [];
$bodyMatches  = ($body['reference'] ?? '') === ($tx['reference'] ?? null);
$bodyItems    = $bodyMatches && is_array($body['items'] ?? null) ? $body['items'] : [];
$bodyCustomer = $bodyMatches && is_array($body['customer'] ?? null) ? $body['customer'] : [];

if ($orderRef) {
    $file = wompi_orders_dir() . "/$orderRef.json";
    $order = file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : [
        'reference'  => $orderRef,
        'created_at' => date('c'),
        'total'      => ($tx['amount_in_cents'] ?? 0) / 100,
        'items'      => [],
        'customer'   => [
            'name'  => $tx['customer_data']['full_name'] ?? '',
            'email' => $tx['customer_email'] ?? '',
            'phone' => $tx['customer_data']['phone_number'] ?? '',
        ],
    ];
    if (empty($order['items']) && $bodyItems) $order['items'] = $bodyItems;
    foreach (['address', 'city', 'country', 'email', 'phone', 'name', 'docType', 'docNumber'] as $k) {
        if (empty($order['customer'][$k]) && !empty($bodyCustomer[$k])) $order['customer'][$k] = (string)$bodyCustomer[$k];
    }
    $order = wompi_apply($order, $tx, 'return_api_check', $found['sandbox']);
    $order['verified_with_key'] = $found['verified_with_key'];
    file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    // Confirmación al comprador solo con el estado verificado por el servidor (idempotente).
    if ($found['verified_with_key']) wompi_notify_buyer($file, $found['sandbox']);
}

sync_respond([
    'ok' => true,
    'status' => $tx['status'],
    'reference' => $orderRef,
    'sandbox' => $found['sandbox'],
    'verified_with_key' => $found['verified_with_key'],
]);
