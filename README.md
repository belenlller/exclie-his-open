# Exclie HIS

Exclie HIS es un sistema de información hospitalaria para hospitales de corta estancia y centros quirúrgicos:
agenda de quirófano, admisión, expediente clínico del procedimiento, enfermería, inventario y CEYE, cobro, caja,
facturación CFDI y entrega de resultados a la paciente por un portal web. Está hecho con Laravel, Vue e Inertia, y la
interfaz está en español de México. Es de marca blanca: el nombre, el domicilio, el membrete y el logotipo de cada
clínica son datos y configuración, no código.

> **Aviso clínico.** Exclie HIS es una herramienta de apoyo administrativo y documental. No sustituye el juicio del
> personal de salud. Los textos de ejemplo que trae (consentimientos informados, aviso de privacidad, términos,
> liberación de responsabilidad) no sirven tal cual: cada clínica los sustituye por los suyos, revisados por su
> asesor legal y su cuerpo médico. Quien instale el sistema responde de su validación, de su configuración y del
> cumplimiento de la normativa que le aplique (expediente clínico, protección de datos personales, regulación
> sanitaria y fiscal). Este repositorio no afirma ninguna certificación.

## Qué trae

- **Agenda y admisión:** AgendaQX (programación de cirugías por quirófano, con tiempos y equipo quirúrgico), lista de
  trabajo, agendas de consultorio, alta de pacientes con CURP y búsqueda en el padrón, pre-registro desde el portal.
- **Procedimiento:** hoja de ingreso, consentimientos informados versionados, lista de cirugía segura, anestesia
  (pre, trans y recuperación), notas quirúrgicas, de ingreso, preoperatoria, de evolución y de egreso, recetas
  (incluidos controlados), kárdex y registros de enfermería, laboratorios, histopatología, implantes, fotografía
  clínica con antes y después, terapias de rehabilitación y diagnóstico con su PDF. Las notas finalizadas se sellan y
  no se editan: corregir crea una versión nueva.
- **Impresos:** cada hoja sale sobre el membrete de la clínica con folio y QR de verificación.
- **Inventario y CEYE:** catálogo de insumos y medicamentos, almacenes, lotes y caducidades, entradas, traspasos,
  órdenes de compra, proveedores y convenios, charolas quirúrgicas con su carga de esterilización y caducidad,
  consumo por procedimiento y libro de controlados.
- **Cobro:** cotizaciones, cuenta del procedimiento en paquete o desglosada, punto de venta con IVA calculado en el
  servidor, corte de caja, tarjetas de cliente frecuente y facturación CFDI 4.0 por Facturapi (opcional).
- **Personal:** médicos credencializados con su registro público de solicitudes, personal, checador por PIN y
  bitácoras por área con firma.
- **Portal de la paciente:** resultados por enlace opaco con vencimiento y verificación por fecha de nacimiento.
- **Administración:** perfiles de acceso por puesto con matriz de permisos, reportes, finanzas, documentos legales
  versionados, derechos ARCO, exportación SINBA GIIS-B002 y manuales de uso por puesto.
- **Seguridad:** permisos por rol y por perfil, bitácora de solo agregar que sobrevive al borrado de un paciente,
  sellos de integridad de los documentos clínicos (`php artisan seals:verify`), cabeceras de seguridad y política
  de contenido (CSP).

## Requisitos

- macOS o Linux. Las pruebas de este repositorio se corren en macOS con herramientas nativas (Homebrew).
- PHP 8.4 o posterior (se desarrolla con 8.5) con las extensiones `ctype`, `dom`, `fileinfo`, `gd`, `iconv`,
  `mbstring`, `openssl`, `pdo_sqlite`, `tokenizer`, `xml` y `zip`; `pdo_mysql` para MySQL.
- Composer 2.
- Node.js 20.19 o 22.12 en adelante, y npm.
- SQLite para desarrollo; MySQL 8 para un servidor.
- Opcionales: Python 3 con `pypdf` y `reportlab` (llenar formatos de aseguradoras), Chrome o Chromium (generar el PDF
  de los manuales), Meilisearch (búsqueda), una llave de Gemini (funciones de IA), una cuenta de Facturapi (CFDI) y
  una de Stripe (recarga de créditos de IA con tarjeta).

## Instalación desde cero con datos de demostración

Todo lo que siembra la demostración es ficticio: la «Clínica de Demostración», su domicilio, su RFC (el genérico de
pruebas del SAT), pacientes, personal, médicos, proveedores y precios.

```bash
git clone <url-del-repositorio> exclie-his
cd exclie-his
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed      # esquema y base de demostración
npm ci
npm run build                   # o `npm run dev` mientras se programa
php artisan serve               # http://127.0.0.1:8000
```

La siembra avisa que no encontró los catálogos CIE-10 y CIE-11 y sigue: ver «Catálogos de diagnósticos».

### Cuentas de demostración

`database/seeders/DemoUsersSeeder.php` crea una cuenta por puesto, todas con la contraseña `password`:
`admin@his.test`, `medico@his.test`, `recepcion@his.test`, `admin.caja@his.test`, `enfermeria@his.test`,
`quirofano@his.test`, `almacen@his.test`, `tecnico@his.test` y `captura@his.test`. Antes de cargar datos reales,
borra o cambia estas cuentas; la orden `php artisan his:pasar-a-produccion` (primero sin `--ejecutar`, para ver qué
haría) retira lo que sembró la demostración y declara la base con datos reales.

Los **accesos rápidos** del login (un botón por puesto que entra sin contraseña) vienen cerrados. Solo para una
demostración en un equipo local se encienden con `LOGIN_QUICK_ACCESS=true` en el `.env`; en un servidor alcanzable
dejarían entrar a cualquiera como Administrador, y se cierran solos cuando la base se declara con datos reales.

### Pruebas

```bash
npm run build                                                      # primero: algunas pruebas leen el manifiesto de Vite
php -d opcache.enable_cli=0 -d memory_limit=1G vendor/bin/phpunit --no-progress
node --test tests/js/
```

La suite corre en SQLite en memoria y no toca `database/database.sqlite`. Se apaga opcache en la línea de comandos
porque el JIT de algunas instalaciones de PHP provoca fallas falsas.

`tests/Feature/NoClientTracesTest.php` revisa que no se cuele el nombre de un cliente o de una persona en el
repositorio. Guarda huellas SHA-256, no los nombres; para agregar uno, `php tools/rastros/huella.php completo "Nombre"`.

### Tareas programadas

`php artisan schedule:run` cada minuto (cron o equivalente) corre la verificación nocturna de los sellos de los
documentos clínicos (`seals:verify`) y la caducidad de las charolas esterilizadas (`his:caducar-charolas`).

## Configurar la clínica

- **Nombre, domicilio, teléfono, licencia sanitaria y RFC:** Configuración → Datos de la empresa. Los toman todos
  los impresos, los correos, la pestaña del navegador y el portal (`App\Support\ClinicIdentity`). La identidad
  fiscal (emisor del CFDI) se captura en Config. Facturación.
- **Imágenes de la marca:** variables del `.env`, rutas relativas a `public/` (`config/brand.php`). Sin imágenes, el
  sistema escribe el nombre de la clínica.

| Variable | Qué cambia |
|---|---|
| `APP_NAME` | Título de la pestaña mientras no haya nombre de clínica capturado |
| `BRAND_PRODUCT` | Nombre del producto (por omisión «Exclie HIS») |
| `BRAND_LOGO` | Logotipo para fondo claro (login, portal) |
| `BRAND_LOGO_DARK` | Logotipo en blanco para la franja de color de los impresos |
| `BRAND_SYMBOL` | Símbolo cuadrado: menú lateral, favicon y pie de los impresos |
| `BRAND_PATTERN` | Patrón de fondo del panel de bienvenida del login |
| `BRAND_TAGLINE` | Línea corta bajo el nombre en el menú lateral |
| `DEMO_HIDE_BRANDING` | `true` oculta nombre y logotipo de la clínica (demostraciones) |

- **Textos legales y consentimientos:** Doc. Legales. Cada cambio publica una versión nueva y los documentos ya
  entregados conservan la suya.
- **Formatos de aseguradoras:** el repositorio no trae ninguno (son documentos de terceros). Cada clínica pone en
  `resources/insurance-templates/` (o en la carpeta de `INSURANCE_TEMPLATES_PATH`) el PDF en blanco de cada
  aseguradora como `<CLAVE>.pdf` y su mapa de campos como `<CLAVE>_fields.json`: una lista de campos si el PDF trae
  formulario, o un objeto con la página y la posición de cada campo para escribir encima. Hay dos ejemplos ficticios
  en `tests/Fixtures/insurance-templates/`.
- **Manuales:** `resources/manuales/` trae el texto de un manual por puesto, sin capturas de pantalla. Cada clínica
  agrega las suyas y genera el PDF con `resources/manuales/generar-manual.py` (instrucciones en su `README.md`).

## Catálogos de diagnósticos

- **CIE-11:** no viene en el repositorio. Es de la Organización Mundial de la Salud, con licencia CC BY-ND 3.0 IGO.
  Cada instalación la descarga de la OMS (<https://icd.who.int>, archivo «SimpleTabulation-ICD-11-MMS-es»), la
  convierte a un CSV de dos columnas (código y título, UTF-8) y la deja en `database/data/cie11.csv`, que git ignora;
  después corre `php artisan db:seed --class=MedicalCatalogsSeeder`. El archivo de la OMS es texto separado por
  tabuladores, con encabezados; esta conversión toma las columnas `Code` y `Title`, quita los guiones que marcan el
  nivel en el título y deja fuera las agrupaciones sin código:

  ```bash
  python3 - SimpleTabulation-ICD-11-MMS-es.txt database/data/cie11.csv <<'EOF'
  import csv, re, sys
  with open(sys.argv[1], encoding='utf-8-sig', newline='') as src, \
       open(sys.argv[2], 'w', encoding='utf-8', newline='') as dst:
      out = csv.writer(dst)
      out.writerow(['codigo', 'descripcion'])
      for row in csv.DictReader(src, delimiter='\t'):
          if row['Code'] and row['Title']:
              out.writerow([row['Code'], re.sub(r'^(- )+', '', row['Title']).strip()])
  EOF
  ```

- **CIE-10:** no viene en el repositorio. Cada instalación obtiene su copia de la fuente oficial de su autoridad
  sanitaria o de la OMS/OPS, según su licencia, la deja en `database/data/cie10.csv` (código y descripción, UTF-8) y
  corre el mismo seeder.
- Sin catálogos, el sistema funciona con los diagnósticos que cada médico captura.

## Funciones de inteligencia artificial de apoyo

Son **apoyo, no diagnóstico**: proponen borradores que una persona revisa, corrige y firma. No son un dispositivo
médico ni están certificadas como tal; cada instalación decide si las usa y responde de su uso. Ninguna se activa sin
la llave del proveedor en el `.env` (cada instalación usa la suya) y todas cobran de un monedero de créditos por
instalación que el administrador recarga (Créditos IA). Envían al proveedor los datos que cada función necesita,
incluidos datos de salud: antes de encenderlas, revisa el aviso de privacidad y los términos del proveedor.

| Función | Qué hace |
|---|---|
| Captura por foto de identificación | Lee una identificación y propone los datos del paciente; admisión los confirma |
| Dictado de notas y formularios | Transcribe lo que dicta el médico y lo reparte en los campos del formulario |
| Informe de aseguradora | Propone el llenado del formato de la aseguradora a partir del dictado y del expediente |
| Residente | Resume el historial del paciente para el equipo médico; no diagnostica ni firma |

El código está en `app/Domain/Ai/`. El proveedor por omisión es Gemini; la estructura del dictado puede usar Claude
por Vertex AI o por la API de Anthropic (`config/services.php`).

## Seguridad

- Un servidor debe correr con `APP_ENV=production`, `APP_DEBUG=false` y `LOGIN_QUICK_ACCESS=false`.
- Las llaves y contraseñas van solo en `.env`, que no se versiona.
- Si encuentras una vulnerabilidad, no abras un reporte público: usa el reporte privado de vulnerabilidades del
  repositorio o escribe al titular para coordinar la corrección. No uses datos reales de pacientes en reportes ni
  pruebas.

## Licencia

Copyright (C) 2026 Gustavo Alberto Morales Fierro

Este programa es software libre: puedes redistribuirlo y modificarlo bajo los términos de la Licencia Pública General
Affero de GNU, versión 3, publicada por la Free Software Foundation. El texto completo está en `LICENSE`. Si ofreces
el sistema a usuarios a través de una red, la licencia te obliga a ofrecerles también el código fuente de tu versión.

Para usarlo en condiciones distintas a las de la AGPL-3.0 existe una licencia comercial aparte; pídela al titular.

El código y los datos de terceros que vienen en el repositorio conservan su propia licencia: ver
`THIRD-PARTY-NOTICES.md`. La lista de dependencias está en `sbom/exclie-his.cdx.json`.

---

## English summary

Exclie HIS is a hospital information system for short-stay hospitals and surgical centers, built with Laravel, Vue
and Inertia. It covers operating-room scheduling, admission, the clinical record of each procedure (consents,
anesthesia, surgical and nursing notes, prescriptions, clinical photos), inventory and sterilization, billing with
server-side tax calculation and Mexican e-invoicing (CFDI), and a patient portal with expiring links. It is
white-label: each clinic's name, letterhead and logo are data and configuration. The user interface is in Mexican
Spanish.

**Clinical notice.** Exclie HIS is a support tool. Its sample legal texts and consent templates must be replaced by
each clinic's own, reviewed by its lawyers and medical staff. The optional AI features (ID capture, dictation,
insurer forms, a record-summary assistant) produce drafts that staff review and sign; they are not a diagnosis and
are not a certified medical device. Each installation is responsible for their use.

**Quick start:** `composer install`, `cp .env.example .env`, `php artisan key:generate`,
`touch database/database.sqlite`, `php artisan migrate --seed`, `npm ci`, `npm run build`, `php artisan serve`. All
seeded data is fictitious; demo accounts use the password `password`. ICD-10 and ICD-11 catalogs are not included
(see «Catálogos de diagnósticos»). Run production servers with `APP_ENV=production`, `APP_DEBUG=false` and
`LOGIN_QUICK_ACCESS=false`.

**License.** Licensed under the GNU Affero General Public License, version 3 only (`LICENSE`). A separate commercial
license is available from the copyright holder. Third-party components keep their own licenses
(`THIRD-PARTY-NOTICES.md`).

Copyright (C) 2026 Gustavo Alberto Morales Fierro
