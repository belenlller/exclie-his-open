<?php

/*
|--------------------------------------------------------------------------
| Content-Security-Policy
|--------------------------------------------------------------------------
|
| `mode`:
|   - `report`  (por omisión) → cabecera `Content-Security-Policy-Report-Only`: el navegador
|               NO bloquea nada; solo avisa a `report_path` lo que bloquearía. Así se mide en
|               producción sin romper Inertia/Vite ni los impresos.
|   - `enforce` → cabecera `Content-Security-Policy`: bloquea. Se enciende cuando la bitácora
|               `storage/logs/csp-*.log` lleve días sin avisos legítimos.
|   - `off`     → sin cabecera.
| Se cambia con `CSP_MODE` en `.env` + `php artisan config:cache`; no requiere build.
|
*/

return [

    'mode' => env('CSP_MODE', 'report'),

    'report_path' => '/csp-report',

    // Un aviso legítimo pesa < 2 KB; lo que pase de aquí se descarta sin leerlo.
    'max_report_bytes' => 16384,

];
