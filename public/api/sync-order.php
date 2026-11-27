<?php
// Sincroniza el estado de un pedido consultando la API de Wompi (sandbox o producción).
// Llamado por pago-exitoso cuando el webhook no actualizó aún (común en sandbox).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');

$configFile = __DIR__ . '/wompi-config.php';
if (!file_exists($configFile)) { http_response_code(500); echo json_encode(['error' => 'no config']); exit; }
$config = require $configFile;

$txId  = preg_replace('/[^A-Za-z0-9\-]/', '', $_GET['id'] ?? '');
$ref   = preg_replace('/[^A-Za-z0-9\-]/', '', $_GET['ref'] ?? '');

if (!$txId && !$ref) { http_response_code(400); echo json_encode(['error' => 'falta id o ref']); exit; }

$body     = json_decode(file_get_contents('php://input'), true) ?: [];
$bodyItems    = $body['items']    ?? [];
$bodyCustomer = $body['customer'] ?? [];

// Consultar Wompi (producción primero, luego sandbox)
$tx = null;
$isSandbox = false;
foreach (['production.wompi.co' => false, 'sandbox.wompi.co' => true] as $host => $sandbox) {
    $url = $txId
        ? "https://$host/v1/transactions/" . urlencode($txId)
        : "https://$host/v1/transactions?reference=" . urlencode($ref) . "&limit=1";
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 8]]));
    if (!$r) continue;
    $j = json_decode($r, true);
    if ($txId) {
        $tx = $j['data'] ?? null;
    } else {
        $tx = $j['data'][0] ?? null;
    }
    if ($tx) { $isSandbox = $sandbox; break; }
}

if (!$tx) { echo json_encode(['ok' => false, 'status' => 'NOT_FOUND']); exit; }

// Actualizar el archivo de pedido
$orderRef = preg_replace('/[^A-Za-z0-9\-]/', '', $tx['reference'] ?? $ref);
if ($orderRef) {
    $candidates = [
        dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders',
        $_SERVER['DOCUMENT_ROOT'] . '/../jimaco-orders',
        dirname(dirname($_SERVER['DOCUMENT_ROOT'])) . '/jimaco-orders',
        $_SERVER['DOCUMENT_ROOT'] . '/jimaco-orders-data',
    ];
    $dir = $candidates[0];
    foreach ($candidates as $c) { if (is_dir($c)) { $dir = $c; break; } }
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $file = "$dir/$orderRef.json";
    if (file_exists($file)) {
        $order = json_decode(file_get_contents($file), true);
        if (is_array($order)) {
            $order['status']                = $tx['status'];
            $order['wompi_transaction_id']  = $tx['id'];
            $order['payment_method']        = $tx['payment_method_type'] ?? null;
            $order['sandbox']               = $isSandbox;
            $order['updated_at']            = date('c');
            // Completar items si faltaban (venían del localStorage del cliente)
            if (empty($order['items']) && !empty($bodyItems)) {
                $order['items'] = $bodyItems;
            }
            // Completar customer si faltaban datos
            if (!empty($bodyCustomer)) {
                foreach (['address','city','country','email','phone','name','docType','docNumber'] as $k) {
                    if (empty($order['customer'][$k]) && !empty($bodyCustomer[$k])) {
                        $order['customer'][$k] = $bodyCustomer[$k];
                    }
                }
            }
            file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    } else {
        // Archivo de pedido no existe: crear desde datos de Wompi + localStorage del cliente
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $txCust = $tx['customer_data'] ?? [];
        $mergedCustomer = [
            'name'      => $bodyCustomer['name']       ?? $txCust['full_name']     ?? '',
            'email'     => $bodyCustomer['email']      ?? $txCust['email']         ?? '',
            'phone'     => $bodyCustomer['phone']      ?? $txCust['phone_number']  ?? '',
            'docType'   => $bodyCustomer['docType']    ?? ($txCust['legal_id_type'] ?? ''),
            'docNumber' => $bodyCustomer['docNumber']  ?? ($txCust['legal_id']     ?? ''),
            'address'   => $bodyCustomer['address']    ?? '',
            'city'      => $bodyCustomer['city']       ?? '',
            'country'   => $bodyCustomer['country']    ?? 'Colombia',
        ];
        file_put_contents($file, json_encode([
            'reference'              => $orderRef,
            'status'                 => $tx['status'],
            'wompi_transaction_id'   => $tx['id'],
            'payment_method'         => $tx['payment_method_type'] ?? null,
            'sandbox'                => $isSandbox,
            'created_at'             => date('c'),
            'updated_at'             => date('c'),
            'total'                  => ($tx['amount_in_cents'] ?? 0) / 100,
            'items'                  => $bodyItems,
            'customer'               => $mergedCustomer,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }
}

echo json_encode(['ok' => true, 'status' => $tx['status'], 'reference' => $tx['reference'] ?? $ref, 'sandbox' => $isSandbox]);
