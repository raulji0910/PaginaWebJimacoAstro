<?php
// Almacenamiento aislado para staging. En producción no hace nada (cada archivo conserva sus rutas de siempre).
// En staging exige 'storage_dir' en wompi-config.php y se detiene si falta o no es seguro: nunca busca
// carpetas alternativas que puedan compartir datos con producción.

const JIMACO_STAGING_HOST = 'staging.jimaco.com.co';

function jimaco_storage_config() {
    $file = __DIR__ . '/../wompi-config.php';
    $cfg = file_exists($file) ? (require $file) : [];
    return is_array($cfg) ? $cfg : [];
}

// Staging si lo dice la configuración o si la petición llega por el subdominio de staging
// (así un wompi-config.php de producción copiado por error a staging no apunta a los datos de producción).
function jimaco_is_staging() {
    $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    return $host === JIMACO_STAGING_HOST || (jimaco_storage_config()['environment'] ?? '') === 'staging';
}

function jimaco_storage_fail($reason) {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => "Almacenamiento de staging no disponible: $reason"], JSON_UNESCAPED_UNICODE);
    exit;
}

// Devuelve null en producción. En staging devuelve la raíz validada o detiene la petición.
function jimaco_staging_root() {
    static $root = false;
    if ($root !== false) return $root;
    if (!jimaco_is_staging()) return $root = null;

    $dir = (string)(jimaco_storage_config()['storage_dir'] ?? '');
    if ($dir === '') jimaco_storage_fail("falta 'storage_dir' en wompi-config.php");
    if ($dir[0] !== '/' && !preg_match('#^[A-Za-z]:[\\\\/]#', $dir)) jimaco_storage_fail("'storage_dir' debe ser una ruta absoluta");
    $real = realpath($dir);
    if ($real === false || !is_dir($real)) jimaco_storage_fail("la carpeta de 'storage_dir' no existe; créala en cPanel");
    if (!is_writable($real)) jimaco_storage_fail("la carpeta de 'storage_dir' no tiene permisos de escritura");

    $docroot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
    $inside = fn($path, $parent) => $parent !== '' && ($path === $parent || strpos($path . '/', rtrim($parent, '/') . '/') === 0);
    if ($inside($real, $docroot)) jimaco_storage_fail("'storage_dir' no puede estar dentro de la carpeta pública");
    if ($docroot !== '' && $inside($docroot, $real)) jimaco_storage_fail("'storage_dir' no puede contener la carpeta pública");

    // Carpetas que usa producción por defecto (arriba de la raíz web, también un nivel más arriba por si
    // staging vive dentro de public_html): storage_dir no puede ser esa raíz ni estar dentro de sus datos.
    foreach ([dirname($docroot), dirname(dirname($docroot))] as $legacy) {
        if ($real === (realpath($legacy) ?: $legacy)) {
            jimaco_storage_fail("'storage_dir' es la misma carpeta base que usa producción ($legacy)");
        }
        foreach (["$legacy/jimaco-orders", "$legacy/jimaco-data"] as $shared) {
            $sharedReal = realpath($shared) ?: $shared;
            if ($inside($real, $sharedReal)) jimaco_storage_fail("'storage_dir' está dentro de los datos de producción ($shared)");
        }
    }
    return $root = $real;
}

// Subcarpeta dentro de la raíz de staging (se crea si no existe).
function jimaco_staging_path($sub) {
    $root = jimaco_staging_root();
    if ($root === null) return null;
    $path = "$root/$sub";
    if (!is_dir($path) && !@mkdir($path, 0750, true)) jimaco_storage_fail("no se pudo crear $sub dentro de 'storage_dir'");
    return $path;
}
