<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Identidad de marca (marca blanca)
    |--------------------------------------------------------------------------
    |
    | La identidad de la clínica (nombre, giro, contacto e imágenes) vive en
    | configuración, nunca escrita en vistas ni componentes. Cada instalación
    | fija BRANDING_* en su `.env`. Los valores por omisión son neutros.
    |
    | Las imágenes son rutas relativas a `public/` (por ejemplo `img/marca/logo.png`).
    | Vacío = no se pinta imagen y se muestra solo el nombre. Una ruta que no existe
    | o que intenta salir de `public/` se ignora (App\Support\Branding::image()).
    |
    | Los datos fiscales y el domicilio del membrete salen del emisor activo
    | (Configuración de facturación); si no hay emisor, se usan estos valores.
    |
    */

    // Nombre de la clínica en la interfaz, el título del navegador, correos e impresos.
    'name' => env('BRANDING_NAME', env('APP_NAME', 'Clínica dental')),

    // Descriptor bajo el nombre (giro del establecimiento).
    'tagline' => env('BRANDING_TAGLINE', 'Consulta dental'),

    // Línea de contacto del membrete cuando no hay emisor activo (domicilio, teléfono, sitio).
    'contact' => env('BRANDING_CONTACT', ''),

    // Logotipo a color para fondos claros (pantalla de inicio de sesión).
    'logo' => env('BRANDING_LOGO', ''),

    // Logotipo en blanco para la banda oscura del membrete de impresos y PDF.
    'logo_inverse' => env('BRANDING_LOGO_INVERSE', ''),

    // Símbolo cuadrado: barra lateral, ícono de la pestaña y pie de los impresos.
    'symbol' => env('BRANDING_SYMBOL', ''),

    // Patrón de fondo del panel de inicio de sesión (opcional).
    'pattern' => env('BRANDING_PATTERN', ''),

    // Número de WhatsApp de la clínica con código de país, solo dígitos (botón «Agendar por
    // WhatsApp» de las páginas públicas de campañas). Vacío = el visitante elige el contacto.
    'whatsapp' => env('BRANDING_WHATSAPP', ''),

    // Ejemplo de correo en el campo de inicio de sesión.
    'email_hint' => env('BRANDING_EMAIL_HINT', 'tu@correo.com'),

];
