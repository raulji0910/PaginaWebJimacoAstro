<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'Método no permitido');

$configFile = __DIR__ . '/wompi-config.php';
$pricesFile = __DIR__ . '/prices.json';
if (!file_exists($configFile) || !file_exists($pricesFile)) fail(500, 'Pagos no configurados');
$config = require $configFile;
$prices = json_decode(file_get_contents($pricesFile), true);

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body) || empty($body['items']) || empty($body['customer'])) fail(400, 'Solicitud inválida');

// El monto se calcula aquí con los precios del servidor; lo que mande el navegador se ignora.
$total = 0;
$lines = [];
foreach ($body['items'] as $item) {
    $id = (string)($item['id'] ?? '');
    $qty = (int)($item['quantity'] ?? 0);
    if (!isset($prices[$id]) || $qty < 1 || $qty > 10000) fail(400, 'Producto inválido en el carrito');
    $total += $prices[$id]['price'] * $qty;
    $lines[] = ['id' => $id, 'name' => $prices[$id]['name'], 'quantity' => $qty, 'price' => $prices[$id]['price']];
}
if ($total <= 0) fail(400, 'Monto inválido');

$c = $body['customer'];
$email = filter_var($c['email'] ?? '', FILTER_VALIDATE_EMAIL);
if (!$email) fail(400, 'Correo inválido');

$docTypes = ['cc' => 'CC', 'nit' => 'NIT', 'ce' => 'CE', 'pasaporte' => 'PP'];
$docType = $docTypes[strtolower($c['docType'] ?? '')] ?? null;
if (!$docType || empty($c['docNumber']) || empty($c['name']) || empty($c['phone']) || empty($c['address'])) fail(400, 'Datos del cliente incompletos');

$fullName = trim(implode(' ', array_filter([$c['name'] ?? '', $c['secondName'] ?? '', $c['surname'] ?? '', $c['secondSurname'] ?? ''])));
$phone = preg_replace('/\D/', '', $c['phone']);
$cents = (int)round($total * 100);
$reference = 'JIM-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
$signature = hash('sha256', $reference . $cents . 'COP' . $config['integrity_secret']);

// Guardar el pedido fuera de la carpeta pública
$dir = dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders';
if (!is_dir($dir)) @mkdir($dir, 0700, true);
file_put_contents("$dir/$reference.json", json_encode([
    'reference' => $reference,
    'status' => 'PENDING_PAYMENT',
    'created_at' => date('c'),
    'total' => $total,
    'items' => $lines,
    'customer' => [
        'docType' => $docType, 'docNumber' => $c['docNumber'], 'name' => $fullName,
        'email' => $email, 'phone' => $phone, 'address' => $c['address'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

$params = [
    'public-key' => $config['public_key'],
    'currency' => 'COP',
    'amount-in-cents' => $cents,
    'reference' => $reference,
    'signature:integrity' => $signature,
    'redirect-url' => rtrim($config['site_url'], '/') . '/pago-exitoso',
    'customer-data:email' => $email,
    'customer-data:full-name' => $fullName,
    'customer-data:phone-number' => $phone,
    'customer-data:legal-id' => preg_replace('/[^0-9A-Za-z]/', '', $c['docNumber']),
    'customer-data:legal-id-type' => $docType,
    'shipping-address:address-line-1' => $c['address'],
    'shipping-address:country' => 'CO',
    'shipping-address:phone-number' => $phone,
];

echo json_encode(['checkoutUrl' => 'https://checkout.wompi.co/p/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986), 'reference' => $reference]);
