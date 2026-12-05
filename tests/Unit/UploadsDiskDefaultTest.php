<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * Cierre de auditoría: UPLOADS_DISK tenía default 'local', que en Cloud Run es un
 * filesystem efímero — los adjuntos del expediente (PHI) se perdían en cada reinicio
 * si la env no estaba definida. El default a prueba de olvidos debe ser 'gcs'.
 */
class UploadsDiskDefaultTest extends TestCase
{
    public function test_sin_env_el_default_de_uploads_disk_es_gcs(): void
    {
        // Limpia la variable en los tres orígenes que consulta env() de Laravel
        // y re-evalúa el archivo de config para obtener el fallback real.
        $original = $_ENV['UPLOADS_DISK'] ?? getenv('UPLOADS_DISK') ?: null;
        putenv('UPLOADS_DISK');
        unset($_ENV['UPLOADS_DISK'], $_SERVER['UPLOADS_DISK']);

        try {
            $config = require base_path('config/filesystems.php');
            $this->assertSame('gcs', $config['uploads_disk']);
        } finally {
            if ($original !== null) {
                putenv("UPLOADS_DISK={$original}");
                $_ENV['UPLOADS_DISK'] = $_SERVER['UPLOADS_DISK'] = $original;
            }
        }
    }
}
