<?php

namespace App\Support;

use App\Models\Emisor;

/**
 * Marca blanca: lectura única de la identidad de la clínica (config/branding.php) para vistas,
 * impresos, PDF y la interfaz. Ninguna vista escribe un nombre ni una ruta de logotipo fija.
 */
final class Branding
{
    /** Imágenes de marca que se pueden configurar. */
    private const IMAGES = ['logo', 'logo_inverse', 'symbol', 'pattern'];

    /** Extensiones de imagen aceptadas para la marca. */
    private const EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'];

    public static function name(): string
    {
        return (string) config('branding.name');
    }

    public static function tagline(): string
    {
        return (string) config('branding.tagline');
    }

    /**
     * Ruta relativa a `public/` de una imagen de marca, o null si no está configurada, no existe,
     * no es imagen o intenta salir de `public/` (la ruta la escribe el operador, pero dompdf la
     * lee del disco y no conviene que lea otra cosa).
     */
    public static function image(string $key): ?string
    {
        if (! in_array($key, self::IMAGES, true)) {
            return null;
        }

        $relative = ltrim(str_replace('\\', '/', (string) config("branding.{$key}", '')), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }
        if (! in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            return null;
        }

        $public = realpath(public_path());
        $file = realpath(public_path($relative));
        if ($public === false || $file === false || ! is_file($file)
            || ! str_starts_with($file, $public.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $relative;
    }

    /** URL pública de una imagen de marca (para HTML y la interfaz), o null. */
    public static function imageUrl(string $key): ?string
    {
        $relative = self::image($key);

        return $relative === null ? null : asset($relative);
    }

    /** Ruta en disco de una imagen de marca (para dompdf), o null. */
    public static function imagePath(string $key): ?string
    {
        $relative = self::image($key);

        return $relative === null ? null : public_path($relative);
    }

    /** Datos que la interfaz recibe como prop compartida de Inertia. */
    public static function forFrontend(): array
    {
        $hide = (bool) config('app.demo_hide_branding');

        return [
            'name' => self::name(),
            'tagline' => self::tagline(),
            'logo' => $hide ? null : self::imageUrl('logo'),
            'symbol' => $hide ? null : self::imageUrl('symbol'),
            'pattern' => $hide ? null : self::imageUrl('pattern'),
            'email_hint' => (string) config('branding.email_hint'),
            'whatsapp' => preg_replace('/\D+/', '', (string) config('branding.whatsapp')),
        ];
    }

    /**
     * Nombre y contacto del membrete de impresos y PDF: los del emisor activo (Configuración de
     * facturación) y, si no hay, los de la configuración de marca.
     *
     * @return array{name: string, contact: string}
     */
    public static function letterhead(): array
    {
        $hide = (bool) config('app.demo_hide_branding');
        $emisor = $hide ? null : Emisor::where('active', true)->first();

        $addr = array_filter([
            trim(($emisor?->calle ?? '').' '.($emisor?->num_ext ?? '')),
            $emisor?->colonia,
            $emisor?->municipio,
            $emisor?->estado,
            $emisor?->codigo_postal ? 'C.P. '.$emisor->codigo_postal : null,
        ]);
        $contactBits = array_filter([
            count($addr) ? implode(', ', $addr) : null,
            $emisor?->telefono ? 'Tel. '.$emisor->telefono : null,
            $emisor?->email,
        ]);

        return [
            'name' => $emisor?->name ?: self::name(),
            'contact' => count($contactBits)
                ? implode(' · ', $contactBits)
                : ($hide ? '' : (string) config('branding.contact')),
        ];
    }
}
