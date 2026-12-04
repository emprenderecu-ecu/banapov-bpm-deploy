<?php
// Funciones compartidas del Sistema BPM Banapov en hosting (cPanel/PHP).
// Equivale a herramientas/servidor_web.py: misma base de datos y mismas respuestas para la tablet.

// Producción: los errores van al registro del hosting (error_log), nunca a la pantalla.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['ok' => false, 'error' => 'Falta config.php (copia config.ejemplo.php y complétalo).']));
}
$CONFIG = require __DIR__ . '/config.php';
ini_set('serialize_precision', '-1');   // 9.9 sigue siendo 9.9 al volver a JSON
date_default_timezone_set($CONFIG['zona_horaria'] ?? 'America/Guayaquil');

function db(): PDO {
    static $pdo = null;
    global $CONFIG;
    if ($pdo === null) {
        $d = $CONFIG['db'];
        $pdo = new PDO("mysql:host={$d['host']};dbname={$d['nombre']};charset=utf8mb4", $d['usuario'], $d['clave'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        preparar_tablas($pdo);
    }
    return $pdo;
}

// Las tablas se crean solas la primera vez: en cPanel solo hay que crear la base y su usuario.
// dato se guarda como texto JSON (LONGTEXT) para funcionar igual en MySQL y en MariaDB.
function preparar_tablas(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS sync_estado (
        id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        coleccion    VARCHAR(60)  NOT NULL,
        clave        VARCHAR(120) NOT NULL,
        dato         LONGTEXT NULL,
        dispositivo  VARCHAR(40)  NOT NULL,
        actualizado  DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        UNIQUE KEY uq_sync (coleccion, clave)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS registro_folio (
        folio   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        clave   VARCHAR(120) NOT NULL,
        creado  DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        UNIQUE KEY uq_folio_clave (clave)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS acceso_pin (
        usuario_id   INT UNSIGNED NOT NULL PRIMARY KEY,
        sal          CHAR(32) NOT NULL,
        hash         CHAR(64) NOT NULL,
        actualizado  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Intentos fallidos de PIN por IP (en Python se guardaban en memoria; PHP no mantiene memoria entre pedidos).
    $pdo->exec("CREATE TABLE IF NOT EXISTS acceso_pin_fallo (
        ip      VARCHAR(45) NOT NULL PRIMARY KEY,
        fallos  INT NOT NULL DEFAULT 0,
        hasta   INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// ---------------------------------------------------------------------
// Sincronización: cada registro es un documento JSON por (colección, clave).
// ---------------------------------------------------------------------
function sync_traer(int $desde, string $disp): array {
    $pdo = db();
    $cursor = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM sync_estado")->fetchColumn();
    if ($desde > 0) {
        $st = $pdo->prepare("SELECT id, coleccion, clave, dato FROM sync_estado WHERE id > ? AND id <= ? AND dispositivo <> ? ORDER BY id");
        $st->execute([$desde, $cursor, $disp]);
    } else {
        $st = $pdo->prepare("SELECT id, coleccion, clave, dato FROM sync_estado WHERE id <= ? ORDER BY id");
        $st->execute([$cursor]);
    }
    $cambios = [];
    foreach ($st as $f) {
        $cambios[] = ['seq' => (int)$f['id'], 'col' => $f['coleccion'], 'clave' => $f['clave'],
                      'dato' => $f['dato'] === null ? null : json_decode($f['dato'])];
    }
    return ['cursor' => $cursor, 'cambios' => $cambios];
}

// Registros elaborados; no los avisos, concesiones ni la tarea "por recibir" de una transferencia.
function es_numerable($d): bool {
    return $d instanceof stdClass && !in_array($d->accion ?? null, ['aviso', 'concesion'], true) && empty($d->transfNro);
}

// El dato llega como texto JSON y se guarda tal cual; solo se decodifica (como objeto, para no
// convertir {} en []) el de los registros de la bandeja que reciben N° de registro.
function sync_guardar(string $disp, array $cambios): int {
    $pdo = db();
    $docs = [];
    foreach ($cambios as $c) {
        $dato = $c['dato'] ?? null;
        $docs[] = ['col' => mb_substr((string)$c['col'], 0, 60), 'clave' => mb_substr((string)$c['clave'], 0, 120),
                   'texto' => $dato === null ? null : (string)$dato, 'disp' => $disp];
    }
    if (!$docs) return 0;
    $pdo->query("SELECT GET_LOCK('banapov_folio', 10)");
    try {
        $numerar = [];
        foreach ($docs as $i => $d) {
            if ($d['col'] !== 'bandeja' || $d['texto'] === null) continue;
            $obj = json_decode($d['texto']);
            if (es_numerable($obj)) $numerar[$i] = $obj;
        }
        if ($numerar) {
            $claves = array_map(fn($i) => $docs[$i]['clave'], array_keys($numerar));
            $pdo->prepare("INSERT IGNORE INTO registro_folio (clave) VALUES " . implode(',', array_fill(0, count($claves), '(?)')))->execute($claves);
            $st = $pdo->prepare("SELECT clave, folio FROM registro_folio WHERE clave IN (" . implode(',', array_fill(0, count($claves), '?')) . ")");
            $st->execute($claves);
            $folios = [];
            foreach ($st as $f) $folios[$f['clave']] = (int)$f['folio'];
            foreach ($numerar as $i => $obj) {
                $f = $folios[$docs[$i]['clave']] ?? null;
                if ($f && ($obj->folio ?? null) !== $f) {
                    $obj->folio = $f;
                    $docs[$i]['texto'] = json_encode($obj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $docs[$i]['disp'] = 'servidor';   // vuelve también a la tablet que lo envió, para que vea su número
                }
            }
        }
        $st = $pdo->prepare("REPLACE INTO sync_estado (coleccion, clave, dato, dispositivo) VALUES (?, ?, ?, ?)");
        $pdo->beginTransaction();
        foreach ($docs as $d) $st->execute([$d['col'], $d['clave'], $d['texto'], $d['disp']]);
        $pdo->commit();
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('banapov_folio')");
    }
    return count($docs);
}
