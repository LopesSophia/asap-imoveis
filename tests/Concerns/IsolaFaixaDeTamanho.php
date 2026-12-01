<?php

namespace Tests\Concerns;

use App\Models\ImovelStaging;
use App\Services\ConsolidacaoFatosImovelService;
use App\Services\ValidadorDescricaoService;

/**
 * Só para testes cujo ASSUNTO não é o tamanho da descrição (fatos,
 * roteiro, revisão, regeneração...): os textos de referência desses testes
 * são curtos de propósito, e a faixa obrigatória de 1.800 a 2.500
 * caracteres (script §9) é coberta em FaixaTamanhoDescricaoTest.
 *
 * Remove apenas a violação "tamanho_fora_da_faixa"; todas as outras regras
 * do validador continuam valendo. Nenhum código de produção muda.
 */
trait IsolaFaixaDeTamanho
{
    public bool $faixaDeTamanhoReal = false;

    protected function isolarFaixaDeTamanho(): void
    {
        $teste = $this;
        $this->app->bind(ValidadorDescricaoService::class, function ($app) use ($teste) {
            return new class($app->make(ConsolidacaoFatosImovelService::class), $teste) extends ValidadorDescricaoService
            {
                public function __construct(ConsolidacaoFatosImovelService $consolidacao, private readonly object $teste)
                {
                    parent::__construct($consolidacao);
                }

                public function validar(ImovelStaging $imovel, string $descricao, ?array $fatos = null): array
                {
                    $violacoes = parent::validar($imovel, $descricao, $fatos);
                    if ($this->teste->faixaDeTamanhoReal) {
                        return $violacoes;
                    }

                    return array_values(array_filter($violacoes, fn (array $v) => $v['codigo'] !== ValidadorDescricaoService::CODIGO_TAMANHO));
                }
            };
        });
    }

    /** Volta a aplicar a faixa real no teste atual. */
    protected function usarFaixaDeTamanhoReal(): void
    {
        $this->faixaDeTamanhoReal = true;
    }
}
