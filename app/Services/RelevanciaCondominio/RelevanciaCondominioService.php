<?php

namespace App\Services\RelevanciaCondominio;

use App\Models\ImovelStaging;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decide se o Edifício/Condomínio (nome_edificio) é RELEVANTE — processo
 * interno: o anúncio nunca recebe métricas, fontes ou justificativa, só a
 * permissão de citar o nome no primeiro parágrafo.
 *
 * Relevante somente quando (limites em config/condominio_relevancia.php):
 *  1. a identidade está confirmada pelo endereço;
 *  2. há fontes independentes suficientes (portais imobiliários não
 *     contam — anúncios repetidos não caracterizam relevância);
 *  3. existe sinal significativo: avaliações públicas, presença recorrente
 *     em fontes independentes ou volume real de buscas de provedor
 *     autorizado.
 *
 * Sem provedor disponível, com falha ou sem identidade confirmada:
 * "não verificado" — nunca "não relevante". A pesquisa nunca acrescenta
 * lazer, serviços ou características ao imóvel: só esta classificação.
 */
class RelevanciaCondominioService
{
    /** @var ProvedorRelevanciaCondominio[] */
    private array $provedores;

    /**
     * @param  ProvedorRelevanciaCondominio[]|null  $provedores
     */
    public function __construct(?array $provedores = null)
    {
        $this->provedores = $provedores ?? [
            app(GooglePlacesCondominioProvider::class),
            app(AnthropicWebSearchCondominioProvider::class),
        ];
    }

    /**
     * Pesquisa só quando necessário: há nome e a análise vigente não é
     * definitiva para o par nome+endereço atual. "Relevante" e "não
     * relevante" são reaproveitados enquanto nome e endereço não mudarem
     * (evita chamadas pagas repetidas); "não verificado" é tentado de novo.
     * Nunca lança exceção — falha vira "não verificado".
     */
    public function atualizarSeNecessario(ImovelStaging $imovel): ?string
    {
        $status = $imovel->statusRelevanciaCondominio();
        if ($status === null || in_array($status, [ImovelStaging::RELEVANCIA_RELEVANTE, ImovelStaging::RELEVANCIA_NAO_RELEVANTE], true)) {
            return $status;
        }

        return $this->verificar($imovel);
    }

    public function verificar(ImovelStaging $imovel): ?string
    {
        $consulta = ConsultaCondominio::doImovel($imovel);
        if ($consulta === null) {
            return null;
        }

        $resultados = [];
        foreach ($this->provedores as $provedor) {
            try {
                $resultados[] = $provedor->disponivel()
                    ? $provedor->pesquisar($consulta)
                    : ResultadoProvedor::naoExecutado($provedor->nome(), 'Provedor indisponível (sem chave ou desabilitado).');
            } catch (Throwable $e) {
                Log::warning('RelevanciaCondominioService: provedor falhou.', ['provedor' => $provedor->nome(), 'mensagem' => $e->getMessage()]);
                $resultados[] = ResultadoProvedor::naoExecutado($provedor->nome(), 'Falha inesperada no provedor.');
            }
        }

        $analise = $this->decidir($resultados);

        $imovel->forceFill([
            'condominio_relevancia_status' => $analise['status'],
            'condominio_relevancia_justificativa' => $analise['justificativa'],
            'condominio_relevancia_metricas' => $analise['metricas'],
            'condominio_relevancia_fontes' => $analise['fontes'],
            'condominio_relevancia_verificado_em' => now(),
            'condominio_relevancia_chave' => $imovel->chaveRelevanciaCondominio(),
        ])->save();

        return $analise['status'];
    }

    /**
     * Regra pura (sem rede) — testável isoladamente.
     *
     * @param  ResultadoProvedor[]  $resultados
     * @return array{status: string, justificativa: string, metricas: array<string, mixed>, fontes: array<int, array<string, mixed>>}
     */
    public function decidir(array $resultados): array
    {
        $config = config('condominio_relevancia');
        $situacaoProvedores = [];
        $evidencias = [];
        $descartadas = 0;
        foreach ($resultados as $r) {
            $situacaoProvedores[$r->provedor] = $r->executado ? 'executado' : 'não executado: '.$r->erro;
            if ($r->executado) {
                array_push($evidencias, ...array_map(fn (array $e) => [...$e, 'provedor' => $r->provedor], $r->evidencias));
                $descartadas += $r->evidenciasDescartadas;
            }
        }

        $fontes = array_map(fn (array $e) => array_intersect_key($e, array_flip(['url', 'dominio', 'tipo', 'provedor', 'endereco_confere'])), $evidencias);
        $executados = array_filter($resultados, fn (ResultadoProvedor $r) => $r->executado);

        if ($executados === []) {
            return $this->analise(ImovelStaging::RELEVANCIA_NAO_VERIFICADO,
                'Pesquisa não executada: nenhum provedor disponível ou todos falharam.',
                ['provedores' => $situacaoProvedores], $fontes);
        }

        $confirmadas = array_values(array_filter($evidencias, fn (array $e) => $e['endereco_confere']));
        if ($confirmadas === []) {
            return $this->analise(ImovelStaging::RELEVANCIA_NAO_VERIFICADO,
                'Identidade não confirmada pelo endereço: nenhuma fonte encontrada corresponde ao edifício neste endereço.',
                ['provedores' => $situacaoProvedores, 'evidencias_descartadas' => $descartadas], $fontes);
        }

        $portais = $config['dominios_portais_imobiliarios'] ?? [];
        $ehPortal = function (array $e) use ($portais): bool {
            if ($e['tipo'] === 'portal_imobiliario') {
                return true;
            }
            foreach ($portais as $portal) {
                if ($e['dominio'] === $portal || str_ends_with($e['dominio'], '.'.$portal)) {
                    return true;
                }
            }

            return false;
        };
        // Só conta o que comprovadamente é ESTE edifício (endereço confere):
        // página de um homônimo nunca soma relevância.
        $independentes = array_values(array_filter($confirmadas, fn (array $e) => ! $ehPortal($e)));
        $dominios = array_values(array_unique(array_column($independentes, 'dominio')));
        $portaisIgnorados = count($confirmadas) - count($independentes);

        $comAvaliacoes = array_filter($independentes, fn (array $e) => $e['avaliacoes'] !== null);
        $maxAvaliacoes = $comAvaliacoes === [] ? null : max(array_column($comAvaliacoes, 'avaliacoes'));
        $notaDoMax = null;
        foreach ($comAvaliacoes as $e) {
            if ($e['avaliacoes'] === $maxAvaliacoes) {
                $notaDoMax = $e['nota'];
            }
        }
        $volumes = array_filter(array_column($independentes, 'volume_buscas'), fn ($v) => $v !== null);
        $volume = $volumes === [] ? null : max($volumes);

        $metricas = [
            'fontes_independentes' => count($dominios),
            'dominios_independentes' => $dominios,
            'avaliacoes' => $maxAvaliacoes,
            'nota_media' => $notaDoMax,
            'volume_buscas' => $volume,
            'portais_ignorados' => $portaisIgnorados,
            'evidencias_descartadas' => $descartadas,
            'provedores' => $situacaoProvedores,
            'criterios' => [
                'min_fontes_independentes' => $config['min_fontes_independentes'],
                'min_avaliacoes' => $config['min_avaliacoes'],
                'min_fontes_recorrentes' => $config['min_fontes_recorrentes'],
                'min_volume_buscas' => $config['min_volume_buscas'],
            ],
        ];

        $sinais = [];
        if ($maxAvaliacoes !== null && $maxAvaliacoes >= $config['min_avaliacoes']) {
            $sinais[] = "{$maxAvaliacoes} avaliações públicas";
        }
        if (count($dominios) >= $config['min_fontes_recorrentes']) {
            $sinais[] = 'presença em '.count($dominios).' fontes independentes';
        }
        if ($volume !== null && $volume >= $config['min_volume_buscas']) {
            $sinais[] = "volume de buscas {$volume}";
        }

        if (count($dominios) < $config['min_fontes_independentes']) {
            return $this->analise(ImovelStaging::RELEVANCIA_NAO_RELEVANTE,
                'Identidade confirmada, mas só '.count($dominios).' fonte(s) independente(s) (mínimo '.$config['min_fontes_independentes'].')'
                .($portaisIgnorados > 0 ? "; {$portaisIgnorados} anúncio(s) de portal imobiliário desconsiderado(s)" : '').'.',
                $metricas, $fontes);
        }
        if ($sinais === []) {
            return $this->analise(ImovelStaging::RELEVANCIA_NAO_RELEVANTE,
                'Identidade confirmada e '.count($dominios).' fontes independentes, mas sem sinal significativo (avaliações, presença recorrente ou volume de buscas).',
                $metricas, $fontes);
        }

        return $this->analise(ImovelStaging::RELEVANCIA_RELEVANTE,
            'Identidade confirmada pelo endereço; '.count($dominios).' fontes independentes ('.implode(', ', $dominios).'); sinal: '.implode('; ', $sinais).'.',
            $metricas, $fontes);
    }

    /**
     * @param  array<string, mixed>  $metricas
     * @param  array<int, array<string, mixed>>  $fontes
     * @return array{status: string, justificativa: string, metricas: array<string, mixed>, fontes: array<int, array<string, mixed>>}
     */
    private function analise(string $status, string $justificativa, array $metricas, array $fontes): array
    {
        return ['status' => $status, 'justificativa' => $justificativa, 'metricas' => $metricas, 'fontes' => array_values($fontes)];
    }
}
