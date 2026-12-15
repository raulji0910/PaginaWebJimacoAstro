<?php
header('Content-Type: application/json; charset=utf-8');

require __DIR__ . '/lib/wompi.php';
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
    $ref = preg_replace('/[^A-Za-z0-9\-]/', '', $tx['reference']);
    // Wompi reintenta hasta 3 veces si no recibe 200: la clave id+estado evita registros duplicados.
    wompi_record('events', ($tx['id'] ?? '') . '-' . ($tx['status'] ?? ''), [
        'event' => $event['event'] ?? null,
        'environment' => $event['environment'] ?? null,
        'transaction_id' => $tx['id'] ?? null,
        'reference' => $ref,
        'status' => $tx['status'] ?? null,
        'sent_at' => $event['sent_at'] ?? null,
    ]);
    $file = wompi_orders_dir() . "/$ref.json";
    if (file_exists($file)) {
        $order = json_decode(file_get_contents($file), true) ?: [];
        $order = wompi_apply($order, $tx, 'webhook', ($event['environment'] ?? '') === 'test');
        file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);

        // Los pagos de Sandbox (environment=test) nunca envían correo real a ventas.
        if (($order['status'] ?? '') === 'APPROVED' && empty($order['notified']) && ($event['environment'] ?? '') !== 'test') {
            // Aviso interno por correo; la factura y el WhatsApp al cliente se agregan después.
            $to = 'ventas@jimaco.com.co';
            $lines = array_map(fn($i) => "- {$i['quantity']} x {$i['name']}", $order['items']);
            $msg = "Pago aprobado $ref\nTotal: $" . number_format($order['total'], 0, ',', '.') . " COP\n\nCliente: {$order['customer']['name']}\n{$order['customer']['docType']} {$order['customer']['docNumber']}\n{$order['customer']['email']} / {$order['customer']['phone']}\n{$order['customer']['address']}\n\n" . implode("\n", $lines);
            @mail($to, "Nuevo pedido pagado $ref", $msg, "From: no-reply@jimaco.com.co\r\nContent-Type: text/plain; charset=utf-8");
            $order['notified'] = true;
            file_put_contents($file, json_encode($order, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
        }
        // Confirmación al comprador (idempotente; nunca afecta la respuesta 200 a Wompi).
        wompi_notify_buyer($file, ($event['environment'] ?? '') === 'test');
    }
}
echo json_encode(['ok' => true]);
