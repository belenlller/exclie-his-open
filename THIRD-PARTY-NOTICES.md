# Avisos de terceros

Exclie HIS se distribuye bajo la licencia AGPL-3.0 (archivo `LICENSE`). Este repositorio no trae versionados
binarios, fuentes tipográficas, imágenes ni bibliotecas de terceros; sí trae algunos datos y fragmentos que no son del
proyecto, y cada uno conserva su propia licencia o condiciones, que se resumen aquí. Lo que se baja con
`composer install` y `npm ci` no está versionado: su lista completa, con la licencia que declara cada paquete, está en
`sbom/exclie-his.cdx.json` (CycloneDX).

## 1. Datos y catálogos oficiales

### Catálogos de la DGIS (Secretaría de Salud, México)

`docs/compliance/catalogos-dgis/` guarda, sin modificar, tres catálogos maestros que publica la Dirección General de
Información en Salud en <https://gobi.salud.gob.mx/> (estado conyugal, entidades federativas y municipios), con la URL,
el tamaño y la huella SHA-256 de cada uno en su `README.md`. `resources/data/sinba/catalogos_dgis.php` se genera de
ellos con `php artisan sinba:catalogos-dgis`. Son información pública del Gobierno de México; quien los redistribuya o
actualice debe revisar las condiciones vigentes de la fuente.

### Guía SINBA GIIS-B002 (Egresos Hospitalarios)

`app/Domain/Compliance/Sinba/` transcribe, como datos, el orden de las 82 variables, los catálogos enumerados en el
diccionario de la guía GIIS-B002 de la DGIS y su lista de «palabras inválidas» para los campos de especificación. El
repositorio no incluye la guía ni sus anexos; se obtienen de la DGIS.

### Catálogos del SAT

`app/Domain/Billing/SatCatalog.php` trae un subconjunto de los catálogos del CFDI 4.0 que publica el Servicio de
Administración Tributaria (régimen fiscal, uso del CFDI, formas de pago y similares). Los datos de prueba usan el RFC
genérico de pruebas que publica el SAT.

### Clasificación Internacional de Enfermedades (CIE-10 y CIE-11)

Los catálogos **no vienen** en el repositorio (ver README, «Catálogos de diagnósticos»). La CIE-11 es de la
Organización Mundial de la Salud y se distribuye con licencia CC BY-ND 3.0 IGO (<https://icd.who.int>); la CIE-10 la
publican la OMS y, en español, la Organización Panamericana de la Salud. Los datos de demostración y las pruebas usan
unos cuantos códigos y títulos sueltos de ambas clasificaciones como ejemplo.

### Escalas clínicas

El sistema calcula escalas publicadas en la literatura médica (por ejemplo Aldrete, PADSS, Caprini y la clasificación
ASA) a partir de lo que captura el personal. Su uso clínico es responsabilidad de cada instalación.

## 2. Código derivado de proyectos con licencia MIT

- **Esqueleto de Laravel** (`laravel/laravel`, MIT): la estructura base de la aplicación (`artisan`, `bootstrap/`,
  `public/index.php`, buena parte de `config/`) y la vista por omisión `resources/views/welcome.blade.php`, que trae
  incrustada una hoja de estilos compilada de Tailwind CSS v4.0.7 (MIT).
- **Componentes de interfaz** (`resources/js/Components/ui/` y `resources/js/lib/utils.js`): siguen el patrón de
  shadcn-vue (MIT, <https://github.com/unovue/shadcn-vue>), adaptados al sistema de diseño del proyecto.

Texto de la licencia MIT: <https://opensource.org/license/mit>.

## 3. Dependencias que se instalan aparte

Se bajan con Composer y npm y no están versionadas. Algunas tienen licencias que piden algo al redistribuir:

- LGPL: `dompdf/dompdf` (LGPL-2.1-only), `dompdf/php-font-lib` (LGPL-2.1-or-later) y `dompdf/php-svg-lib`
  (LGPL-3.0-or-later), con las que se generan los PDF; y los binarios de `libvips` de `@img/sharp-*`
  (LGPL-3.0-or-later), que usa la cadena de compilación del frontend.
- MPL-2.0: `lightningcss` y sus binarios por plataforma (compilador del frontend).
- OFL-1.1: las fuentes que empaqueta el frontend (`@fontsource/figtree`, `@fontsource/baloo-2`,
  `@fontsource/open-sans`, `@fontsource/geist-sans`, `@fontsource/geist-mono` y `geist`).
- CC-BY-4.0: `caniuse-lite` (datos de compatibilidad de navegadores que usa la compilación).
- `nette/schema` y `nette/utils`, con licencia a elegir entre BSD-3-Clause, GPL-2.0 y GPL-3.0.

La licencia de cada paquete es la que declara su archivo de bloqueo (`composer.lock`, `package-lock.json`).

## 4. Documentos de terceros que no vienen

- **Formatos de aseguradoras:** cada instalación pone los suyos (README, «Configurar la clínica»). Los de
  `tests/Fixtures/insurance-templates/` son ficticios.
- **Logotipos y tipografías de una clínica:** cada instalación configura los suyos (`config/brand.php`).

## 5. Servicios externos opcionales

- **Gemini** (Google) y **Claude** (Anthropic, directo o por Vertex AI): funciones de IA de apoyo, con la llave de
  cada instalación.
- **Facturapi:** timbrado de CFDI con la cuenta y los certificados de cada emisor.
- **Stripe:** recarga de créditos de IA con tarjeta.
- **Google Cloud Storage:** disco opcional para los archivos del expediente.
- **Meilisearch:** motor de búsqueda opcional, instalado aparte.

Usarlos queda sujeto a los términos de cada proveedor, y enviarles datos de pacientes, a la normativa de protección
de datos que aplique a cada instalación.
