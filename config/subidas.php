<?php

/*
 * TOPES DE LAS SUBIDAS DE DOCUMENTOS (05-nov-2026, el responsable del producto: «no pongas límites pequeños, algunos
 * archivos de registro podrían pesar más de 100 MB»).
 *
 * El tope por archivo era 10 MB porque el balanceador de Cloud Run cortaba a 32 MB. En el
 * servidor nginx y PHP-FPM ya aceptan 1 GB (upload_max_filesize 1024M, post_max_size 1100M). Este
 * tope NUNCA debe pasar de lo que acepte PHP: si lo pasa, el archivo no llega y el aviso es «no
 * llegó ningún archivo» en vez de «pesa más de…».
 *
 * Como el registro de personal y el portal del paciente son públicos (sin sesión del personal),
 * un tope grande necesita cuotas: sin ellas, 90 subidas de 1 GB cada 10 minutos llenarían el
 * volumen que comparten todos los sistemas del servidor. Ver App\Support\Subidas.
 */
return [
    // Tope por archivo, en MB.
    'max_mb' => (int) env('SUBIDAS_MAX_MB', 1024),

    // Lo más que puede juntar una sola solicitud de registro o un solo pre-registro del portal, en MB.
    'mb_por_solicitud' => (int) env('SUBIDAS_MB_POR_SOLICITUD', 4096),

    // Lo más que puede subir una misma IP en una hora por las puertas públicas, en MB.
    'mb_por_ip_hora' => (int) env('SUBIDAS_MB_POR_IP_HORA', 4096),

    // Espacio que debe quedar libre en el disco de adjuntos DESPUÉS de guardar, en GB. Si no
    // queda, se rechaza la subida y se avisa en la bitácora con nivel CRITICAL.
    'min_libre_gb' => (int) env('SUBIDAS_MIN_LIBRE_GB', 50),
];
