<?php

namespace App\Support\Clinical;

/**
 * Registro de Procedimiento Trans-operatorio de enfermería (formato de la clínica p. 14),
 * guardado en `nursing_records.intraop`.
 *
 * Forma:
 *   material_count: {gasas: {inicio, intermedio, final, total, ok}, …}   ← total/ok los pone el servidor
 *   otras_label, instrument_count{tiempo,cuenta,bulldogs}, sterilization_validation,
 *   nota_general (nota de enfermería del quirófano, 13-nov-2026),
 *   medications: [{at, medicamento, dosis, via, administra}],
 *   pathology: {v, especimen, patologo, medico_tratante},
 *   transfer_service, incidents: {v, detail}, adverse_events (texto, legado)
 *
 * Compatibilidad: los registros previos guardaron la cuenta como pre/primera/segunda/final
 * (gasas, compresas, cotonoides). Esas llaves se conservan y los impresos las muestran.
 */
final class NursingIntraop
{
    /** Renglones de la cuenta de materiales y textiles, en el orden del papel. */
    public const MATERIALS = [
        'gasas' => 'Gasas',
        'compresas' => 'Compresas',
        'hoja_bisturi' => 'Hoja de bisturí',
        'agujas' => 'Agujas',
        'tapon_nasal' => 'Tapón nasal',
        'push' => 'Push',
        'suturas' => 'Suturas',
        'otras' => 'Otras',
    ];

    /** Llaves de cuenta que existieron antes (se imprimen si un registro viejo las trae). */
    public const LEGACY_MATERIALS = ['cotonoides' => 'Cotonoides'];

    public static function normalize(array $in): array
    {
        $out = $in;

        $counts = is_array($in['material_count'] ?? null) ? $in['material_count'] : [];
        foreach ($counts as $key => $row) {
            if (! is_array($row)) {
                unset($counts[$key]);
                continue;
            }
            $row = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $row);
            $inicio = self::num($row['inicio'] ?? null);
            $intermedio = self::num($row['intermedio'] ?? null);
            $final = self::num($row['final'] ?? null);
            unset($row['total'], $row['ok']);
            // Como la lleva la clínica (simulacro 13-nov-2026): «Inicio» es lo que hay al empezar;
            // «Intermedio» es la cuenta corrida y, si se agregó material, se escribe como sumatoria
            // (10+10+10); si no se agregó, se deja igual al inicio. Lo esperado al final es el
            // intermedio, o el inicio si el intermedio quedó vacío. Antes se sumaba inicio +
            // intermedio y una cuenta sin cambios (3 / 3 / 3) salía «6 ≠».
            $esperado = $intermedio ?? $inicio;
            if ($esperado !== null) {
                $row['total'] = (string) $esperado;
                // Lo que entró a campo debe salir: el final cuadra contra lo esperado.
                $row['ok'] = $final === null ? null : $final === $esperado;
            }
            $counts[$key] = $row;
        }
        $out['material_count'] = $counts;

        $out['medications'] = collect(is_array($in['medications'] ?? null) ? $in['medications'] : [])
            ->filter(fn ($m) => is_array($m) && trim((string) ($m['medicamento'] ?? '')) !== '')
            ->map(fn ($m) => collect(['at', 'medicamento', 'dosis', 'via', 'administra'])
                ->mapWithKeys(fn ($k) => [$k => is_scalar($m[$k] ?? null) ? trim((string) $m[$k]) : ''])->all())
            ->values()->all();

        if (array_key_exists('nota_general', $in)) {
            $out['nota_general'] = is_scalar($in['nota_general']) ? trim((string) $in['nota_general']) : '';
        }

        foreach (['pathology', 'incidents'] as $k) {
            if (isset($out[$k]) && is_array($out[$k])) {
                $out[$k]['v'] = in_array($out[$k]['v'] ?? '', ['si', 'no'], true) ? $out[$k]['v'] : '';
            }
        }

        return $out;
    }

    /** ¿El registro trae algo del trans-operatorio? (para decidir si se imprime la sección). */
    public static function hasContent(array $intraop): bool
    {
        return NoteSchema::hasContent($intraop);
    }

    /** Un número o una sumatoria de enteros («10+10+10»); cualquier otra cosa no cuenta. */
    public static function num(?string $v): ?int
    {
        $v = preg_replace('/\s+/', '', (string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d+(\+\d+)*$/', $v)) {
            return array_sum(array_map('intval', explode('+', $v)));
        }

        return is_numeric($v) ? (int) $v : null;
    }
}
