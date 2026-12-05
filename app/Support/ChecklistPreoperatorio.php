<?php

namespace App\Support;

use App\Models\ClinicalFile;
use App\Models\LabOrder;
use App\Models\Study;

/**
 * CHECKLIST PREOPERATORIO DEL PROCEDIMIENTO (NOM-026), calculado en el servidor (1-dic-2026).
 *
 * Antes lo calculaba cada pantalla por su cuenta (Procedimientos y Lista de Trabajo, con reglas
 * distintas para la valoración preanestésica) y un PDF subido en «Documentos del procedimiento»
 * no contaba para nada. Ahora hay una sola regla y dos vías para lo que admite documento:
 *
 *  · Estudios mínimos (`LabOrder::REQUIRED_PREOP`: BH, QS, tiempos, EGO): cumplidos si un renglón
 *    de una solicitud de estudios del procedimiento tiene el resultado cargado (vía «solicitud»),
 *    o si un documento del procedimiento se subió marcado como ese estudio (vía «documento»).
 *  · Valoración preanestésica: cumplida si el registro de anestesia del procedimiento tiene la
 *    valoración en texto (`pre_assessment`) o el plan anestésico del formato estructurado
 *    (`pre_eval.plan`) (vía «anestesia»), o si un documento del procedimiento se subió marcado
 *    como valoración preanestésica (vía «documento»).
 *  · Consentimiento firmado y ayuno confirmado: sin cambio y sin documento (consentimiento de
 *    procedimiento con firma; ayuno confirmado en AgendaQX).
 *
 * La marca del documento la pone explícitamente quien lo sube (`clinical_files.preop_requirements`);
 * nunca se deduce del título ni del tipo.
 */
final class ChecklistPreoperatorio
{
    public const VALORACION = 'valoracion_preanestesica';

    /** Requisitos que admiten documento, con su etiqueta: lo que ofrece el selector al subir. */
    public static function requisitosConDocumento(): array
    {
        $requisitos = [];
        foreach (LabOrder::REQUIRED_PREOP as $clave) {
            $requisitos[$clave] = LabOrder::TESTS[$clave]['name'] ?? $clave;
        }
        $requisitos[self::VALORACION] = 'Valoración preanestésica';

        return $requisitos;
    }

    /**
     * El checklist de un procedimiento. Aprovecha las relaciones que la pantalla ya cargó.
     *
     * @return list<array{key: string, label: string, ok: bool, via: ?string, documento: ?array{id: int, title: string}}>
     */
    public static function de(Study $study): array
    {
        $study->loadMissing(['labOrders.items', 'consentForms', 'anesthesiaRecord', 'surgery', 'clinicalFiles']);

        $cargados = $study->labOrders
            ->flatMap(fn ($o) => $o->items->where('status', 'cargado')->pluck('test_key'))
            ->unique();
        // El documento más reciente marcado con ese requisito (solo los de ESTE procedimiento).
        $documento = function (string $clave) use ($study): ?array {
            $f = $study->clinicalFiles
                ->sortByDesc('id')
                ->first(fn (ClinicalFile $f) => (int) $f->study_id === (int) $study->id
                    && in_array($clave, (array) $f->preop_requirements, true));

            return $f ? ['id' => (int) $f->id, 'title' => (string) $f->title] : null;
        };
        $renglon = fn (string $clave, string $etiqueta, ?string $via, ?array $doc = null) => [
            'key' => $clave, 'label' => $etiqueta, 'ok' => $via !== null, 'via' => $via, 'documento' => $doc,
        ];

        $lista = [];
        foreach (self::requisitosConDocumento() as $clave => $etiqueta) {
            if ($clave === self::VALORACION) {
                continue; // va después del consentimiento, como siempre se ha mostrado
            }
            $doc = $cargados->contains($clave) ? null : $documento($clave);
            $lista[] = $renglon($clave, $etiqueta, $cargados->contains($clave) ? 'solicitud' : ($doc ? 'documento' : null), $doc);
        }

        $lista[] = $renglon('consentimiento', 'Consentimiento firmado',
            $study->consentForms->contains(fn ($c) => $c->type === 'procedimiento' && $c->signed_at) ? 'registro' : null);

        $anestesia = $study->anesthesiaRecord;
        $preEval = is_array($anestesia?->pre_eval) ? $anestesia->pre_eval : [];
        $porAnestesia = $anestesia
            && (trim((string) $anestesia->pre_assessment) !== '' || trim((string) ($preEval['plan'] ?? '')) !== '');
        $doc = $porAnestesia ? null : $documento(self::VALORACION);
        $lista[] = $renglon(self::VALORACION, 'Valoración preanestésica', $porAnestesia ? 'anestesia' : ($doc ? 'documento' : null), $doc);

        $lista[] = $renglon('ayuno', 'Ayuno confirmado', $study->surgery?->fasting_confirmed ? 'registro' : null);

        return $lista;
    }
}
