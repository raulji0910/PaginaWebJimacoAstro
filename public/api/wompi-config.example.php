<?php
// Copia este archivo como wompi-config.php EN EL SERVIDOR (public_html/api/) y llena los valores.
// wompi-config.php NO se sube a git.
return [
    'public_key'       => 'pub_prod_XXXXXXXX',
    'integrity_secret' => 'prod_integrity_XXXXXXXX',
    'events_secret'    => 'prod_events_XXXXXXXX',
    // Llave privada: Wompi exige consultar transacciones desde el servidor con ella (prv_test_ en sandbox).
    'private_key'      => 'prv_prod_XXXXXXXX',
    'site_url'         => 'https://jimaco.com.co',
    // Entorno: 'production' (por defecto) o 'staging'. Las peticiones a staging.jimaco.com.co se tratan
    // como staging aunque aquí diga otra cosa.
    'environment'      => 'production',
    // SOLO staging: ruta ABSOLUTA, fuera de la carpeta pública y distinta de la de producción, donde staging
    // guarda pedidos, bitácoras de Wompi, buzón de correo, precios y usuario del panel. Sin ella, staging se
    // detiene con un error (503). En producción se deja vacío y se usan las carpetas de siempre.
    // Ejemplo de forma (no es la ruta real): '/home/USUARIO/jimaco-staging-data'
    'storage_dir'      => '',
    // Correo de confirmación al comprador (se envía con mail() del hosting, igual que el aviso a ventas).
    'buyer_mail' => [
        'enabled'         => true,
        'from'            => 'no-reply@jimaco.com.co',
        // Pagos de Sandbox: 'outbox' (no envía; guarda una copia en jimaco-data/wompi-mail-outbox),
        // 'send' (envía SOLO a sandbox_test_to) u 'off'. En producción siempre se envía al comprador.
        'sandbox_mode'    => 'outbox',
        'sandbox_test_to' => '',
    ],
];
