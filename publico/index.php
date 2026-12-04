<?php
// Página principal: la aplicación (app.html) con la cabecera HTML, igual que servidor_web.py.
require __DIR__ . '/comun.php';
// Primer día de uso: config.php (fecha_inicio) o la fecha del primer registro guardado; si aún no hay, hoy.
$inicio = $CONFIG['fecha_inicio'] ?? '';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $inicio)) {
    try { $inicio = db()->query("SELECT DATE(MIN(actualizado)) FROM sync_estado")->fetchColumn() ?: date('Y-m-d'); }
    catch (Throwable $e) { $inicio = date('Y-m-d'); }
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>Sistema BPM Banapov</title>
<style>body{margin:0}[hidden]{display:none!important}img{max-width:100%}</style>
</head>
<body>
<script>window.BANAPOV_LIMPIO = true; window.BANAPOV_INICIO = '<?= $inicio ?>';   // empieza limpio: sin los datos de ejemplo</script>
<?php readfile(__DIR__ . '/app.html'); ?>

</body>
</html>
