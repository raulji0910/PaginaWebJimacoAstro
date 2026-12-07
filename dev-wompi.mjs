import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { loadEnv } from 'vite';
import { renderPedidoPagado } from './scripts/render-mail-pedido.mjs';

// Solo desarrollo: emula public/api/wompi-checkout.php para probar en localhost (PHP no corre en `astro dev`).
export default function devWompi() {
  return {
    name: 'dev-wompi',
    hooks: {
      'astro:server:setup': ({ server }) => {
        // Protección para túneles públicos: si el host no es local, solo se permite GET /pago-exitoso,
        // que se reenvía al destino local fijo conservando un id válido. Todo lo demás responde 404.
        const LOCAL_RETURN = 'http://localhost:4321/pago-exitoso';
        server.middlewares.use((req, res, next) => {
          const host = String(req.headers.host || '').replace(/:\d+$/, '').replace(/^\[|\]$/g, '');
          if (host === 'localhost' || host === '127.0.0.1') return next();
          const url = new URL(req.url || '/', 'http://x');
          if (req.method === 'GET' && (url.pathname === '/pago-exitoso' || url.pathname === '/pago-exitoso/')) {
            const id = url.searchParams.get('id') || '';
            res.statusCode = 302;
            res.setHeader('Location', /^[A-Za-z0-9-]{1,80}$/.test(id) ? `${LOCAL_RETURN}?id=${id}` : LOCAL_RETURN);
          } else {
            res.statusCode = 404;
            res.setHeader('Content-Type', 'text/plain; charset=utf-8');
          }
          res.setHeader('Cache-Control', 'no-store');
          res.end(res.statusCode === 404 ? 'Not found' : '');
        });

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
          const docNumber = String(c.docNumber || '').trim();
          if (!/^\S+@\S+\.\S+$/.test(c.email || '') || !docType || !/^\d+$/.test(docNumber) || !c.name || !c.phone || !c.address || !c.city) {
            return send(400, { error: 'Datos del cliente incompletos' });
          }

          // La URL de retorno debe existir ANTES de mandar al cliente a Wompi: un túnel vencido hace que Wompi
          // apruebe el pago pero devuelva al navegador a un dominio muerto y nunca se vea /pago-exitoso.
          if (env.WOMPI_REDIRECT_URL) {
            let reachable = false;
            try {
              const probe = new URL(env.WOMPI_REDIRECT_URL);
              probe.searchParams.set('id', 'verificacion-retorno');
              const r = await fetch(probe, { redirect: 'manual', signal: AbortSignal.timeout(6000) });
              reachable = r.status === 302 || r.status === 200;
            } catch {}
            if (!reachable) {
              console.warn('[dev-wompi] WOMPI_REDIRECT_URL no responde; no se inicia el pago. Actualiza el túnel en .env.local y reinicia Astro.');
              return send(503, { error: 'La URL de retorno del pago (WOMPI_REDIRECT_URL) no está disponible. Actualiza el túnel en .env.local y reinicia el servidor local antes de pagar.' });
            }
          }

          const fullName = String(c.name).trim();
          const phone = String(c.phone).replace(/\D/g, '');
          const cents = Math.round(total * 100);
          const reference = `JIM-DEV-${Date.now()}-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
          const signature = crypto.createHash('sha256').update(`${reference}${cents}COP${integritySecret}`).digest('hex');

          const dir = path.resolve(process.cwd(), '.dev-orders');
          fs.mkdirSync(dir, { recursive: true });
          fs.writeFileSync(path.join(dir, `${reference}.json`), JSON.stringify({
            reference, status: 'PENDING_PAYMENT', created_at: new Date().toISOString(), total, items: lines,
            customer: { ...c, docNumber, name: fullName, phone },
          }, null, 2));

          const params = new URLSearchParams({
            'public-key': publicKey,
            currency: 'COP',
            'amount-in-cents': String(cents),
            reference,
            'signature:integrity': signature,
            // Wompi rechaza (403) redirect-url locales; solo se envía si hay una URL pública en WOMPI_REDIRECT_URL.
            ...(env.WOMPI_REDIRECT_URL ? { 'redirect-url': env.WOMPI_REDIRECT_URL } : {}),
            'customer-data:email': c.email,
            'customer-data:full-name': fullName,
            'customer-data:phone-number': phone,
            'customer-data:legal-id': docNumber,
            'customer-data:legal-id-type': docType,
          });
          send(200, { checkoutUrl: `https://checkout.wompi.co/p/?${params}`, reference });
        });

        // Emulación local del panel admin y de sync-order.php (en el servidor los atiende PHP).
        const ordersDir = path.resolve(process.cwd(), '.dev-orders');
        const json = (res, code, obj) => {
          res.statusCode = code;
          res.setHeader('Content-Type', 'application/json; charset=utf-8');
          res.end(JSON.stringify(obj));
        };
        const readOrders = () => {
          if (!fs.existsSync(ordersDir)) return [];
          return fs.readdirSync(ordersDir).filter((f) => f.endsWith('.json')).map((f) => {
            const file = path.join(ordersDir, f);
            try {
              const o = JSON.parse(fs.readFileSync(file, 'utf8'));
              o.status ||= 'PENDING_PAYMENT';
              o.created_at ||= fs.statSync(file).mtime.toISOString();
              if (o.customer && !o.customer.name) o.customer.name = o.customer.fullName || '';
              return o;
            } catch { return null; }
          }).filter(Boolean).sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)));
        };
        const saveOrder = (o) => {
          fs.mkdirSync(ordersDir, { recursive: true });
          fs.writeFileSync(path.join(ordersDir, `${o.reference}.json`), JSON.stringify(o, null, 2));
        };
        // Igual que lib/wompi.php: con WOMPI_PRIVATE_KEY la consulta queda verificada; sin ella se intenta la pública.
        const fetchTx = async (id) => {
          const key = loadEnv('development', process.cwd(), '').WOMPI_PRIVATE_KEY || '';
          const hosts = key ? [key.startsWith('prv_test') ? 'sandbox.wompi.co' : 'production.wompi.co'] : ['sandbox.wompi.co', 'production.wompi.co'];
          for (const host of hosts) {
            try {
              const r = await fetch(`https://${host}/v1/transactions/${encodeURIComponent(id)}`, key ? { headers: { Authorization: `Bearer ${key}` } } : {});
              if (!r.ok) continue;
              const j = await r.json();
              if (j.data?.id === id) return { tx: j.data, sandbox: host.startsWith('sandbox'), verified_with_key: !!key };
            } catch {}
          }
          return null;
        };
        // Con llave privada (opcional) se puede buscar la transacción por referencia,
        // así los pedidos pendientes se resuelven solos aunque Wompi no vuelva al sitio.
        const fetchTxByRef = async (ref) => {
          const env = loadEnv('development', process.cwd(), '');
          const key = env.WOMPI_PRIVATE_KEY;
          if (!key) return null;
          const host = key.startsWith('prv_test') ? 'sandbox.wompi.co' : 'production.wompi.co';
          try {
            const r = await fetch(`https://${host}/v1/transactions?reference=${encodeURIComponent(ref)}`, { headers: { Authorization: `Bearer ${key}` } });
            const j = await r.json();
            const list = (j.data || []).sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)));
            return list[0] ? { tx: list[0], sandbox: host.startsWith('sandbox') } : null;
          } catch { return null; }
        };
        const FINAL = ['APPROVED', 'DECLINED', 'VOIDED', 'ERROR'];
        const applyTx = (o, { tx, sandbox, verified_with_key }, source = 'return_api_check') => {
          if (FINAL.includes(o.status) && !FINAL.includes(tx.status)) return o;
          if (o.status !== tx.status) (o.history ||= []).push({ status: tx.status, source, at: new Date().toISOString() });
          o.status = tx.status;
          o.status_message = tx.status_message || null;
          o.wompi_transaction_id = tx.id;
          o.payment_method = tx.payment_method_type || null;
          o.paid_amount = (tx.amount_in_cents || 0) / 100;
          o.sandbox = sandbox;
          o.verified_with_key = !!verified_with_key;
          o.updated_at = new Date().toISOString();
          return o;
        };
        const recordReturn = (id, data, count = true) => {
          const dir = path.join(ordersDir, '_returns');
          fs.mkdirSync(dir, { recursive: true });
          const file = path.join(dir, `${id.replace(/[^A-Za-z0-9-]/g, '')}.json`);
          const now = new Date().toISOString();
          const rec = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : { first_seen: now, count: 0 };
          fs.writeFileSync(file, JSON.stringify({ ...rec, ...data, last_seen: now, count: rec.count + (count ? 1 : 0) }, null, 2));
        };

        // Confirmación al comprador en local. Se llama solo cuando un pedido PASA a APPROVED tras la verificación
        // con la llave privada (nunca al cargar el panel ni al repetir la sincronización), y como máximo una vez por
        // referencia: el registro .dev-orders/_buyer-mail/<ref>.json se reserva con creación exclusiva.
        // Siempre deja la vista previa en .dev-orders/_mail-outbox/. El envío real exige WOMPI_LOCAL_MAIL_SEND=true,
        // un pago de Sandbox y un transporte SMTP local (nodemailer + variables SMTP_* en .env.local).
        const maskEmail = (e) => { const [u, d] = String(e).split('@'); return d ? `${u.slice(0, 1)}***@${d}` : '***'; };
        const LOGO = path.resolve(process.cwd(), 'public/api/lib/mail/logo-jimaco.png');
        const sendLocalMail = async (to, o) => {
          const env = loadEnv('development', process.cwd(), '');
          const missing = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_FROM'].filter((k) => !env[k]);
          if (missing.length) return { status: 'not_sent', reason: `faltan variables locales: ${missing.join(', ')}` };
          // No se envía a clientes hasta comprobar el SMTP con `npm run probar-smtp` (misma configuración).
          const marker = path.join(ordersDir, '_smtp-verificado.json');
          const expected = crypto.createHash('sha256').update([env.SMTP_HOST, Number(env.SMTP_PORT), env.SMTP_USER, env.SMTP_FROM].join('|')).digest('hex');
          let verified = null;
          try { verified = JSON.parse(fs.readFileSync(marker, 'utf8')); } catch {}
          if (verified?.config !== expected) return { status: 'not_sent', reason: 'SMTP sin verificar: ejecuta npm run probar-smtp' };
          let nodemailer;
          try { nodemailer = (await import('nodemailer')).default; } catch {
            return { status: 'not_sent', reason: 'no hay transporte de correo local (falta el paquete nodemailer)' };
          }
          const msg = renderPedidoPagado(o, { logoSrc: 'cid:logo-jimaco', urlTienda: 'http://localhost:4321/tienda' });
          try {
            const port = Number(env.SMTP_PORT);
            await nodemailer.createTransport({
              host: env.SMTP_HOST, port, secure: env.SMTP_SECURE ? env.SMTP_SECURE === 'true' : port === 465,
              auth: { user: env.SMTP_USER, pass: env.SMTP_PASS },
            }).sendMail({
              from: `JIMACO SAS <${env.SMTP_FROM}>`, to, subject: msg.subject, text: msg.text, html: msg.html,
              attachments: [{ filename: 'logo-jimaco.png', path: LOGO, cid: 'logo-jimaco' }],
            });
            return { status: 'sent' };
          } catch (e) {
            // Solo el código del error: nunca credenciales ni la respuesta completa del servidor SMTP.
            return { status: 'failed', reason: `error SMTP ${e?.code || e?.responseCode || 'desconocido'}` };
          }
        };
        const notifyBuyer = async (o, { sandbox }) => {
          if (o.status !== 'APPROVED' || !o.reference) return;
          const dir = path.join(ordersDir, '_buyer-mail');
          fs.mkdirSync(dir, { recursive: true });
          const file = path.join(dir, `${o.reference}.json`);
          let fd;
          try { fd = fs.openSync(file, 'wx'); } catch { return; } // ya se procesó esta referencia
          const to = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(o.customer?.email || '') ? o.customer.email : '';
          const env = loadEnv('development', process.cwd(), '');
          const wantSend = env.WOMPI_LOCAL_MAIL_SEND === 'true';
          const base = { reference: o.reference, to: to ? maskEmail(to) : null, sandbox: !!sandbox, at: new Date().toISOString() };
          let rec;
          try {
            if (env.WOMPI_BUYER_MAIL_MODE === 'off') rec = { ...base, status: 'skipped' };
            else if (!to) rec = { ...base, status: 'failed', reason: 'el pedido no tiene un correo válido' };
            else {
              const preview = renderPedidoPagado(o, { logoSrc: 'data', urlTienda: 'http://localhost:4321/tienda' });
              const out = path.join(ordersDir, '_mail-outbox');
              fs.mkdirSync(out, { recursive: true });
              fs.writeFileSync(path.join(out, `${o.reference}.txt`), `Para: ${to}\nAsunto: ${preview.subject}\n\n${preview.text}`);
              fs.writeFileSync(path.join(out, `${o.reference}.html`), preview.html);
              if (!wantSend) rec = { ...base, status: 'outbox' };
              else if (!sandbox) rec = { ...base, status: 'not_sent', reason: 'el envío local solo se permite con pagos de Sandbox' };
              else rec = { ...base, ...(await sendLocalMail(to, o)) };
            }
          } catch (e) {
            rec = { ...base, status: 'failed', reason: 'error al preparar el correo' };
          }
          fs.writeSync(fd, JSON.stringify(rec, null, 2));
          fs.closeSync(fd);
          return rec;
        };

        server.middlewares.use('/api/admin/session.php', (req, res) => json(res, 200, { admin: true }));
        server.middlewares.use('/api/admin/login.php', (req, res) => json(res, 200, { ok: true }));
        server.middlewares.use('/api/admin/orders.php', async (req, res) => {
          const url = new URL(req.url, 'http://x');
          // Solo lectura de archivos locales: listar, paginar o ver el detalle NO consulta a Wompi ni cambia estados
          // (igual que admin/orders.php). Los estados se actualizan con la sincronización manual (sync-order.php),
          // el retorno del pago o el webhook.
          let orders = readOrders();
          const ref = url.searchParams.get('ref');
          if (ref) {
            const o = orders.find((x) => x.reference === ref);
            return o ? json(res, 200, { order: o }) : json(res, 404, { error: 'Pedido no encontrado' });
          }
          // Igual que orders.php: buscar en TODOS los pedidos y luego devolver solo la página pedida.
          const q = (url.searchParams.get('q') || '').trim().toLowerCase();
          if (q) orders = orders.filter((o) => String(o.reference || '').toLowerCase().includes(q) || String(o.wompi_transaction_id || '').toLowerCase().includes(q));
          const perPage = Math.min(100, Math.max(1, parseInt(url.searchParams.get('per_page'), 10) || 5));
          const total = orders.length;
          const pages = Math.max(1, Math.ceil(total / perPage));
          const page = Math.min(pages, Math.max(1, parseInt(url.searchParams.get('page'), 10) || 1));
          json(res, 200, {
            total, page, per_page: perPage, pages,
            orders: orders.slice((page - 1) * perPage, page * perPage).map((o) => ({
              reference: o.reference, wompi_transaction_id: o.wompi_transaction_id || '', created_at: o.created_at, status: o.status, total: o.total,
              customer: o.customer?.name || '', email: o.customer?.email || '', items: (o.items || []).length, sandbox: !!o.sandbox,
            })),
          });
        });
        server.middlewares.use('/api/sync-order.php', async (req, res) => {
          const url = new URL(req.url, 'http://x');
          const id = (url.searchParams.get('id') || '').replace(/[^A-Za-z0-9-]/g, '');
          if (!id) return json(res, 200, { ok: false, error: 'Falta el id de la transacción' });
          let raw = '';
          for await (const chunk of req) raw += chunk;
          let body = {};
          try { body = JSON.parse(raw || '{}'); } catch {}
          recordReturn(id, { transaction_id: id, params: [...url.searchParams.keys()], source: url.searchParams.get('from') === 'admin' ? 'admin' : 'browser_return' });
          const found = await fetchTx(id);
          if (!found) {
            recordReturn(id, { lookup: 'NOT_FOUND' }, false);
            return json(res, 200, { ok: false, status: 'NOT_FOUND', error: 'Transacción no encontrada en Wompi' });
          }
          const ref = found.tx.reference;
          recordReturn(id, { reference: ref, lookup: found.tx.status, verified_with_key: found.verified_with_key }, false);
          const existing = readOrders().find((x) => x.reference === ref);
          const prevStatus = existing?.status;
          const o = existing || {
            reference: ref, created_at: new Date().toISOString(), total: (found.tx.amount_in_cents || 0) / 100, items: [],
            customer: { name: found.tx.customer_data?.full_name || '', email: found.tx.customer_email || '', phone: found.tx.customer_data?.phone_number || '' },
          };
          if (body.reference === ref) {
            if (!o.items?.length && Array.isArray(body.items)) o.items = body.items;
            for (const k of ['address', 'city', 'country', 'email', 'phone', 'name', 'docType', 'docNumber']) {
              if (!o.customer?.[k] && body.customer?.[k]) (o.customer ||= {})[k] = String(body.customer[k]);
            }
          }
          applyTx(o, found);
          // Solo en la transición a APPROVED verificada con llave privada (o si el panel la detectó antes).
          const due = found.verified_with_key && o.status === 'APPROVED' && (prevStatus !== 'APPROVED' || o.buyer_mail_due);
          delete o.buyer_mail_due;
          saveOrder(o);
          if (due) await notifyBuyer(o, { sandbox: found.sandbox });
          json(res, 200, { ok: true, status: found.tx.status, reference: ref, sandbox: found.sandbox, verified_with_key: found.verified_with_key });
        });
      },
    },
  };
}
