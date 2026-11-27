<?php
ob_start(); // capturar cualquier output de PHP (warnings, notices) para no corromper el JSON
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');

function sync_respond($data) {
    ob_end_clean();
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$txId = preg_replace('/[^A-Za-z0-9\-]/', '', $_GET['id'] ?? '');
$ref  = preg_replace('/[^A-Za-z0-9\-]/', '', $_GET['ref'] ?? '');

if (!$txId && !$ref) sync_respond(['ok' => false, 'error' => 'falta id o ref']);

$body         = json_decode(file_get_contents('php://input'), true) ?: [];
$bodyItems    = $body['items']    ?? [];
$bodyCustomer = $body['customer'] ?? [];

// Consultar Wompi (producción primero, luego sandbox)
$tx        = null;
$isSandbox = false;
foreach (['production.wompi.co' => false, 'sandbox.wompi.co' => true] as $host => $sandbox) {
    $url = $txId
        ? "https://$host/v1/transactions/" . urlencode($txId)
        : "https://$host/v1/transactions?reference=" . urlencode($ref) . "&limit=1";
    $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
    $raw = @file_get_contents($url, false, $ctx);
    if (!$raw) continue;
    $j  = json_decode($raw, true);
    $tx = $txId ? ($j['data'] ?? null) : ($j['data'][0] ?? null);
    if ($tx) { $isSandbox = $sandbox; break; }
}

if (!$tx) sync_respond(['ok' => false, 'status' => 'NOT_FOUND', 'error' => 'Transacción no encontrada en Wompi']);

// Buscar directorio jimaco-orders
$candidates = [
    dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders',
    $_SERVER['DOCUMENT_ROOT'] . '/../jimaco-orders',
    dirname(dirname($_SERVER['DOCUMENT_ROOT'])) . '/jimaco-orders',
    $_SERVER['DOCUMENT_ROOT'] . '/jimaco-orders-data',
];
$dir = $candidates[0];
foreach ($candidates as $c) { if (is_dir($c)) { $dir = $c; break; } }
if (!is_dir($dir)) @mkdir($dir, 0750, true);

$orderRef = preg_replace('/[^A-Za-z0-9\-]/', '', $tx['reference'] ?? $ref);
$file     = $orderRef ? "$dir/$orderRef.json" : null;

if ($file) {
    if (file_exists($file)) {
        $order = json_decode(file_get_contents($file), true) ?: [];
        $order['status']               = $tx['status'];
        $order['wompi_transaction_id'] = $tx['id'];
        $order['payment_method']       = $tx['payment_method_type'] ?? null;
        $order['sandbox']              = $isSandbox;
        $order['updated_at']           = date('c');
        if (empty($order['items']) && !empty($bodyItems)) $order['items'] = $bodyItems;
        if (!empty($bodyCustomer)) {
            foreach (['address','city','country','email','phone','name','docType','docNumber'] as $k) {
                if (empty($order['customer'][$k]) && !empty($bodyCustomer[$k]))
                    $order['customer'][$k] = $bodyCustomer[$k];
            }
        }
        file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    } else {
        $txCust = $tx['customer_data'] ?? [];
        file_put_contents($file, json_encode([
            'reference'            => $orderRef,
            'status'               => $tx['status'],
            'wompi_transaction_id' => $tx['id'],
            'payment_method'       => $tx['payment_method_type'] ?? null,
            'sandbox'              => $isSandbox,
            'created_at'           => date('c'),
            'updated_at'           => date('c'),
            'total'                => ($tx['amount_in_cents'] ?? 0) / 100,
            'items'                => $bodyItems,
            'customer'             => [
                'name'      => $bodyCustomer['name']      ?? $txCust['full_name']      ?? '',
                'email'     => $bodyCustomer['email']     ?? $txCust['email']           ?? '',
                'phone'     => $bodyCustomer['phone']     ?? $txCust['phone_number']    ?? '',
                'docType'   => $bodyCustomer['docType']   ?? ($txCust['legal_id_type']  ?? ''),
                'docNumber' => $bodyCustomer['docNumber'] ?? ($txCust['legal_id']        ?? ''),
                'address'   => $bodyCustomer['address']   ?? '',
                'city'      => $bodyCustomer['city']      ?? '',
                'country'   => $bodyCustomer['country']   ?? 'Colombia',
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

sync_respond(['ok' => true, 'status' => $tx['status'], 'reference' => $tx['reference'] ?? $ref, 'sandbox' => $isSandbox, 'dir' => $dir]);
