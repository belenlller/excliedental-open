<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * NINGÚN SEEDER QUEDA SIN DECIDIR.
 *
 * ── DE DÓNDE SALE ────────────────────────────────────────────────────────────────────
 * El 01-sep-2026, en otra instalación de la familia, se encontraron CINCO seeders que no se
 * podían ejecutar nunca: existían, tenían pruebas propias que pasaban, y las pantallas
 * salían vacías igual. Colgaban sólo de `DatabaseSeeder`, que en esa instalación no
 * corre. Y Cloud Run no da shell al contenedor: no hay forma de correr un `db:seed` a
 * mano para arreglarlo.
 *
 * El defecto no era de aquel sistema sino del PATRÓN: todos los hermanos de esta familia
 * arrancan con el mismo `docker/entrypoint.sh`. Por eso esta guardia se porta a todos,
 * en vez de corregir seis veces el mismo síntoma.
 *
 * ── QUÉ COMPRUEBA ────────────────────────────────────────────────────────────────────
 * Que cada seeder del repo esté DECIDIDO: o lo alcanza alguna rama de arranque, o está
 * abajo en `EXCLUIDOS` con su motivo. Un seeder nuevo que no esté en ninguna de las dos
 * rompe esta prueba, y obliga a tomar la decisión al escribirlo — no meses después,
 * mirando una pantalla vacía.
 *
 * ── LO QUE NO COMPRUEBA ──────────────────────────────────────────────────────────────
 * Qué bandera tiene encendida el servicio desplegado. `SEED_DEMO` (que hace
 * `migrate:fresh`) alcanza `DatabaseSeeder` y por tanto casi todo; las ramas que
 * conservan los datos alcanzan mucho menos. Esta prueba lee TODAS las ramas del
 * entrypoint, así que es la cota optimista: si algo aparece aquí, no se puede ejecutar
 * por ningún camino.
 */
class SeederReachabilityTest extends TestCase
{
    /**
     * Seeders excluidos A PROPÓSITO, con su motivo. Editar esta lista es tomar una
     * decisión: piénsala antes de agregar un renglón.
     *
     * @var array<string, string>
     */
    private const EXCLUIDOS = [
        'AiRechargePackagesSeeder' => 'Paquetes de recarga de IA: se aprovisionan desde el panel, no por seeder',
        'DiscountReasonSeeder' => 'Cableado en el entrypoint el 02-sep-2026',
        'DentalCatalogSeeder' => 'Cableado en el entrypoint el 02-sep-2026: es el catalogo propio de la clinica',
        'DemoDataSeeder' => 'Datos de demostracion: los siembra la rama SEED_DEMO por DatabaseSeeder',
        'DemoSurgicalDocsSeeder' => 'Documentos quirurgicos de demostracion: rama SEED_DEMO',
    ];

    public function test_ningun_seeder_queda_sin_decidir(): void
    {
        $sinDecidir = [];

        foreach ($this->seedersDelRepo() as $seeder) {
            if ($seeder === 'DatabaseSeeder' || array_key_exists($seeder, self::EXCLUIDOS)) {
                continue;
            }
            if (! $this->alcanzableDesdeElArranque($seeder)) {
                $sinDecidir[] = $seeder;
            }
        }

        $this->assertSame([], $sinDecidir, implode("\n", array_merge(
            ['Estos seeders NO los alcanza ninguna rama del arranque y tampoco están decididos:'],
            array_map(fn ($s) => "  · {$s}", $sinDecidir),
            ['',
             'El contenedor no da shell: un seeder que no cuelga del arranque no se puede',
             'ejecutar nunca, por bien escrito que esté. Decide: cabléalo en docker/entrypoint.sh',
             '(o en un seeder que ya cuelgue de ahí), o exclúyelo arriba con su motivo.'],
        )));
    }

    public function test_la_lista_de_excluidos_no_nombra_seeders_que_ya_no_existen(): void
    {
        // Una exclusión que sobrevive a su seeder es un motivo escrito para nadie, y hace
        // creer que la lista está revisada cuando ya no lo está.
        $existentes = $this->seedersDelRepo();

        $fantasmas = array_values(array_diff(array_keys(self::EXCLUIDOS), $existentes));

        $this->assertSame([], $fantasmas, 'Exclusiones de seeders inexistentes: '.implode(', ', $fantasmas));
    }

    /**
     * Las cuentas de demostración tienen contraseña conocida: el arranque del contenedor solo las siembra
     * con su variable propia y explícita (`SEED_DEMO_USERS=true`), nunca junto con los catálogos que una
     * instalación real sí necesita (`SEED_CATALOGS`). `SEED_DEMO` arma una base de demostración completa
     * (`migrate:fresh --seed`) y por eso no cuenta aquí.
     */
    public function test_las_cuentas_de_demostracion_solo_se_siembran_con_su_propia_variable(): void
    {
        $this->assertSame(['SEED_DEMO_USERS'], $this->ramasQueSiembran('DemoUsersSeeder'),
            'DemoUsersSeeder (contraseña conocida) debe sembrarse solo con SEED_DEMO_USERS=true.');
    }

    /**
     * El monedero de IA de demostración (un millón de créditos) tampoco se llena con `SEED_CATALOGS`: en una
     * instalación real recargaría el saldo en cada arranque del contenedor. Va con las cuentas de demostración.
     */
    public function test_el_monedero_de_demostracion_solo_se_llena_con_la_variable_de_las_cuentas_demo(): void
    {
        $this->assertSame(['SEED_DEMO_USERS'], $this->ramasQueSiembran('AiWalletDemoSeeder'),
            'AiWalletDemoSeeder (saldo de IA de demostración) debe sembrarse solo con SEED_DEMO_USERS=true.');
    }

    /**
     * Variables de las ramas `if [ "$X" = "true" ]` del arranque que siembran ese seeder directamente.
     *
     * @return array<int, string>
     */
    private function ramasQueSiembran(string $seeder): array
    {
        $entrypoint = (string) file_get_contents(base_path('docker/entrypoint.sh'));
        preg_match_all('/^if \[ "\$(\w+)" = "true" \]; then\n(.*?)^fi$/ms', $entrypoint, $bloques, PREG_SET_ORDER);
        $this->assertNotEmpty($bloques, 'No se pudieron leer las ramas del arranque.');

        $ramas = [];
        foreach ($bloques as [, $variable, $cuerpo]) {
            if (preg_match('/--class='.preg_quote($seeder, '/').'\b/', $cuerpo)) {
                $ramas[] = $variable;
            }
        }

        return $ramas;
    }

    /** @return array<int, string> */
    private function seedersDelRepo(): array
    {
        return array_map(
            fn ($ruta) => basename($ruta, '.php'),
            glob(database_path('seeders/*.php')) ?: [],
        );
    }

    /**
     * ¿Alguna rama del entrypoint llega a este seeder, directo o a través de otro?
     *
     * El entrypoint es el contrato real de arranque del contenedor: se lee de ahí y no de
     * una clase concreta, porque cada sistema de la familia arma su base de forma distinta.
     */
    private function alcanzableDesdeElArranque(string $objetivo): bool
    {
        $entrypoint = base_path('docker/entrypoint.sh');
        if (! is_file($entrypoint)) {
            $this->markTestSkipped('Sin docker/entrypoint.sh: este repo no arranca en contenedor.');
        }

        preg_match_all('/--class=(\w+)/', (string) file_get_contents($entrypoint), $m);

        $vistos = [];
        $porVisitar = $m[1];

        while ($actual = array_pop($porVisitar)) {
            if (isset($vistos[$actual])) {
                continue;
            }
            $vistos[$actual] = true;

            if ($actual === $objetivo) {
                return true;
            }

            $ruta = database_path("seeders/{$actual}.php");
            if (! is_file($ruta)) {
                continue;
            }

            preg_match_all('/\$this->call\((\w+)::class\)/', (string) file_get_contents($ruta), $llamados);
            $porVisitar = array_merge($porVisitar, $llamados[1]);
        }

        return false;
    }
}
