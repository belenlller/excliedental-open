<?php

namespace Tests\Feature;

use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * MARCA BLANCA Y ACCESOS DE DEMOSTRACIÓN.
 *
 * La identidad de la clínica sale de config/branding.php (App\Support\Branding): nombre, giro e
 * imágenes. Una ruta de imagen configurada que sale de `public/` o que no es imagen se ignora, porque
 * dompdf la leería del disco. Los botones de acceso rápido con las cuentas de demostración del login
 * solo se encienden con DEMO_QUICK_LOGIN.
 */
class MarcaBlancaTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_login_recibe_la_marca_configurada_y_sin_accesos_rapidos_por_omision(): void
    {
        config(['branding.name' => 'Clínica Ficticia del Valle', 'branding.tagline' => 'Odontología integral']);

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('branding.name', 'Clínica Ficticia del Valle')
            ->where('branding.tagline', 'Odontología integral')
            ->where('branding.logo', null)
            ->where('settings.demo_quick_login', false));
    }

    public function test_los_accesos_rapidos_solo_con_la_bandera_de_demo(): void
    {
        config(['app.demo_quick_login' => true]);

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('settings.demo_quick_login', true));
    }

    public function test_una_imagen_de_marca_fuera_de_public_o_que_no_es_imagen_se_ignora(): void
    {
        foreach (['../.env', '../composer.json', 'index.php', '/../../etc/passwd', 'img/no-existe.png', '..\\.env'] as $ruta) {
            config(['branding.logo' => $ruta]);
            $this->assertNull(Branding::image('logo'), $ruta);
            $this->assertNull(Branding::imagePath('logo'), $ruta);
        }

        config(['branding.logo' => 'favicon.ico']);
        $this->assertNull(Branding::image('logo'), 'Un .ico no está en la lista de imágenes de marca.');
        $this->assertNull(Branding::image('no-es-una-imagen-de-marca'));
    }

    public function test_el_membrete_usa_la_marca_si_no_hay_emisor_activo(): void
    {
        \Illuminate\Support\Facades\DB::table('emisores')->update(['active' => false]);
        config(['branding.name' => 'Clínica Ficticia del Valle', 'branding.contact' => 'Calle Demo 1 · Tel. 555 000 0000']);

        $this->assertSame(
            ['name' => 'Clínica Ficticia del Valle', 'contact' => 'Calle Demo 1 · Tel. 555 000 0000'],
            Branding::letterhead(),
        );
    }
}
