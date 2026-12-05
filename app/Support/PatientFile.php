<?php

namespace App\Support;

use App\Models\Setting;

/**
 * «IMPRIMIR FICHA»: el juego de impresos que se le da a firmar al paciente, de una sola vez.
 *
 * Pedido del 21-oct-2026: la clínica elige del catálogo de impresos cuáles forman la ficha y
 * en qué orden; el botón de Procedimientos los imprime juntos. **La selección es de la clínica,
 * no nuestra**: mientras no la definan, la lista está vacía y el botón sale deshabilitado.
 *
 * Cada impreso sale por SU ruta de siempre (`proc.print.*`), así que conserva su guardia de
 * pestaña, su asiento en audit_log y su folio de verificación: la ficha no abre un camino nuevo
 * a la PHI, sólo junta lo que el usuario ya podía imprimir uno por uno.
 */
final class PatientFile
{
    public const SETTING = 'ficha_paciente_impresos';

    /**
     * Impresos del procedimiento que pueden formar parte de la ficha: slug de `proc.print.*`
     * => etiqueta. Mismas etiquetas que el menú Imprimir (`PRINT_DOCS` en Interpretations.vue),
     * más los que ese menú no lista (consentimientos y los dos documentos legales sin menú).
     */
    public const CATALOG = [
        'ficha-identificacion' => 'Ficha de identificación',
        'solicitud' => 'Hoja de datos del procedimiento',
        'hoja-ingreso' => 'Hoja de ingreso (admisión)',
        'legal/privacy_notice' => 'Aviso de Privacidad (LFPDPPP)',
        'legal/patient_rights' => 'Carta de Derechos de los Pacientes',
        'legal/terms_conditions' => 'Términos y condiciones',
        'legal/liability_release' => 'Carta de deslinde de responsabilidad',
        'consentimiento' => 'Consentimientos informados',
        'historia-clinica' => 'Historia clínica',
        'notas-clinicas?type=ingreso' => 'Nota de ingreso',
        'notas-clinicas?type=pre_operatoria' => 'Nota preoperatoria',
        'nota-quirurgica' => 'Nota quirúrgica',
        'notas-clinicas?type=post_operatoria' => 'Nota postoperatoria',
        'valoracion-preanestesica' => 'Valoración pre-anestésica',
        'anestesia' => 'Hoja de anestesia (trans-operatoria)',
        'notas-clinicas?type=evolucion' => 'Notas de evolución',
        'indicaciones' => 'Hoja de indicaciones (uso en piso)',
        'notas-clinicas?type=interconsulta' => 'Nota de interconsulta',
        'nota-egreso' => 'Nota de egreso / alta',
        'notas-clinicas?type=referencia_traslado' => 'Referencia / traslado',
        'cirugia-segura' => 'Cirugía segura (checklist)',
        'kardex' => 'Kárdex de enfermería',
        'enfermeria' => 'Notas de enfermería',
        'registro-enfermeria' => 'Registro clínico de enfermería (gráfica)',
        'registro-transoperatorio' => 'Registro trans-operatorio',
        'corta-estancia' => 'Enfermería en corta estancia + time-out',
        'valoracion-enfermeria' => 'Valoración de enfermería (necesidades)',
        'enfermeria-quirurgica' => 'Enfermería — proceso quirúrgico',
        'ucpa' => 'Recuperación posanestésica (UCPA)',
        'receta' => 'Receta médica e indicaciones al alta (para casa)',
        'receta-controlada' => 'Receta de medicamento controlado',
        'laboratorios' => 'Laboratorios y preoperatorios',
        'insumos' => 'Insumos consumidos',
        'cargos-por-area' => 'Cargos por área / fuera de paquete',
        'material-esteril' => 'Comprobación de material estéril',
        'indicadores-esterilizacion' => 'Registro de indicadores de esterilización',
        'terapias' => 'Hoja de terapias de rehabilitación',
        'fotografias' => 'Fotografías clínicas',
        'implantes' => 'Implantes / trazabilidad',
        'tarjeta-implante' => 'Tarjeta de implante (paciente)',
        'archivos' => 'Índice del expediente (archivos)',
    ];

    /** Slugs elegidos por la clínica, en su orden; descarta lo que ya no exista en el catálogo. */
    public static function selected(): array
    {
        return self::sanitize((array) Setting::get(self::SETTING, []));
    }

    /** Lista válida: sólo slugs del catálogo, sin repetidos, en el orden recibido. */
    public static function sanitize(array $slugs): array
    {
        return array_values(array_unique(array_filter(
            array_map('strval', $slugs),
            fn (string $s) => array_key_exists($s, self::CATALOG),
        )));
    }

    /** Para la pantalla: [{slug, label}] en el orden del catálogo. */
    public static function catalogForScreen(): array
    {
        return collect(self::CATALOG)->map(fn ($label, $slug) => ['slug' => $slug, 'label' => $label])->values()->all();
    }

    /** Los impresos de la ficha de un procedimiento: [{slug, label, url}] en el orden elegido. */
    public static function documentsFor(int $studyId): array
    {
        return collect(self::selected())->map(fn (string $slug) => [
            'slug' => $slug,
            'label' => self::CATALOG[$slug],
            'url' => url("/studies/{$studyId}/print/{$slug}"),
        ])->all();
    }
}
