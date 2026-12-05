# Avisos de terceros

Exclie Dental se distribuye bajo la licencia AGPL-3.0 (archivo `LICENSE`). Este repositorio no trae versionados
binarios, fuentes tipográficas, logotipos ni bibliotecas de terceros; sí trae algunos datos y fragmentos que no son
del proyecto, y cada uno conserva su propia licencia, que se resume aquí. Lo que se baja con `composer install` y
`npm ci` no está versionado: su lista completa, con la licencia que declara cada paquete, está en
`sbom/exclie-dental.cdx.json` (CycloneDX).

## 1. Datos de catálogos

### CIE-11

`database/seeders/WardSeeder.php` siembra 20 códigos de la Clasificación Internacional de Enfermedades, 11.ª
revisión (CIE-11), cada uno con un título corto en español, como catálogo inicial de diagnósticos del procedimiento.
La CIE-11 es de la Organización Mundial de la Salud (<https://icd.who.int>) y se publica bajo la licencia Creative
Commons Attribution-NoDerivs 3.0 IGO (CC BY-ND 3.0 IGO). Los títulos de este catálogo inicial son abreviados y no
sustituyen a los títulos oficiales.

El catálogo completo no viene en el repositorio. Cada instalación lo obtiene de la OMS y lo carga como se explica en
el README («Catálogos de diagnósticos»).

### CIE-10

El catálogo CIE-10 tampoco viene en el repositorio. La CIE-10 es de la Organización Mundial de la Salud (en español
la publica la Organización Panamericana de la Salud). Quien la cargue debe revisar las condiciones de la edición que
use.

### SAT (CFDI 4.0)

`app/Domain/Billing/SatCatalog.php` trae un subconjunto de los catálogos públicos del Servicio de Administración
Tributaria de México para la factura electrónica (régimen fiscal, uso del CFDI y motivos de cancelación).

### Notaciones dentales

Las notaciones FDI (ISO 3950), Universal y Palmer se calculan en el código a partir del número de cada pieza; el
repositorio no incluye textos de esas normas.

## 2. Código derivado de proyectos con licencia MIT

- **Esqueleto de Laravel** (`laravel/laravel`, MIT): la estructura base de la aplicación (`artisan`, `bootstrap/`,
  `public/index.php`, buena parte de `config/`) y la vista por omisión `resources/views/welcome.blade.php`, que trae
  incrustada una hoja de estilos compilada de Tailwind CSS v4.0.7 (MIT).
- **Componentes de interfaz** (`resources/js/Components/ui/` y `resources/js/lib/utils.js`): siguen el patrón de
  shadcn-vue (MIT, <https://github.com/unovue/shadcn-vue>), adaptados al sistema de diseño del proyecto.

Texto de la licencia MIT: <https://opensource.org/license/mit>.

## 3. Dependencias que se instalan aparte

Se bajan con Composer y npm y no están versionadas. Algunas tienen licencias que piden algo al redistribuir:

- LGPL: `dompdf/dompdf` (LGPL-2.1), `dompdf/php-font-lib` (LGPL-2.1-or-later), `dompdf/php-svg-lib`
  (LGPL-3.0-or-later) y `ezyang/htmlpurifier` (LGPL-2.1-or-later), del lado del servidor; y los binarios de
  `libvips` que trae `sharp` (`@img/sharp-*`, LGPL-3.0-or-later), que solo instala el entorno de compilación del
  frontend.
- MPL-2.0: `lightningcss` y sus binarios por plataforma (los usa el compilador del frontend).
- OFL-1.1: las fuentes Figtree, Geist, Geist Mono, Open Sans y Baloo 2 (`@fontsource/*` y `geist`), que empaqueta el
  frontend.
- CC-BY-4.0: `caniuse-lite` (datos de compatibilidad de navegadores, usado al compilar).
- `nette/schema` y `nette/utils`, con licencia a elegir entre BSD-3-Clause, GPL-2.0 y GPL-3.0.

La licencia de cada paquete es la que declara su archivo de bloqueo (`composer.lock`, `package-lock.json`).

## 4. Herramientas y servicios externos opcionales

No vienen en el repositorio; cada instalación los instala o contrata aparte y su uso queda sujeto a sus términos:

- **Python 3 con `pypdf` y `reportlab`**: llenado de formatos de aseguradoras.
- **ffmpeg**: reempaquetado del audio del dictado.
- **Gemini** (Google) y **Claude** (Anthropic, por su API o por Vertex AI): funciones de IA, con las llaves de cada
  instalación.
- **Stripe**: recarga de créditos de IA con tarjeta.
- **Facturapi**: timbrado de facturas electrónicas.
- **Meilisearch**: motor de búsqueda.
- **Formatos de aseguradoras**: pertenecen a cada aseguradora; cada clínica pone los que use (README, «Informes para
  aseguradoras»).
