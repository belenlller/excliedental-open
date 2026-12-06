# Exclie Dental

Exclie Dental es un sistema de consultas para dentistas y clínicas dentales: agenda y recepción, expediente clínico,
odontograma interactivo, plan de tratamiento por pieza con presupuesto, consentimientos, cobro y caja, facturación
electrónica (CFDI 4.0), impresos con folio verificable y entrega de resultados al paciente por un portal web. Está
hecho con Laravel, Vue e Inertia, y la interfaz está en español de México. Es de marca blanca: el nombre, los
logotipos y el membrete de cada clínica son configuración.

> **Aviso clínico.** Exclie Dental es una herramienta de apoyo administrativo y documental. No sustituye el juicio
> del odontólogo ni del médico tratante y no es un dispositivo médico certificado. Los catálogos, precios y textos
> que trae la demostración son ejemplos para probar el sistema: cada clínica carga, revisa y valida los suyos. Quien
> instale el sistema responde de su validación, de su configuración y del cumplimiento de la normativa que le aplique.

## Qué trae

- **Odontograma:** registro de solo agregar por pieza y superficie (corregir es agregar un evento; nada se edita ni
  se borra), estado vigente calculado a partir del registro, notaciones FDI, Universal y Palmer sobre el mismo dato,
  dentición temporal, permanente y mixta, supernumerarios ligados a su pieza vecina y catálogo propio de condiciones
  y procedimientos.
- **Plan de tratamiento y presupuesto:** procedimientos planificados por pieza y por fase clínica, con precio e IVA
  por servicio tomados del catálogo y calculados en el servidor.
- **Recepción y agenda:** pacientes, alta rápida, lista de trabajo con estados, entrega de resultados y fijado de
  pacientes en seguimiento.
- **Expediente:** alergias, antecedentes, notas clínicas con versiones que se sellan al finalizar, adjuntos, firma
  del paciente por visita y consentimientos.
- **Cobro y facturación:** punto de venta con formas de pago múltiples, descuentos con motivo, folio de nota de venta,
  cotizaciones, estado de cuenta y facturación CFDI 4.0 por medio de un proveedor de timbrado (opcional).
- **Impresos verificables:** las notas, recetas, recibos y reportes llevan un folio de integridad y un código QR que
  cualquiera puede comprobar en `/verificar` sin ver datos del paciente.
- **Portal del paciente:** enlace opaco, personal y con vencimiento para consultar y descargar su resultado.
- **Módulos heredados de la versión hospitalaria:** agenda de quirófano, expediente quirúrgico e inventario
  avanzado, que vienen apagados y se encienden en «Configuración del sistema».
- **Seguridad:** permisos por rol y por pantalla, candados por unidad y por médico asignado en los registros
  clínicos, bitácora de solo agregar y cabeceras de seguridad.
- **Apoyo con IA (opcional):** ver «Funciones de inteligencia artificial».

## Requisitos

- macOS o Linux. Las pruebas de este repositorio se corren en macOS con herramientas nativas (Homebrew).
- PHP 8.4 o posterior con las extensiones `ctype`, `dom`, `fileinfo`, `gd`, `iconv`, `mbstring`, `openssl`,
  `pdo_sqlite`, `tokenizer`, `xml` y `zip`; `pdo_mysql` para MySQL o MariaDB.
- Composer 2.
- Node.js 20.19 o 22.12 en adelante, y npm.
- SQLite para desarrollo; MySQL 8 o MariaDB para un servidor.
- Opcionales: Meilisearch (búsqueda), Python 3 con `pypdf` y `reportlab` (llenado de formatos de aseguradoras),
  `ffmpeg` (dictado), una llave de Gemini y otra de Anthropic (funciones de IA), una cuenta de Stripe (recarga de
  créditos de IA) y una de Facturapi (timbrado).

## Instalación desde cero con datos de demostración

Todo lo que siembra la demostración es ficticio: pacientes, médicos, sucursales, convenios y precios.

```bash
git clone <url-del-repositorio> exclie-dental
cd exclie-dental
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed      # esquema y base de demostración
npm ci
npm run build                   # o `npm run dev` mientras se programa
php artisan serve               # http://127.0.0.1:8000
```

Con PHP 8.5, `composer install` se detiene porque una dependencia de la exportación a Excel
(`phpoffice/phpspreadsheet` 1.30.5) declara compatibilidad hasta PHP 8.4. Mientras sale una versión que la amplíe, se
instala con `composer install --ignore-platform-req=php`; la suite completa pasa así con PHP 8.5.

### Cuentas de demostración

`database/seeders/DatabaseSeeder.php` y `DemoUsersSeeder.php` crean estas cuentas, todas con la contraseña
`password`:

| Perfil | Cuenta |
|---|---|
| Administración | `admin@dental.test`, `direccion@dental.test` |
| Administrativo | `admin.caja@dental.test`, `recep@dental.test` |
| Recepción | `recepcion@dental.test` |
| Médico | `medico@dental.test`, `radiologo@dental.test` |
| Técnico | `tecnico@dental.test` |
| Capturista | `captura@dental.test`, `capturista@dental.test` |

Con `DEMO_QUICK_LOGIN=true` en el `.env`, la pantalla de inicio muestra además un botón de acceso rápido por perfil.
Viene apagado. Antes de cargar datos reales, borra o cambia estas cuentas y deja `DEMO_QUICK_LOGIN=false`.

### Pruebas

```bash
npm run build                                                      # primero: algunas pruebas leen el manifiesto de Vite
php -d opcache.enable_cli=0 -d memory_limit=1G vendor/bin/phpunit --no-progress
```

La suite corre en SQLite en memoria y no toca la base de `database/database.sqlite`. Se apaga opcache en la línea de
comandos porque el JIT de algunas instalaciones de PHP provoca fallas falsas.

`tests/Feature/NoClientTracesTest.php` revisa que no se cuele el nombre de un cliente o de una persona en el
repositorio. Guarda huellas SHA-256, no los nombres; para agregar uno, `php tools/rastros/huella.php completo "Nombre"`.

## Configurar la marca

Ningún nombre de clínica se escribe a mano en el código: las pantallas, los correos, los impresos y los PDF leen
`config/branding.php` (`App\Support\Branding`), que toma sus valores del `.env`.

| Variable | Qué cambia |
|---|---|
| `APP_NAME`, `BRANDING_NAME` | Nombre de la clínica (si no se define `BRANDING_NAME`, se usa `APP_NAME`) |
| `BRANDING_TAGLINE` | Giro bajo el nombre |
| `BRANDING_CONTACT` | Línea de contacto del membrete cuando no hay emisor de facturación activo |
| `BRANDING_LOGO`, `BRANDING_LOGO_INVERSE`, `BRANDING_SYMBOL`, `BRANDING_PATTERN` | Logotipo, logotipo en blanco para el membrete, símbolo (barra lateral, ícono, pie) y patrón del inicio de sesión: rutas dentro de `public/`. Vacías, se muestra solo el nombre |
| `BRANDING_WHATSAPP` | Número para el botón «Agendar por WhatsApp» de las páginas de promoción |
| `BRANDING_EMAIL_HINT` | Ejemplo de correo en el inicio de sesión |
| `DEMO_HIDE_BRANDING` | Oculta logotipos y contacto, para demostraciones |
| `APP_TIMEZONE` | Zona horaria de la clínica (por omisión `America/Chihuahua`) |

El nombre y el domicilio fiscal del membrete salen del emisor activo de «Configuración de facturación»; la primera
migración crea uno con el nombre de la marca para editarlo ahí. Los textos legales (aviso de privacidad, términos,
liberación de responsabilidad, carta de derechos) traen un ejemplo y se editan en «Documentos legales». El aviso de
privacidad de ejemplo no sirve tal cual: cada clínica pone el suyo, revisado por su asesor legal y conforme a la ley
vigente.

## Catálogos de diagnósticos

Los catálogos CIE-10 y CIE-11 completos no vienen en el repositorio, por derechos de terceros (ver
`THIRD-PARTY-NOTICES.md`). La base funciona sin ellos: cada médico puede registrar diagnósticos propios y la
demostración siembra un catálogo inicial de 20 códigos para los diagnósticos del procedimiento.

Para cargarlos, cada instalación obtiene el archivo de la fuente oficial, según su licencia (la CIE-11 se descarga de
la OMS en <https://icd.who.int>, archivo «SimpleTabulation-ICD-11-MMS-es»), lo convierte a un CSV de dos columnas,
código y título, en UTF-8, y lo deja en `database/data/cie10.csv` o `database/data/cie11.csv`. Git ignora esos
archivos. `php artisan db:seed --class=MedicalCatalogsSeeder` los carga una vez; sin el archivo, avisa de dónde
obtenerlo y sigue.

## Informes para aseguradoras

La pantalla de informes para aseguradoras llena el formato oficial de una aseguradora con lo que el médico dicta. Los
formatos no vienen en el repositorio: pertenecen a cada aseguradora y cada clínica pone los que use en
`resources/insurance-templates/` (u otra carpeta, con `INSURANCE_TEMPLATES_PATH`). Por cada formato van tres archivos
con la misma clave: `<clave>.pdf` (el formato en blanco), `<clave>_fields.json` (la lista de campos del formulario
PDF, o un mapa de coordenadas para escribir encima de un PDF plano) y, opcional, `<clave>_identity.json` (qué campos
son la identidad del paciente; esos los llena el servidor desde el expediente y nunca se mandan a la IA). En
`tests/Fixtures/insurance-templates/` hay ejemplos ficticios de los tres archivos. Llenar el PDF requiere Python 3 con
`pypdf` y `reportlab`.

## Funciones de inteligencia artificial

Todas son opcionales, de apoyo y requieren revisión humana: no diagnostican, no firman y no sustituyen al
profesional de la salud. No son un dispositivo médico certificado y cada instalación responde de su uso, de informar
a sus pacientes y de recabar los consentimientos que correspondan.

| Función | Qué hace |
|---|---|
| Captura por foto de identificación | Devuelve un borrador de los datos del paciente que recepción revisa y confirma |
| Dictado de notas y formularios | Transcribe el audio del médico y reparte el texto en los campos de la pantalla; el médico revisa antes de guardar |
| Informe para aseguradora | Propone el llenado del formato a partir del dictado; la identidad del paciente la pone el servidor |
| El Residente | Asistente que resume el historial clínico del paciente para el equipo médico; viene apagado y se enciende en «Configuración del sistema» |

Usan Gemini y Claude por sus API (Claude también por Vertex AI). En el dictado, el informe y el Residente no se
envían al proveedor nombre, CURP, teléfono, correo ni domicilio del paciente: solo edad, sexo y datos clínicos. La
captura por foto, por su naturaleza, envía la imagen de la identificación que recepción decide fotografiar. Cada llamada cobra de un monedero de créditos por
instalación que el administrador recarga a mano o con Stripe. Sin llaves, las funciones responden con un error y todo
se captura a mano. Cada instalación usa sus propias llaves, que van solo en su `.env`. El código está en
`app/Domain/Ai/`.

## Seguridad

- Un servidor debe correr con `APP_ENV=production`, `APP_DEBUG=false` y `DEMO_QUICK_LOGIN=false`.
- Las llaves y contraseñas van solo en `.env`, que no se versiona.
- Los archivos de contenedor (`Dockerfile`, `docker/`) se conservan como referencia y los leen algunas pruebas. El
  arranque del contenedor siembra las cuentas de demostración (contraseña `password`), el paciente de demostración y
  el monedero de créditos de IA lleno para demostraciones (`AiWalletDemoSeeder`) solo con `SEED_DEMO_USERS=true`.
  `SEED_CATALOGS=true` siembra solo catálogos y no toca el saldo de IA. Una instalación con datos reales no debe usar
  `SEED_DEMO_USERS` ni `SEED_DEMO`.
- Si encuentras una vulnerabilidad, no abras un reporte público: usa el reporte privado de vulnerabilidades del
  repositorio o escribe al titular para coordinar la corrección. No uses datos reales de pacientes en reportes ni
  pruebas.

## Alcance por unidad

Una instalación puede tener varias unidades (sucursales). Quien tiene el permiso «Ver todas las unidades» trabaja con
todas; los demás, solo con la suya, y un usuario sin unidad asignada no alcanza ninguna. Una acción sobre un registro
de otra unidad, o un alta en otra unidad, responde 403.

- **Se limitan por unidad:** agenda, lista de trabajo y procedimientos (con sus interpretaciones y la reimpresión
  de su recibo), cotizaciones, tablero, finanzas y reportes, equipos y salas del catálogo, e inventario:
  existencias, entradas, traspasos (se saca solo de la unidad propia), almacenes, lotes, órdenes de compra, camas,
  carros rojos y cargas de CEYE (que toman la unidad de su almacén).
- **Son de toda la instalación:** el padrón de pacientes, que no tiene unidad, con el resumen de su historial (fecha,
  unidad, servicios y total de cada procedimiento; abrir uno de otra unidad sí se limita); los catálogos de
  servicios, convenios e insumos; y la facturación. Hay un solo emisor fiscal por instalación y la factura global
  junta cobros de todas las unidades, así que quien tiene permiso de facturar ve y opera las facturas de todas las
  unidades.

## Licencia

Copyright (C) 2026 Gustavo Alberto Morales Fierro

Este programa es software libre: puedes redistribuirlo y modificarlo bajo los términos de la Licencia Pública General
Affero de GNU, versión 3, publicada por la Free Software Foundation. El texto completo está en `LICENSE`. Si ofreces
el sistema a usuarios a través de una red, la licencia te obliga a ofrecerles también el código fuente de tu versión.

Para usarlo en condiciones distintas a las de la AGPL-3.0 existe una licencia comercial aparte; pídela al titular.

El código y los datos de terceros que vienen en el repositorio conservan su propia licencia: ver
`THIRD-PARTY-NOTICES.md`. La lista de dependencias está en `sbom/exclie-dental.cdx.json`.

---

## English summary

Exclie Dental is a practice management system for dentists and dental clinics built with Laravel, Vue and Inertia.
It covers scheduling and intake, clinical records, an append-only interactive odontogram (FDI, Universal and Palmer
notations; primary, permanent and mixed dentition), per-tooth treatment plans with server-side pricing and tax,
consents, point of sale, Mexican e-invoicing (CFDI 4.0), printouts with a verifiable integrity code, and a patient
portal with personal, expiring links. It is white-label: each clinic's name, logos and letterhead are configuration.
The user interface is in Mexican Spanish.

**Clinical notice.** Exclie Dental is a support tool, not a certified medical device. Demo catalogs, prices and legal
texts are examples; each clinic must load and validate its own. The optional AI features (ID photo capture,
dictation, insurance form drafting and a clinical history assistant) only produce drafts that staff must review;
patient names, national IDs and contact data are not sent to the AI provider (the ID photo capture sends the ID
image itself, by design).

**Quick start:** `composer install` (with PHP 8.5 add `--ignore-platform-req=php`), `cp .env.example .env`,
`php artisan key:generate`, `touch database/database.sqlite`, `php artisan migrate --seed`, `npm ci`,
`npm run build`, `php artisan serve`. All seeded data is fictitious; demo accounts use the password `password`. Run
production servers with `APP_ENV=production`, `APP_DEBUG=false` and `DEMO_QUICK_LOGIN=false`. Full ICD-10 and ICD-11
catalogs and insurers' forms are not included; see the Spanish sections above for how to add them.

**License.** Licensed under the GNU Affero General Public License, version 3 only (`LICENSE`). A separate commercial
license is available from the copyright holder. Third-party components keep their own licenses
(`THIRD-PARTY-NOTICES.md`).

Copyright (C) 2026 Gustavo Alberto Morales Fierro
