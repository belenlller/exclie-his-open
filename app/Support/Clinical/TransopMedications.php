<?php

namespace App\Support\Clinical;

use App\Models\NursingRecord;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Renglones de «Medicamentos y soluciones administrados» del Registro Trans-operatorio (p. 14).
 *
 * Recorrido de pruebas del 30-nov-2026: enfermería capturó los medicamentos del quirófano en el
 * MAR de la hoja de enfermería (`nursing_records.meds_administered`: farmaco, dosis, via, hora
 * libre «9:00»), no en la tabla del trans-operatorio (`intraop.medications`), y la hoja impresa
 * salía sin ellos. Aquí se juntan los dos orígenes del mismo procedimiento:
 *   - los del registro trans-operatorio tal como se capturaron;
 *   - los del MAR de cada hoja, con la fecha de la hoja y su hora si la trae, y como «quien
 *     administra» la enfermera que registró la hoja.
 * Un renglón del MAR que repite uno del trans-operatorio (mismo fármaco, dosis, vía y, si los dos
 * la tienen, misma hora) no se repite. Todo sale en orden cronológico; lo que no tiene hora va al
 * final de su día.
 */
final class TransopMedications
{
    /**
     * @param  array<int,array<string,mixed>>  $intraop  `intraop.medications` del registro
     * @param  iterable<NursingRecord>  $sheets  hojas de enfermería del procedimiento
     * @return array<int,array{at:?string, fecha:?string, medicamento:string, dosis:string, via:string, administra:string, origen:string}>
     */
    public static function merge(array $intraop, iterable $sheets): array
    {
        $rows = collect($intraop)
            ->filter(fn ($m) => is_array($m) && trim((string) ($m['medicamento'] ?? '')) !== '')
            ->map(function ($m) {
                $at = self::parse($m['at'] ?? null);

                return [
                    'at' => $at?->format('d/m H:i'), 'fecha' => $at?->format('d/m'), 'sort' => $at?->format('Y-m-d H:i') ?? '9999',
                    'medicamento' => trim((string) $m['medicamento']), 'dosis' => trim((string) ($m['dosis'] ?? '')),
                    'via' => trim((string) ($m['via'] ?? '')), 'administra' => trim((string) ($m['administra'] ?? '')),
                    'origen' => 'transoperatorio', 'hhmm' => $at?->format('H:i'),
                ];
            })->values();

        $capturados = $rows->values();   // solo contra estos se descartan repetidos

        foreach ($sheets as $sheet) {
            foreach (is_array($sheet->meds_administered) ? $sheet->meds_administered : [] as $m) {
                $nombre = is_array($m) ? trim((string) ($m['farmaco'] ?? '')) : '';
                if ($nombre === '') {
                    continue;
                }
                $dia = Carbon::parse($sheet->created_at);
                $hhmm = self::hour((string) ($m['hora'] ?? ''));
                $row = [
                    'at' => $hhmm ? $dia->format('d/m').' '.$hhmm : null, 'fecha' => $dia->format('d/m'),
                    'sort' => $dia->format('Y-m-d').' '.($hhmm ?? '99:99'),
                    'medicamento' => $nombre, 'dosis' => trim((string) ($m['dosis'] ?? '')),
                    'via' => trim((string) ($m['via'] ?? '')), 'administra' => (string) ($sheet->nurse?->name ?? ''),
                    'origen' => 'mar', 'hhmm' => $hhmm,
                ];
                if (self::repeated($row, $capturados)) {
                    continue;
                }
                $rows->push($row);
            }
        }

        return $rows->sortBy('sort')->values()
            ->map(fn ($r) => array_diff_key($r, ['sort' => 1, 'hhmm' => 1]))->all();
    }

    /** ¿Ya está ese medicamento? Mismo fármaco, dosis y vía; la hora solo cuenta si los dos la traen. */
    private static function repeated(array $row, Collection $rows): bool
    {
        return $rows->contains(fn ($r) => self::key($r) === self::key($row)
            && ($r['hhmm'] === null || $row['hhmm'] === null || $r['hhmm'] === $row['hhmm']));
    }

    private static function key(array $r): string
    {
        $n = fn (string $s) => preg_replace('/\s+/u', ' ', mb_strtolower(trim($s)));

        return $n($r['medicamento']).'|'.$n($r['dosis']).'|'.$n($r['via']);
    }

    /** «9:00», «09:00», «9.00», «9h00» o «21:30 hrs» → «09:00»; lo demás, sin hora. */
    private static function hour(string $s): ?string
    {
        if (! preg_match('/^\s*([01]?\d|2[0-3])\s*[:.hH]\s*([0-5]\d)/u', $s, $m)) {
            return null;
        }

        return sprintf('%02d:%s', (int) $m[1], $m[2]);
    }

    private static function parse(mixed $v): ?Carbon
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        try {
            return Carbon::parse($v);
        } catch (\Throwable) {
            return null;
        }
    }
}
