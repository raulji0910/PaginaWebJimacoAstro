<?php
// Precios públicos: la tienda los consulta al cargar para mostrar el precio vigente.
require __DIR__ . '/lib/catalog.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');

$prices = jimaco_prices();
echo json_encode($prices ?? new stdClass(), JSON_UNESCAPED_UNICODE);
