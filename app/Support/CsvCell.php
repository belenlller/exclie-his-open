<?php

namespace App\Support;

/**
 * Celda de CSV segura para abrirse en Excel, Numbers o LibreOffice (inyección de fórmulas,
 * revisión de seguridad 2026-11-25 y comprobada aquí con
 * `CsvFormulaInjectionTest`).
 *
 * Los CSV de Reportes y del histórico de pacientes llevan texto que tecleó alguien: nombres de
 * paciente (también los del pre-registro público del portal), motivos, teléfonos, correos. Una
 * celda que empieza con `=`, `+`, `-`, `@`, tabulador, retorno o salto de línea la hoja de
 * cálculo la toma como fórmula al abrir el archivo (`=HYPERLINK(...)` manda datos a un tercero
 * con un clic). Se le antepone un apóstrofo para que se lea como texto.
 *
 * Los números se respetan: un importe negativo (`-150.00`) o un entero siguen siendo números.
 */
final class CsvCell
{
    private const DISPARADORES = ['=', '+', '-', '@', "\t", "\r", "\n"];

    public static function safe(mixed $valor): mixed
    {
        if (! is_string($valor) || $valor === '' || is_numeric($valor)) {
            return $valor;
        }

        // También si el disparador viene detrás de espacios o de espacios duros (U+00A0): la hoja
        // los ignora al evaluar. Se compara por bytes y sin `/u`, para que un UTF-8 inválido no
        // haga fallar la expresión y deje pasar la celda tal cual.
        $inicio = preg_replace('/^(?:\x20|\xC2\xA0)+/', '', $valor) ?? $valor;

        if ($inicio !== '' && in_array($inicio[0], self::DISPARADORES, true)) {
            return "'".$valor;
        }

        return $valor;
    }

    /**
     * @param  array<int,mixed>  $fila
     * @return array<int,mixed>
     */
    public static function row(array $fila): array
    {
        return array_map(self::safe(...), $fila);
    }
}
