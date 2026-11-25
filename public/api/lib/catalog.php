<?php
// Precios editables desde el panel admin. Vive FUERA de public_html para que
// un nuevo despliegue (que reemplaza public_html) no borre los cambios de precio.

function jimaco_data_dir() {
    $dir = dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-data';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

// Devuelve [id => ['name' => ..., 'price' => ...]] o null si no hay datos.
function jimaco_prices() {
    $file = jimaco_data_dir() . '/prices.json';
    if (!file_exists($file)) {
        // Primera vez: se copian los precios iniciales que genera el build.
        $seed = __DIR__ . '/../prices.json';
        if (!file_exists($seed)) return null;
        copy($seed, $file);
    }
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

function jimaco_save_prices($prices) {
    $file = jimaco_data_dir() . '/prices.json';
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode($prices, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    rename($tmp, $file);
}
