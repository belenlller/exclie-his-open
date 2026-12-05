<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Verifica a diario la integridad de la cadena de sellos (document_seals).
// El comando sale con código != 0 ante una ruptura; el scheduler registra el
// fallo. Complementa la corrida en CI. Sin solapes.
Schedule::command('seals:verify')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->onFailure(function (): void {
        logger()->critical('seals:verify detectó una ruptura en la cadena de document_seals (integridad NOM-024).');
    });

// CEYE (18-nov-2026): las charolas cuya esterilización caducó (vapor 30 días, plasma 365) pasan a
// «por esterilizar» y dejan su movimiento en la bitácora. Idempotente; cada hora. La pantalla y la
// cirugía ya las tratan como caducadas aunque el scheduler no haya corrido todavía.
Schedule::command('his:caducar-charolas')
    ->hourly()
    ->withoutOverlapping();
