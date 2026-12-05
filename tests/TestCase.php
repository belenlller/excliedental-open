<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Los tests HTTP no dependen de assets compilados de Vite.
        $this->withoutVite();

        // App\Models\Setting memoiza la tabla en una propiedad estática «por request»; en la suite
        // todas las pruebas corren en el mismo proceso, así que un ajuste que encendió una prueba
        // (por ejemplo, un módulo o un interruptor) se colaba en las siguientes aunque la base se
        // reinicie. Se vacía antes de cada prueba.
        (fn () => static::$cache = null)->bindTo(null, \App\Models\Setting::class)();
    }
}
