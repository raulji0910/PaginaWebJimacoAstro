<?php
// Lista de productos (GET) y cambio de precio (POST {id, price}).
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/catalog.php';
jimaco_require_admin();

$prices = jimaco_prices();
if ($prices === null) jimaco_json_out(500, ['error' => 'No hay lista de precios']);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $list = [];
    foreach ($prices as $id => $p) {
        $list[] = ['id' => $id, 'name' => $p['name'], 'price' => (int)$p['price']];
    }
    jimaco_json_out(200, ['products' => $list]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $id = (string)($body['id'] ?? '');
    $price = filter_var($body['price'] ?? null, FILTER_VALIDATE_INT);
    if (!isset($prices[$id])) jimaco_json_out(404, ['error' => 'Producto no encontrado']);
    if ($price === false || $price < 1 || $price > 100000000) {
        jimaco_json_out(400, ['error' => 'Precio inválido']);
    }
    $prices[$id]['price'] = $price;
    jimaco_save_prices($prices);
    jimaco_json_out(200, ['ok' => true, 'id' => $id, 'price' => $price]);
}

jimaco_json_out(405, ['error' => 'Método no permitido']);
