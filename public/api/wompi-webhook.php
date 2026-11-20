<?php
header('Content-Type: application/json; charset=utf-8');

$configFile = __DIR__ . '/wompi-config.php';
if (!file_exists($configFile)) { http_response_code(500); exit; }
$config = require $configFile;

$event = json_decode(file_get_contents('php://input'), true);
if (!is_array($event) || empty($event['signature']['properties']) || empty($event['signature']['checksum'])) {
    http_response_code(400); exit;
}

// Wompi: concatenar los valores de signature.properties + timestamp + secreto de eventos, SHA256
$concat = '';
foreach ($event['signature']['properties'] as $path) {
    $value = $event['data'];
    foreach (explode('.', $path) as $key) $value = $value[$key] ?? '';
    $concat .= $value;
}
$concat .= ($event['timestamp'] ?? '') . $config['events_secret'];
if (!hash_equals(hash('sha256', $concat), strtolower($event['signature']['checksum']))) {
    http_response_code(401); exit;
}

$tx = $event['data']['transaction'] ?? null;
if ($tx && !empty($tx['reference'])) {
    $dir = dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders';
    $ref = preg_replace('/[^A-Za-z0-9\-]/', '', $tx['reference']);
    $file = "$dir/$ref.json";
    if (file_exists($file)) {
        $order = json_decode(file_get_contents($file), true);
        $order['status'] = $tx['status'];
        $order['wompi_transaction_id'] = $tx['id'];
        $order['payment_method'] = $tx['payment_method_type'] ?? null;
        $order['updated_at'] = date('c');
        file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        if ($tx['status'] === 'APPROVED' && empty($order['notified'])) {
            // Aviso interno por correo; la factura y el WhatsApp al cliente se agregan después.
            $to = 'ventas@jimaco.com.co';
            $lines = array_map(fn($i) => "- {$i['quantity']} x {$i['name']}", $order['items']);
            $msg = "Pago aprobado $ref\nTotal: $" . number_format($order['total'], 0, ',', '.') . " COP\n\nCliente: {$order['customer']['name']}\n{$order['customer']['docType']} {$order['customer']['docNumber']}\n{$order['customer']['email']} / {$order['customer']['phone']}\n{$order['customer']['address']}\n\n" . implode("\n", $lines);
            @mail($to, "Nuevo pedido pagado $ref", $msg, "From: no-reply@jimaco.com.co\r\nContent-Type: text/plain; charset=utf-8");
            $order['notified'] = true;
            file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
    }
}
echo json_encode(['ok' => true]);
