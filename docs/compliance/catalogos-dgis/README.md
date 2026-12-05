# Catálogos oficiales DGIS para SINBA GIIS-B002

Evidencia de la fuente de las claves que el exportador B002 emite en **ESTADOCONYUGAL (var 17)**,
**ENTIDADRESIDENCIA (var 26)** y **MUNICIPIORESIDENCIA (var 27)**.

- **Por qué de aquí:** la guía `GIIS-B002-05-09` (v5.9, 01-jun-2026), pág. 59 «Ligas Web», remite a
  `https://gobi.salud.gob.mx/`, sección «Catálogos». Las ligas viejas de `www.dgis.salud.gob.mx/contenidos/...`
  dan 404.
- **Descarga:** 2026-11-11 06:49 UTC, con `curl -L` (HTTP 200, `Content-Type`
  `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`). Los archivos se guardan tal cual,
  sin abrirlos ni volverlos a guardar.

| Archivo | URL exacta | Bytes | sha256 | Filas de datos | Columnas |
|---|---|---:|---|---:|---|
| `ESTADO_CONYUGAL_2021.xlsx` | https://gobi.salud.gob.mx/gobi/catalogos/catalogosmaestros/ESTADO_CONYUGAL_2021.xlsx?v=2.1.1 | 10002 | `2ed6f090bdad9e8e3889715399c03d9cf1d91313d3a205a1c6fe863c3c06abdd` | 9 | `CATALOG_KEY`, `ESTADO_CONYUGAL` |
| `ENTIDAD_FEDERATIVA_201602.xlsx` | https://gobi.salud.gob.mx/gobi/catalogos/catalogosmaestros/ENTIDAD_FEDERATIVA_201602.xlsx?v=2.1.2 | 9838 | `3d2864a9fafaa5c7f2cc9b382eb5d8b3db5276d000d2e488a3af1efb25b60b35` | 35 | `CATALOG_KEY`, `ENTIDAD_FEDERATIVA`, `ABREVIATURA` |
| `MUNICIPIOS_202606.xlsx` | https://gobi.salud.gob.mx/gobi/catalogos/catalogosmaestros/MUNICIPIOS_202606.xlsx?v=2026.07.22 | 103855 | `1e3df4dd7e5d98d777f14df8f58b167bff0cd7a1014a4e14745691988a76535c` | 2478 | `EFE_KEY`, `CATALOG_KEY`, `MUNICIPIO`, `CVEGEO` |

Contenido de los dos catálogos chicos (para leerlo sin abrir el xlsx):

- **ESTADO_CONYUGAL:** 0 NO ESPECIFICADO · 1 SOLTERO(A) · 2 VIUDO(A) · 3 DIVORCIADO(A) · 4 UNION LIBRE ·
  5 CASADO(A) · 6 SEPARADO(A) · 8 NO APLICA · 9 SE IGNORA.
- **ENTIDAD_FEDERATIVA:** 00 NO ESPECIFICADO · 01–32 las entidades (08 CHIHUAHUA, 09 CIUDAD DE MÉXICO,
  15 MÉXICO, …) · 88 NO APLICA · 99 SE IGNORA.
- **MUNICIPIOS:** 2478 municipios de las 32 entidades; `CATALOG_KEY` de 3 dígitos dentro de cada `EFE_KEY`
  y `CVEGEO` = `EFE_KEY` + `CATALOG_KEY`. No trae renglones centinela: el 998 SE IGNORA y el 999 NO
  ESPECIFICADO salen de la guía (ID 27). Dos nombres se repiten dentro de una entidad (Oaxaca: SAN JUAN
  MIXTEPEC 208/209 y SAN PEDRO MIXTEPEC 318/319); el exportador los trata como ambiguos.

## Cómo se usa

1. `php artisan sinba:catalogos-dgis` comprueba el sha256 de cada xlsx contra
   `SinbaDgisCatalogs::SOURCES`, los lee con `SinbaXlsxReader` (ZipArchive + XMLReader de PHP, sin dependencias)
   y escribe `resources/data/sinba/catalogos_dgis.php`. `--check` solo compara.
2. El exportador (`SinbaB002Exporter::civilStatusCode` y `residenceCodes`) carga ese archivo.
3. `tests/Unit/SinbaDgisCatalogsTest.php` reconstruye el dato desde estos xlsx y exige que sea idéntico
   al generado, que los sha256 y tamaños coincidan y que los conteos de filas sean los de esta tabla.

## Si la DGIS publica una versión nueva

Descargar a una carpeta aparte, revisar el contenido, reemplazar el archivo aquí, actualizar esta tabla y
`SinbaDgisCatalogs::SOURCES` (nombre, URL, bytes, sha256, filas), correr `php artisan sinba:catalogos-dgis`
y la suite. Nunca editar a mano el archivo generado.
