<?php

namespace Tests;

use App\Http\Middleware\GarantirAcessoAutorizado;
use App\Http\Middleware\GarantirDonoRascunho;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    /**
     * Os testes de funcionalidade do ASAP (imóveis, fotos, descrição...) não
     * tratam de login/dispositivo/dono: a porta de acesso fica desligada neles. Os testes de
     * acesso (tests/Feature/Acesso*) ligam a porta com esta flag.
     */
    protected bool $exigirAcessoAutorizado = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Fotos novas vão para o disco privado: nenhum teste grava no
        // storage/app/private real.
        Storage::fake('local');

        if (! $this->exigirAcessoAutorizado) {
            $this->withoutMiddleware([GarantirAcessoAutorizado::class, GarantirDonoRascunho::class]);
        }
    }
}
