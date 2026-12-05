<?php

namespace App\Domain\Compliance\Sinba;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Lector mínimo de .xlsx (Office Open XML) para los catálogos de la DGIS (corte 3).
 *
 * Solo lo necesario para leer la PRIMERA hoja de un libro sencillo como texto: cadenas compartidas,
 * cadenas en línea y números. Usa `ZipArchive` + `XMLReader` de PHP (extensiones `zip` y `xmlreader`,
 * ya presentes en producción); no agrega dependencias. No evalúa fórmulas ni formatos: los catálogos
 * de la DGIS son tablas planas de texto (claves con ceros a la izquierda guardadas como texto, p. ej.
 * `08`, `019`).
 *
 * Por qué `XMLReader` y no DOM: con PHP 8.5.12 (Homebrew) la primera versión con `DOMDocument` dejaba el
 * heap del intérprete corrupto; reventaba más adelante en la suite completa (`zend_mm_heap corrupted`,
 * SIGSEGV en `Exception::getTraceAsString`) aunque las pruebas de este lector pasaran. El lector
 * secuencial no crea objetos DOM.
 */
final class SinbaXlsxReader
{
    private const NS_MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const NS_PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /**
     * Filas de la primera hoja, en orden. Cada fila es una lista de celdas (texto) indexada desde 0 por
     * columna; las celdas vacías intermedias salen como ''. Las filas totalmente vacías se omiten.
     *
     * @return list<list<string>>
     */
    public static function rows(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("No se pudo abrir el xlsx: {$path}");
        }

        try {
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            $sheetXml = self::entry($zip, self::firstSheetPath($zip));
        } finally {
            $zip->close();
        }

        return self::parseSheet($sheetXml, $sharedXml === false ? [] : self::parseSharedStrings($sharedXml));
    }

    /** @return list<string> */
    private static function parseSharedStrings(string $xml): array
    {
        $r = self::reader($xml);
        $out = [];
        $current = null;
        $inPhonetic = 0;
        while ($r->read()) {
            if ($r->namespaceURI !== self::NS_MAIN) {
                continue;
            }
            if ($r->nodeType === XMLReader::ELEMENT) {
                if ($r->localName === 'si') {
                    $current = '';
                    if ($r->isEmptyElement) {
                        $out[] = '';
                        $current = null;
                    }
                } elseif ($r->localName === 'rPh' && ! $r->isEmptyElement) {
                    $inPhonetic++; // guía fonética: no es parte del valor
                } elseif ($r->localName === 't' && $current !== null && $inPhonetic === 0) {
                    $current .= $r->readString();
                }
            } elseif ($r->nodeType === XMLReader::END_ELEMENT) {
                if ($r->localName === 'rPh') {
                    $inPhonetic--;
                } elseif ($r->localName === 'si' && $current !== null) {
                    $out[] = $current;
                    $current = null;
                }
            }
        }
        $r->close();

        return $out;
    }

    /**
     * @param  list<string>  $shared
     * @return list<list<string>>
     */
    private static function parseSheet(string $xml, array $shared): array
    {
        $r = self::reader($xml);
        $rows = [];
        $cells = null;
        $cell = null; // [col, type, value]
        while ($r->read()) {
            if ($r->namespaceURI !== self::NS_MAIN) {
                continue;
            }
            if ($r->nodeType === XMLReader::ELEMENT) {
                switch ($r->localName) {
                    case 'row':
                        $cells = [];
                        if ($r->isEmptyElement) {
                            $cells = null;
                        }
                        break;
                    case 'c':
                        $col = self::columnIndex((string) $r->getAttribute('r'), count($cells ?? []));
                        $cell = [$col, (string) $r->getAttribute('t'), ''];
                        if ($r->isEmptyElement) {
                            $cells[$col] = '';
                            $cell = null;
                        }
                        break;
                    case 'v':
                    case 't': // <is><t> de una cadena en línea
                        if ($cell !== null) {
                            $cell[2] .= $r->readString();
                        }
                        break;
                }
            } elseif ($r->nodeType === XMLReader::END_ELEMENT) {
                if ($r->localName === 'c' && $cell !== null && $cells !== null) {
                    [$col, $type, $raw] = $cell;
                    $cells[$col] = $type === 's' ? trim($shared[(int) $raw] ?? '') : trim($raw);
                    $cell = null;
                } elseif ($r->localName === 'row' && $cells !== null) {
                    if ($cells !== [] && implode('', $cells) !== '') {
                        $line = [];
                        for ($i = 0, $max = max(array_keys($cells)); $i <= $max; $i++) {
                            $line[] = $cells[$i] ?? '';
                        }
                        $rows[] = $line;
                    }
                    $cells = null;
                }
            }
        }
        $r->close();

        return $rows;
    }

    /** Ruta interna de la primera hoja según `workbook.xml` y sus relaciones. */
    private static function firstSheetPath(ZipArchive $zip): string
    {
        $r = self::reader(self::entry($zip, 'xl/workbook.xml'));
        $rid = null;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->namespaceURI === self::NS_MAIN && $r->localName === 'sheet') {
                $rid = $r->getAttributeNs('id', self::NS_REL);
                break;
            }
        }
        $r->close();
        if (! $rid) {
            throw new RuntimeException('El xlsx no tiene hojas.');
        }

        $r = self::reader(self::entry($zip, 'xl/_rels/workbook.xml.rels'));
        $target = null;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->namespaceURI === self::NS_PKG_REL
                && $r->localName === 'Relationship' && $r->getAttribute('Id') === $rid) {
                $target = ltrim((string) $r->getAttribute('Target'), '/');
                break;
            }
        }
        $r->close();
        if ($target === null) {
            throw new RuntimeException("No se encontró la hoja {$rid} en las relaciones del libro.");
        }

        return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
    }

    private static function entry(ZipArchive $zip, string $name): string
    {
        $xml = $zip->getFromName($name);
        if ($xml === false) {
            throw new RuntimeException("Falta {$name} dentro del xlsx.");
        }

        return $xml;
    }

    private static function reader(string $xml): XMLReader
    {
        $r = new XMLReader;
        // LIBXML_NONET: nunca resolver nada por red. PHP 8 ya no carga entidades externas por omisión.
        if (! $r->XML($xml, 'UTF-8', LIBXML_NONET)) {
            throw new RuntimeException('XML inválido dentro del xlsx.');
        }

        return $r;
    }

    /** `B12` → 1. Sin referencia, la siguiente posición. */
    private static function columnIndex(string $ref, int $fallback): int
    {
        if (! preg_match('/^([A-Z]+)\d*$/', $ref, $m)) {
            return $fallback;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }
}
