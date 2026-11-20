import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { loadEnv } from 'vite';

// Solo desarrollo: emula public/api/wompi-checkout.php para probar en localhost (PHP no corre en `astro dev`).
export default function devWompi() {
  return {
    name: 'dev-wompi',
    hooks: {
      'astro:server:setup': ({ server }) => {
        server.middlewares.use('/api/wompi-checkout.php', async (req, res) => {
          const send = (code, obj) => {
            res.statusCode = code;
            res.setHeader('Content-Type', 'application/json; charset=utf-8');
            res.end(JSON.stringify(obj));
          };
          if (req.method !== 'POST') return send(405, { error: 'Método no permitido' });

          const env = loadEnv('development', process.cwd(), '');
          const publicKey = env.WOMPI_PUBLIC_KEY;
          const integritySecret = env.WOMPI_INTEGRITY_SECRET;
          if (!publicKey || !integritySecret) {
            return send(500, { error: 'Faltan WOMPI_PUBLIC_KEY o WOMPI_INTEGRITY_SECRET en .env.local' });
          }

          let raw = '';
          for await (const chunk of req) raw += chunk;
          let body;
          try { body = JSON.parse(raw); } catch { return send(400, { error: 'Solicitud inválida' }); }

          const { PRODUCTS } = await server.ssrLoadModule('/src/data/store.ts');
          const byId = Object.fromEntries(PRODUCTS.map((p) => [p.id, p]));

          let total = 0;
          const lines = [];
          for (const item of body.items || []) {
            const p = byId[String(item.id)];
            const qty = parseInt(item.quantity, 10);
            if (!p || !(qty >= 1 && qty <= 10000)) return send(400, { error: 'Producto inválido en el carrito' });
            total += p.price * qty;
            lines.push({ id: p.id, name: p.name, quantity: qty, price: p.price });
          }
          if (total <= 0) return send(400, { error: 'Monto inválido' });

          const c = body.customer || {};
          const docTypes = { cc: 'CC', nit: 'NIT', ce: 'CE', pasaporte: 'PP' };
          const docType = docTypes[String(c.docType || '').toLowerCase()];
          if (!/^\S+@\S+\.\S+$/.test(c.email || '') || !docType || !c.docNumber || !c.name || !c.phone || !c.address) {
            return send(400, { error: 'Datos del cliente incompletos' });
          }

          const fullName = [c.name, c.secondName, c.surname, c.secondSurname].filter(Boolean).join(' ');
          const phone = String(c.phone).replace(/\D/g, '');
          const cents = Math.round(total * 100);
          const reference = `JIM-DEV-${Date.now()}-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
          const signature = crypto.createHash('sha256').update(`${reference}${cents}COP${integritySecret}`).digest('hex');

          const dir = path.resolve(process.cwd(), '.dev-orders');
          fs.mkdirSync(dir, { recursive: true });
          fs.writeFileSync(path.join(dir, `${reference}.json`), JSON.stringify({ reference, total, items: lines, customer: { ...c, fullName } }, null, 2));

          const params = new URLSearchParams({
            'public-key': publicKey,
            currency: 'COP',
            'amount-in-cents': String(cents),
            reference,
            'signature:integrity': signature,
            'redirect-url': `http://localhost:4321/pago-exitoso`,
            'customer-data:email': c.email,
            'customer-data:full-name': fullName,
            'customer-data:phone-number': phone,
            'customer-data:legal-id': String(c.docNumber).replace(/[^0-9A-Za-z]/g, ''),
            'customer-data:legal-id-type': docType,
            'shipping-address:address-line-1': c.address,
            'shipping-address:country': 'CO',
            'shipping-address:phone-number': phone,
          });
          send(200, { checkoutUrl: `https://checkout.wompi.co/p/?${params}`, reference });
        });
      },
    },
  };
}
