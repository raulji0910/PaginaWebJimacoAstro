// Arma el correo de pedido pagado desde public/api/lib/mail/ (mismas plantillas que wompi_buyer_mail_render en PHP).
// Devuelve null si el estado validado no es APPROVED.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../public/api/lib/mail');

const clean = (v) => String(v ?? '').replace(/[\x00-\x1F\x7F]+/g, ' ').trim();
const esc = (v) => clean(v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c]));
const fill = (tpl, map) => tpl.replace(/\{\{([A-Z_]+)\}\}/g, (m, k) => (k in map ? map[k] : m));

// logoSrc: 'cid:logo-jimaco' al enviar; 'data' incrusta el logo en el HTML (vista previa en navegador).
export function renderPedidoPagado(order, { logoSrc = 'data', urlTienda = 'https://jimaco.com.co/tienda' } = {}) {
  if (order?.status !== 'APPROVED') return null;
  let html = fs.readFileSync(path.join(DIR, 'pedido-pagado.html'), 'utf8');
  const text = fs.readFileSync(path.join(DIR, 'pedido-pagado.txt'), 'utf8');

  const name = clean(order.customer?.name) || 'cliente';
  const ref = clean(order.reference);
  const amount = '$' + Math.round(Number(order.paid_amount ?? order.total ?? 0)).toLocaleString('de-DE');

  const rowTpl = (html.match(/<!--ITEM\s*([\s\S]*?)\s*ITEM-->/) || [])[1] || '';
  html = html.replace(/<!--ITEM[\s\S]*?ITEM-->\s*/, '');
  const items = order.items || [];
  const rowsHtml = items.map((i) => fill(rowTpl, { PRODUCTO: esc(i.name), CANTIDAD: String(parseInt(i.quantity, 10) || 0) })).join('');
  const rowsText = items.map((i) => `- ${parseInt(i.quantity, 10) || 0} x ${clean(i.name)}`).join('\n') || '- (sin detalle)';

  const logo = logoSrc === 'data'
    ? 'data:image/png;base64,' + fs.readFileSync(path.join(DIR, 'logo-jimaco.png')).toString('base64')
    : logoSrc;
  const preheader = `Pago aprobado: tu pedido ${ref} quedó registrado en JIMACO SAS.`;
  return {
    subject: `Confirmación de pago - JIMACO SAS - Pedido ${ref}`,
    html: fill(html, { PREHEADER: esc(preheader), NOMBRE: esc(name), REFERENCIA: esc(ref), MONTO: esc(amount), PRODUCTOS: rowsHtml, LOGO_SRC: esc(logo), URL_TIENDA: esc(urlTienda) }),
    text: fill(text, { NOMBRE: name, REFERENCIA: ref, MONTO: amount, PRODUCTOS: rowsText, URL_TIENDA: urlTienda }),
  };
}
