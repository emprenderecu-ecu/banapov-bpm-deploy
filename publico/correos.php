<?php
// Envía los correos de hallazgos que la aplicación deja en cola (colección "correos").
// En cPanel > Tareas Cron, cada minuto:  php /home/CUENTA/public_html/RUTA/correos.php
// Solo se ejecuta desde la tarea programada, no desde el navegador.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/comun.php';

function guardar_correo(string $clave, array $c): void {
    sync_guardar('servidor', [['col' => 'correos', 'clave' => $clave, 'dato' => json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]]);
}

// Cliente SMTP mínimo (SSL en 465, STARTTLS en 587) con adjuntos.
function smtp_enviar(array $smtp, array $c, array $para, array $copia): void {
    $puerto = (int)($smtp['puerto'] ?? 587);
    $host = ($puerto === 465 ? 'ssl://' : 'tcp://') . $smtp['host'] . ':' . $puerto;
    $s = stream_socket_client($host, $errno, $errstr, 30);
    if (!$s) throw new RuntimeException("No conecta con {$smtp['host']}: $errstr");
    stream_set_timeout($s, 30);
    $leer = function () use ($s) {
        $r = '';
        while (($l = fgets($s, 515)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
        return $r;
    };
    $orden = function (string $cmd, array $ok) use ($s, $leer) {
        fwrite($s, $cmd . "\r\n");
        $r = $leer();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException('SMTP: ' . trim($r));
        return $r;
    };
    $leer();
    $orden('EHLO banapov', [250]);
    if ($puerto !== 465) {
        $orden('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('No se pudo iniciar TLS');
        $orden('EHLO banapov', [250]);
    }
    $orden('AUTH LOGIN', [334]);
    $orden(base64_encode($smtp['usuario']), [334]);
    $orden(base64_encode($smtp['clave']), [235]);
    $remitente = $smtp['remitente'] ?: $smtp['usuario'];
    preg_match('/<([^>]+)>/', $remitente, $m);
    $orden('MAIL FROM:<' . ($m[1] ?? $smtp['usuario']) . '>', [250]);
    foreach (array_merge($para, $copia) as $d) $orden("RCPT TO:<$d>", [250, 251]);
    $orden('DATA', [354]);

    $limite = 'b' . bin2hex(random_bytes(8));
    $enc = fn($t) => '=?UTF-8?B?' . base64_encode($t) . '?=';
    $nombre_remitente = trim(preg_replace('/<[^>]+>/', '', $remitente));
    $cab = [
        'Date: ' . date('r'),
        'From: ' . ($nombre_remitente !== '' && isset($m[1]) ? $enc($nombre_remitente) . " <{$m[1]}>" : $remitente),
        'To: ' . implode(', ', $para),
    ];
    if ($copia) $cab[] = 'Cc: ' . implode(', ', $copia);
    $cab[] = 'Subject: ' . $enc($c['asunto'] ?? 'Hallazgos BPM');
    $cab[] = 'MIME-Version: 1.0';
    $cab[] = "Content-Type: multipart/mixed; boundary=\"$limite\"";
    $cuerpo = "--$limite\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($c['texto'] ?? ''));
    foreach (array_slice($c['adjuntos'] ?? [], 0, 10) as $a) {
        [$tipo_cab, $datos] = array_pad(explode(',', (string)($a['data'] ?? ''), 2), 2, '');
        if (!str_contains($tipo_cab, ';base64')) continue;
        $tipo = explode(';', substr($tipo_cab, 5))[0] ?: 'image/jpeg';
        $archivo = str_replace('"', '', $a['nombre'] ?? 'foto.jpg');
        $cuerpo .= "--$limite\r\nContent-Type: $tipo; name=\"$archivo\"\r\nContent-Transfer-Encoding: base64\r\n"
                 . "Content-Disposition: attachment; filename=\"$archivo\"\r\n\r\n" . chunk_split(preg_replace('/\s+/', '', $datos));
    }
    $cuerpo .= "--$limite--\r\n";
    $mensaje = implode("\r\n", $cab) . "\r\n\r\n" . $cuerpo;
    $mensaje = preg_replace('/^\./m', '..', $mensaje);   // un punto al inicio de línea se duplica
    $orden($mensaje . "\r\n.", [250]);
    $orden('QUIT', [221]);
    fclose($s);
}

global $CONFIG;
$smtp = $CONFIG['smtp'] ?? [];
$libreta = $CONFIG['destinatarios'] ?? [];
$st = db()->query("SELECT clave, dato FROM sync_estado WHERE coleccion = 'correos' AND dato IS NOT NULL");
foreach ($st->fetchAll() as $fila) {
    $c = json_decode($fila['dato'], true);
    if (!is_array($c) || !in_array($c['estado'] ?? '', ['pendiente', 'error'], true)) continue;
    $dirs = []; $copias = [];
    foreach ($c['para'] ?? [] as $n) $dirs[$n] = trim($libreta[$n] ?? '');
    foreach ($c['cc'] ?? [] as $n) $copias[$n] = trim($libreta[$n] ?? '');
    $listas = array_values(array_filter($dirs));
    $sin_cuenta = empty($smtp['host']) || str_contains($smtp['host'], 'tudominio');
    if ($sin_cuenta || !$listas) {
        $aviso = $sin_cuenta ? 'falta configurar la cuenta de correo en config.php del hosting'
                             : 'faltan las direcciones de los destinatarios en config.php del hosting';
        if (($c['aviso'] ?? '') !== $aviso) { $c['aviso'] = $aviso; guardar_correo($fila['clave'], $c); }
        continue;
    }
    try {
        smtp_enviar($smtp, $c, $listas, array_values(array_filter($copias)));
        $c['estado'] = 'enviado';
        $c['enviado'] = date('d/m/y H:i');
        $c['aviso'] = '';
        $c['enviadoA'] = array_keys(array_filter($dirs + $copias));
    } catch (Throwable $e) {   // se reintenta en la próxima vuelta
        $c['estado'] = 'error';
        $c['aviso'] = mb_substr($e->getMessage(), 0, 200);
    }
    guardar_correo($fila['clave'], $c);
}
