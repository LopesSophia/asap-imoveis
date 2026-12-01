<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_a_raiz_leva_a_tela_de_cadastro(): void
    {
        $this->get('/')->assertRedirect('/asap');
    }
}
