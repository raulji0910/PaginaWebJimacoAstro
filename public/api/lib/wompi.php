<?php
// Utilidades Wompi compartidas: consulta verificada de transacciones, registro idempotente de pedidos y bitácora.
require_once __DIR__ . '/storage.php';

function wompi_config() {
    $file = __DIR__ . '/../wompi-config.php';
    return file_exists($file) ? (require $file) : [];
}

function wompi_orders_dir() {
    if (($d = jimaco_staging_path('jimaco-orders')) !== null) return $d;
    foreach ([
        dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders',
        dirname(dirname($_SERVER['DOCUMENT_ROOT'])) . '/jimaco-orders',
        $_SERVER['DOCUMENT_ROOT'] . '/jimaco-orders-data',
    ] as $c) {
        if (is_dir($c)) return $c;
    }
    $dir = dirname($_SERVER['DOCUMENT_ROOT']) . '/jimaco-orders';
    @mkdir($dir, 0750, true);
    return $dir;
}

function wompi_log_dir($kind) {
    if (($d = jimaco_staging_path("jimaco-data/wompi-$kind")) !== null) return $d;
    $dir = dirname($_SERVER['DOCUMENT_ROOT']) . "/jimaco-data/wompi-$kind";
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    return $dir;
}

// Registro idempotente: un archivo por clave; repetir la misma clave solo actualiza last_seen y count.
function wompi_record($kind, $key, array $data, $count = true) {
    $key = preg_replace('/[^A-Za-z0-9\-_]/', '', $key);
    if ($key === '') return;
    $file = wompi_log_dir($kind) . "/$key.json";
    $now = date('c');
    $rec = file_exists($file) ? (json_decode(file_get_contents($file), true) ?: []) : ['first_seen' => $now, 'count' => 0];
    $rec = array_merge($rec, $data, ['last_seen' => $now, 'count' => ($rec['count'] ?? 0) + ($count ? 1 : 0)]);
    file_put_contents($file, json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

// Consulta la transacción en Wompi desde el servidor. Con llave privada (recomendado por Wompi) queda verificada;
// sin ella se intenta la consulta pública, que Wompi ya no garantiza.
function wompi_fetch_transaction($id) {
    $cfg = wompi_config();
    $key = $cfg['private_key'] ?? '';
    $hosts = $key
        ? [strpos($key, 'prv_test') === 0 ? 'sandbox.wompi.co' : 'production.wompi.co']
        : ['production.wompi.co', 'sandbox.wompi.co'];
    foreach ($hosts as $host) {
        $headers = "Accept: application/json\r\n" . ($key ? "Authorization: Bearer $key\r\n" : '');
        $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true, 'header' => $headers]]);
        $raw = @file_get_contents("https://$host/v1/transactions/" . rawurlencode($id), false, $ctx);
        $tx = $raw ? (json_decode($raw, true)['data'] ?? null) : null;
        if ($tx && ($tx['id'] ?? '') === $id) {
            return ['tx' => $tx, 'sandbox' => $host === 'sandbox.wompi.co', 'verified_with_key' => (bool)$key];
        }
    }
    return null;
}

const WOMPI_FINAL = ['APPROVED', 'DECLINED', 'VOIDED', 'ERROR'];

// Aplica el estado de Wompi a un pedido. Nunca reemplaza un estado final por uno pendiente
// y solo agrega al historial cuando el estado cambia (idempotente ante retornos o eventos repetidos).
function wompi_apply(array $order, array $tx, $source, $sandbox = null) {
    $current = $order['status'] ?? 'PENDING_PAYMENT';
    $new = $tx['status'] ?? '';
    if (in_array($current, WOMPI_FINAL, true) && !in_array($new, WOMPI_FINAL, true)) return $order;

    if ($current !== $new) {
        $order['history'][] = ['status' => $new, 'source' => $source, 'at' => date('c')];
    }
    $order['status'] = $new;
    $order['status_message'] = $tx['status_message'] ?? null;
    $order['wompi_transaction_id'] = $tx['id'] ?? null;
    $order['payment_method'] = $tx['payment_method_type'] ?? null;
    $order['paid_amount'] = isset($tx['amount_in_cents']) ? $tx['amount_in_cents'] / 100 : null;
    if ($sandbox !== null) $order['sandbox'] = $sandbox;
    $order['updated_at'] = date('c');
    return $order;
}

// ---------- Correo de confirmación al comprador ----------
// Independiente del aviso interno a ventas (campo 'notified'). Se registra en el pedido como 'buyer_mail'.

function wompi_mask_email($email) {
    $parts = explode('@', (string)$email, 2);
    if (count($parts) !== 2) return '***';
    return substr($parts[0], 0, 1) . '***@' . $parts[1];
}

// Modo efectivo: en producción 'send'; en Sandbox 'outbox' (no envía, guarda una copia) salvo que se configure otro.
function wompi_buyer_mail_mode($sandbox) {
    $cfg = wompi_config()['buyer_mail'] ?? [];
    if (isset($cfg['enabled']) && !$cfg['enabled']) return 'off';
    if (!$sandbox) return 'send';
    $mode = $cfg['sandbox_mode'] ?? 'outbox';
    return in_array($mode, ['outbox', 'send', 'off'], true) ? $mode : 'outbox';
}

// Arma el correo desde las plantillas de lib/mail/ (las mismas que usa dev-wompi.mjs).
// Devuelve null si el estado validado no es APPROVED: el texto "pago aprobado" nunca sale en otro caso.
function wompi_buyer_mail_render(array $order, $logoSrc = 'cid:logo-jimaco') {
    if (($order['status'] ?? '') !== 'APPROVED') return null;
    $dir = __DIR__ . '/mail';
    $html = @file_get_contents("$dir/pedido-pagado.html");
    $text = @file_get_contents("$dir/pedido-pagado.txt");
    if ($html === false || $text === false) return null;

    $clean = fn($v) => trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v));
    $h = fn($v) => htmlspecialchars($clean($v), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $name = $clean($order['customer']['name'] ?? '') ?: 'cliente';
    $ref = $clean($order['reference'] ?? '');
    $amount = '$' . number_format((float)($order['paid_amount'] ?? $order['total'] ?? 0), 0, ',', '.');

    preg_match('/<!--ITEM\s*(.*?)\s*ITEM-->/s', $html, $m);
    $rowTpl = $m[1] ?? '';
    $html = preg_replace('/<!--ITEM.*?ITEM-->\s*/s', '', $html);
    $rowsHtml = '';
    $rowsText = [];
    foreach ($order['items'] ?? [] as $i) {
        $qty = (int)($i['quantity'] ?? 0);
        $rowsHtml .= strtr($rowTpl, ['{{PRODUCTO}}' => $h($i['name'] ?? ''), '{{CANTIDAD}}' => $qty]);
        $rowsText[] = '- ' . $qty . ' x ' . $clean($i['name'] ?? '');
    }

    $site = rtrim((string)(wompi_config()['site_url'] ?? ''), '/');
    $tienda = (preg_match('#^https://[A-Za-z0-9.-]+$#', $site) ? $site : 'https://jimaco.com.co') . '/tienda';
    $preheader = "Pago aprobado: tu pedido $ref quedó registrado en JIMACO SAS.";
    return [
        'subject' => "Confirmación de pago - JIMACO SAS - Pedido $ref",
        'html' => strtr($html, [
            '{{PREHEADER}}' => $h($preheader), '{{NOMBRE}}' => $h($name), '{{REFERENCIA}}' => $h($ref),
            '{{MONTO}}' => $h($amount), '{{PRODUCTOS}}' => $rowsHtml,
            '{{LOGO_SRC}}' => $h($logoSrc), '{{URL_TIENDA}}' => $h($tienda),
        ]),
        'text' => strtr($text, [
            '{{NOMBRE}}' => $name, '{{REFERENCIA}}' => $ref, '{{MONTO}}' => $amount,
            '{{PRODUCTOS}}' => $rowsText ? implode("\n", $rowsText) : '- (sin detalle)',
            '{{URL_TIENDA}}' => $tienda,
        ]),
    ];
}

// Envía (una sola vez) la confirmación al comprador de un pedido APPROVED. El registro del envío vive en
// jimaco-data/wompi-buyer-mail/<referencia>.json, separado del pedido para que ninguna otra escritura lo borre,
// y se toma con bloqueo exclusivo para que el webhook y el retorno simultáneos no envíen dos veces.
// Nunca lanza excepciones: un fallo del correo no debe afectar la respuesta a Wompi.
function wompi_notify_buyer($orderFile, $sandbox) {
    try {
        $order = json_decode(@file_get_contents($orderFile), true) ?: [];
        $ref = preg_replace('/[^A-Za-z0-9\-]/', '', $order['reference'] ?? '');
        if ($ref === '' || ($order['status'] ?? '') !== 'APPROVED') return;

        $fh = @fopen(wompi_log_dir('buyer-mail') . "/$ref.json", 'c+');
        if (!$fh) return;
        if (!flock($fh, LOCK_EX)) { fclose($fh); return; }
        $mail = json_decode(stream_get_contents($fh), true) ?: [];
        if (in_array($mail['status'] ?? '', ['sent', 'outbox', 'skipped'], true) || ($mail['attempts'] ?? 0) >= 5) {
            flock($fh, LOCK_UN); fclose($fh); return;
        }

        $mode = wompi_buyer_mail_mode($sandbox);
        $cfg = wompi_config()['buyer_mail'] ?? [];
        $to = filter_var($order['customer']['email'] ?? '', FILTER_VALIDATE_EMAIL);
        if ($sandbox && $mode === 'send') {
            // Prueba controlada: en Sandbox solo se envía a la dirección de prueba configurada.
            $to = filter_var($cfg['sandbox_test_to'] ?? '', FILTER_VALIDATE_EMAIL);
        }
        $msg = wompi_buyer_mail_render($order);
        $attempts = ($mail['attempts'] ?? 0) + 1;
        $base = ['reference' => $ref, 'mode' => $mode, 'attempts' => $attempts, 'at' => date('c')];

        if ($mode === 'off') {
            $mail = $base + ['status' => 'skipped'];
        } elseif (!$to) {
            $mail = $base + ['status' => 'failed', 'reason' => 'destinatario inválido o sin configurar'];
        } elseif (!$msg) {
            $mail = $base + ['status' => 'failed', 'reason' => 'no se pudo armar el correo'];
        } elseif ($mode === 'outbox') {
            $out = wompi_log_dir('mail-outbox');
            $logo = @file_get_contents(__DIR__ . '/mail/logo-jimaco.png');
            $preview = wompi_buyer_mail_render($order, $logo ? 'data:image/png;base64,' . base64_encode($logo) : '');
            $ok = @file_put_contents("$out/$ref.txt", "Para: $to\nAsunto: {$msg['subject']}\n\n{$msg['text']}", LOCK_EX) !== false
                && @file_put_contents("$out/$ref.html", $preview['html'], LOCK_EX) !== false;
            $mail = $base + ($ok ? ['status' => 'outbox', 'to' => wompi_mask_email($to)] : ['status' => 'failed', 'reason' => 'no se pudo guardar la copia']);
        } else {
            $from = filter_var($cfg['from'] ?? 'no-reply@jimaco.com.co', FILTER_VALIDATE_EMAIL) ?: 'no-reply@jimaco.com.co';
            $alt = 'jimaco_alt_' . bin2hex(random_bytes(8));
            $rel = 'jimaco_rel_' . bin2hex(random_bytes(8));
            $logo = @file_get_contents(__DIR__ . '/mail/logo-jimaco.png');
            $headers = "From: JIMACO SAS <$from>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$alt\"";
            $htmlPart = $logo
                ? "Content-Type: multipart/related; boundary=\"$rel\"\r\n\r\n"
                    . "--$rel\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($msg['html']))
                    . "--$rel\r\nContent-Type: image/png; name=\"logo-jimaco.png\"\r\nContent-Transfer-Encoding: base64\r\n"
                    . "Content-ID: <logo-jimaco>\r\nContent-Disposition: inline; filename=\"logo-jimaco.png\"\r\n\r\n"
                    . chunk_split(base64_encode($logo))
                    . "--$rel--\r\n"
                : "Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                    . chunk_split(base64_encode($msg['html']));
            $body = "--$alt\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($msg['text']))
                . "--$alt\r\n" . $htmlPart
                . "--$alt--";
            $ok = @mail($to, '=?UTF-8?B?' . base64_encode($msg['subject']) . '?=', $body, $headers);
            $mail = $base + ($ok ? ['status' => 'sent', 'to' => wompi_mask_email($to)] : ['status' => 'failed', 'reason' => 'mail() devolvió falso']);
        }
        if ($mail['status'] === 'failed') {
            $mail['to'] = $to ? wompi_mask_email($to) : null;
            wompi_record('mail-failures', $ref, ['reference' => $ref, 'to' => $mail['to'], 'reason' => $mail['reason'], 'mode' => $mode]);
        }

        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($mail, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
    } catch (Throwable $e) {
    }
}
