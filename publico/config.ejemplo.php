<?php
// Copia este archivo como config.php (en la misma carpeta del hosting) y completa los datos.
// config.php lleva claves: no se sube a GitHub.
return [
    // Base de datos creada en cPanel > Bases de datos MySQL (cPanel antepone tu usuario: cuenta_banapov)
    'db' => [
        'host'    => 'localhost',
        'nombre'  => 'cuenta_banapov',
        'usuario' => 'cuenta_banapov',
        'clave'   => 'clave del usuario de la base',
    ],
    'zona_horaria' => 'America/Guayaquil',
    // Primer día de uso (AAAA-MM-DD). Vacío: la fecha del primer registro guardado.
    'fecha_inicio' => '',

    // Correos de hallazgos (los envía correos.php con una tarea programada de cPanel).
    // Puede ser una cuenta de correo del mismo hosting (cPanel > Cuentas de correo).
    'smtp' => [
        'host'      => 'mail.tudominio.com',
        'puerto'    => 465,          // 465 (SSL) o 587 (STARTTLS)
        'usuario'   => 'bpm@tudominio.com',
        'clave'     => 'clave de esa cuenta',
        'remitente' => 'Sistema BPM Banapov <bpm@tudominio.com>',
    ],
    'destinatarios' => [
        'Pedro Nogales'      => '',
        'Juan Chávez'        => '',
        'Andres Sanchez'     => '',
        'Asesor BPM externo' => '',
        'Geovani Poveda'     => '',
    ],
];
