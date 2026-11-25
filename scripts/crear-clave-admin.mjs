// Genera el contenido de admin-config.php para el panel admin.
// Uso (PowerShell):
//   $env:ADMIN_USER="admin"; $env:ADMIN_PASSWORD="tu-clave-larga"; node scripts/crear-clave-admin.mjs
// La contraseña NO se guarda en ningún archivo: copia la salida y pégala en el servidor.
import crypto from 'node:crypto';

const user = process.env.ADMIN_USER;
const password = process.env.ADMIN_PASSWORD;

if (!user || !password || password.length < 12) {
  console.error('Define ADMIN_USER y ADMIN_PASSWORD (la contraseña debe tener al menos 12 caracteres).');
  process.exit(1);
}

const salt = crypto.randomBytes(16).toString('hex');
// Mismo cálculo que public/api/lib/auth y login.php: PBKDF2-SHA256, 200.000 iteraciones, 32 bytes en hex.
const hash = crypto.pbkdf2Sync(password, salt, 200000, 32, 'sha256').toString('hex');

console.log(`<?php
// Guardar en: jimaco-data/admin-config.php (fuera de public_html). No compartir.
return [
    'user' => '${user.replace(/'/g, "\\'")}',
    'salt' => '${salt}',
    'hash' => '${hash}',
];`);
