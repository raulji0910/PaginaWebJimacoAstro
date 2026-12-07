// Prueba el SMTP local enviando UN correo solo a WOMPI_LOCAL_MAIL_TEST_TO (tu dirección, en .env.local).
// Si sale bien, guarda .dev-orders/_smtp-verificado.json; dev-wompi.mjs no envía a clientes sin esa marca.
// Uso: npm run probar-smtp
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { loadEnv } from 'vite';
import nodemailer from 'nodemailer';

const env = loadEnv('development', process.cwd(), '');
const required = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM', 'WOMPI_LOCAL_MAIL_TEST_TO'];
const missing = required.filter((k) => !env[k]);
if (missing.length) {
  console.log(`No se envió nada. Faltan en .env.local: ${missing.join(', ')}`);
  process.exit(1);
}
const isEmail = (v) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v);
if (!isEmail(env.WOMPI_LOCAL_MAIL_TEST_TO) || !isEmail(env.SMTP_FROM)) {
  console.log('No se envió nada. WOMPI_LOCAL_MAIL_TEST_TO y SMTP_FROM deben ser direcciones de correo válidas.');
  process.exit(1);
}

const mask = (e) => { const [u, d] = e.split('@'); return `${u.slice(0, 1)}***@${d}`; };
const port = Number(env.SMTP_PORT);
const transport = nodemailer.createTransport({
  host: env.SMTP_HOST, port, secure: env.SMTP_SECURE ? env.SMTP_SECURE === 'true' : port === 465,
  auth: { user: env.SMTP_USER, pass: env.SMTP_PASS },
});

try {
  await transport.verify();
  const info = await transport.sendMail({
    from: `JIMACO SAS <${env.SMTP_FROM}>`,
    to: env.WOMPI_LOCAL_MAIL_TEST_TO,
    subject: 'Prueba de SMTP local - JIMACO SAS',
    text: 'Este es un correo de prueba del servidor local de JIMACO. Si lo recibes, el SMTP local funciona.\n',
  });
  const accepted = (info.accepted || []).length > 0;
  if (!accepted) {
    console.log(`El servidor SMTP no aceptó el destinatario ${mask(env.WOMPI_LOCAL_MAIL_TEST_TO)}. No se guardó la verificación.`);
    process.exit(1);
  }
  const dir = path.resolve(process.cwd(), '.dev-orders');
  fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(path.join(dir, '_smtp-verificado.json'), JSON.stringify({
    at: new Date().toISOString(),
    // Huella de la configuración (sin la contraseña): si cambia el SMTP, hay que volver a probar.
    config: crypto.createHash('sha256').update([env.SMTP_HOST, port, env.SMTP_USER, env.SMTP_FROM].join('|')).digest('hex'),
  }, null, 2));
  console.log(`SMTP aceptó el correo de prueba para ${mask(env.WOMPI_LOCAL_MAIL_TEST_TO)}. Revisa tu bandeja (y spam) para confirmar que llegó.`);
} catch (e) {
  console.log(`No se pudo enviar: error SMTP ${e?.code || e?.responseCode || 'desconocido'}. No se guardó la verificación.`);
  process.exit(1);
}
