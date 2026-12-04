<?php
// API del Sistema BPM Banapov en hosting: /api/sync, /api/pin/<acción> y /api/estado.
// .htaccess dirige /api/... a este archivo (api.php?r=...).
require __DIR__ . '/comun.php';

function responder($datos, int $codigo = 200): void {
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function cuerpo_json(): array {
    $c = json_decode(file_get_contents('php://input'), true);
    return is_array($c) ? $c : [];
}

// ---------------------------------------------------------------------
// PIN de acceso: 4 dígitos por usuario. Se guarda solo sal + hash y se compara aquí.
// Mismo cálculo que servidor_web.py (PBKDF2-SHA256, 120.000 vueltas): los PIN sirven en ambos.
// ---------------------------------------------------------------------
const PIN_ITERACIONES = 120000;
const PIN_MAX_FALLOS = 5;
const PIN_ESPERA_SEG = 60;
const PIN_RESTABLECEN = [6, 7, 9, 10];   // Asesor Empresarial, Gerencia y usuarios de acceso total

function pin_autorizan_restablecer(): array {
    $ids = array_fill_keys(PIN_RESTABLECEN, true);
    $st = db()->query("SELECT dato FROM sync_estado WHERE coleccion = 'usuariosCfg' AND dato IS NOT NULL");
    foreach ($st as $f) {
        $c = json_decode($f['dato'], true);
        if (!is_array($c) || !isset($c['id']) || !is_numeric($c['id'])) continue;
        $uid = (int)$c['id'];
        $acciones = $c['acciones'] ?? null;
        if (!empty($c['inactivo']) || (is_array($acciones) && !in_array('pines', $acciones, true))) unset($ids[$uid]);
        elseif (is_array($acciones) && in_array('pines', $acciones, true)) $ids[$uid] = true;
    }
    return array_keys($ids);
}

function pin_hash(string $pin, string $sal): string {
    return hash_pbkdf2('sha256', $pin, hex2bin($sal), PIN_ITERACIONES, 64);
}

function pin_filas(): array {
    return array_map(fn($f) => [(int)$f['usuario_id'], $f['sal'], $f['hash']],
        db()->query("SELECT usuario_id, sal, hash FROM acceso_pin")->fetchAll());
}

function pin_dueno($pin, array $filas) {
    foreach ($filas as [$u, $sal, $h]) if (hash_equals($h, pin_hash($pin, $sal))) return $u;
    return null;
}

function pin_guardar(int $usuario, string $pin): void {
    $sal = bin2hex(random_bytes(16));
    db()->prepare("REPLACE INTO acceso_pin (usuario_id, sal, hash) VALUES (?, ?, ?)")->execute([$usuario, $sal, pin_hash($pin, $sal)]);
}

function pin_espera(string $ip): int {
    $st = db()->prepare("SELECT hasta FROM acceso_pin_fallo WHERE ip = ?");
    $st->execute([$ip]);
    $hasta = (int)$st->fetchColumn();
    return $hasta > time() ? $hasta - time() + 1 : 0;
}

function pin_fallo(string $ip): void {
    $st = db()->prepare("SELECT fallos FROM acceso_pin_fallo WHERE ip = ?");
    $st->execute([$ip]);
    $fallos = (int)$st->fetchColumn() + 1;
    [$fallos, $hasta] = $fallos >= PIN_MAX_FALLOS ? [0, time() + PIN_ESPERA_SEG] : [$fallos, 0];
    db()->prepare("REPLACE INTO acceso_pin_fallo (ip, fallos, hasta) VALUES (?, ?, ?)")->execute([$ip, $fallos, $hasta]);
}

function pin_valido($v): bool {
    return is_string($v) && preg_match('/^\d{4}$/', $v) === 1;
}

function pin_atender(string $accion, array $c, string $ip): array {
    db()->query("SELECT GET_LOCK('banapov_pin', 10)");
    try {
        $espera = pin_espera($ip);
        if ($espera) return ['ok' => false, 'espera' => $espera, 'error' => "Demasiados intentos. Espera $espera segundos."];
        $filas = pin_filas();
        $usuario = $c['usuario'] ?? null;
        if ($accion === 'entrar') {
            $dueno = pin_valido($c['pin'] ?? null) ? pin_dueno($c['pin'], $filas) : null;
            if ($dueno === null) { pin_fallo($ip); return ['ok' => false, 'error' => 'PIN incorrecto.']; }
            db()->prepare("DELETE FROM acceso_pin_fallo WHERE ip = ?")->execute([$ip]);
            return ['ok' => true, 'usuario' => $dueno];
        }
        if (!is_int($usuario) || $usuario < 1 || $usuario > 99) return ['ok' => false, 'error' => 'Usuario no válido.'];
        if ($accion === 'crear') {
            foreach ($filas as [$u]) if ($u === $usuario) return ['ok' => false, 'error' => 'Este usuario ya tiene PIN. Pide que lo restablezcan.'];
            if (!pin_valido($c['pin'] ?? null)) return ['ok' => false, 'error' => 'El PIN debe tener 4 dígitos.'];
            if (pin_dueno($c['pin'], $filas) !== null) { pin_fallo($ip); return ['ok' => false, 'error' => 'Ese PIN no está disponible. Elige otro.']; }
            pin_guardar($usuario, $c['pin']);
            return ['ok' => true, 'usuario' => $usuario];
        }
        if ($accion === 'cambiar') {
            $propios = array_values(array_filter($filas, fn($f) => $f[0] === $usuario));
            if (!pin_valido($c['actual'] ?? null) || pin_dueno($c['actual'], $propios) === null) {
                pin_fallo($ip);
                return ['ok' => false, 'error' => 'El PIN actual no es correcto.'];
            }
            if (!pin_valido($c['pin'] ?? null)) return ['ok' => false, 'error' => 'El PIN debe tener 4 dígitos.'];
            if (pin_dueno($c['pin'], array_values(array_filter($filas, fn($f) => $f[0] !== $usuario))) !== null)
                return ['ok' => false, 'error' => 'Ese PIN no está disponible. Elige otro.'];
            pin_guardar($usuario, $c['pin']);
            return ['ok' => true];
        }
        if ($accion === 'restablecer') {
            $autoriza = pin_valido($c['autoriza'] ?? null) ? pin_dueno($c['autoriza'], $filas) : null;
            if (!in_array($autoriza, pin_autorizan_restablecer(), true)) { pin_fallo($ip); return ['ok' => false, 'error' => 'Tu PIN no autoriza restablecer.']; }
            db()->prepare("DELETE FROM acceso_pin WHERE usuario_id = ?")->execute([$usuario]);
            return ['ok' => true];
        }
        return ['ok' => false, 'error' => 'Acción no válida.'];
    } finally {
        db()->query("SELECT RELEASE_LOCK('banapov_pin')");
    }
}

// ---------------------------------------------------------------------
$ruta = trim($_GET['r'] ?? '', '/');
$metodo = $_SERVER['REQUEST_METHOD'];
try {
    if ($ruta === 'sync' && $metodo === 'GET') {
        responder(sync_traer((int)($_GET['desde'] ?? 0), mb_substr((string)($_GET['disp'] ?? ''), 0, 40)));
    }
    if ($ruta === 'sync' && $metodo === 'POST') {
        $c = cuerpo_json();
        $n = sync_guardar(mb_substr((string)($c['disp'] ?? ''), 0, 40), is_array($c['cambios'] ?? null) ? $c['cambios'] : []);
        responder(['ok' => true, 'guardados' => $n]);
    }
    if ($ruta === 'pin/estado' && $metodo === 'GET') {
        responder(['ok' => true, 'usuarios' => array_map(fn($f) => $f[0], pin_filas())]);
    }
    if (str_starts_with($ruta, 'pin/') && $metodo === 'POST') {
        responder(pin_atender(substr($ruta, 4), cuerpo_json(), $_SERVER['REMOTE_ADDR'] ?? ''));
    }
    if ($ruta === 'estado') {
        $n = (int)db()->query("SELECT COUNT(*) FROM sync_estado WHERE dato IS NOT NULL")->fetchColumn();
        responder(['conectada' => true, 'documentos' => $n]);
    }
    responder(['ok' => false, 'error' => 'No encontrado.'], 404);
} catch (Throwable $e) {
    error_log('Banapov API: ' . $e->getMessage());
    responder(['ok' => false, 'error' => 'Error del servidor.'], 503);
}
