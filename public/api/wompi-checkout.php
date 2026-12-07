<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'Método no permitido');

require __DIR__ . '/lib/catalog.php';
require_once __DIR__ . '/lib/storage.php';
$configFile = __DIR__ . '/wompi-config.php';
if (!file_exists($configFile)) fail(500, 'Pagos no configurados');
$config = require $configFile;
// Precios vigentes: los que maneja el panel admin (o los iniciales si nunca se editaron).
$prices = jimaco_prices();
if (!$prices) fail(500, 'Pagos no configurados');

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
$docNumber = trim((string)($c['docNumber'] ?? ''));
if (!$docType || !preg_match('/^\d+$/', $docNumber)) fail(400, 'El número de identificación debe contener solo números');
if (empty($c['name']) || empty($c['phone']) || empty($c['address']) || empty($c['city'])) fail(400, 'Datos del cliente incompletos');

$fullName = trim((string)$c['name']);
$phone = preg_replace('/\D/', '', $c['phone']);
$cents = (int)round($total * 100);
$reference = 'JIM-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
$signature = hash('sha256', $reference . $cents . 'COP' . $config['integrity_secret']);

// Guardar el pedido fuera de la carpeta pública
$dir = jimaco_staging_path('jimaco-orders') ?? (dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders');
if (!is_dir($dir)) @mkdir($dir, 0750, true);
if (!is_dir($dir) && !jimaco_is_staging()) $dir = $_SERVER['DOCUMENT_ROOT'] . '/jimaco-orders-data'; // fallback (solo producción)
if (!is_dir($dir)) @mkdir($dir, 0750, true);
file_put_contents("$dir/$reference.json", json_encode([
    'reference' => $reference,
    'status' => 'PENDING_PAYMENT',
    'created_at' => date('c'),
    'total' => $total,
    'items' => $lines,
    'customer' => [
        'docType' => $docType, 'docNumber' => $docNumber, 'name' => $fullName,
        'email' => $email, 'phone' => $phone, 'address' => $c['address'],
        'city' => $c['city'], 'country' => $c['country'] ?: 'Colombia',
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
    'customer-data:legal-id' => $docNumber,
    'customer-data:legal-id-type' => $docType,
];

echo json_encode(['checkoutUrl' => 'https://checkout.wompi.co/p/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986), 'reference' => $reference]);
