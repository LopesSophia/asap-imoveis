<?php

namespace App\Jobs;

use App\Exceptions\GeracaoTituloDescricaoException;
use App\Models\ImovelStaging;
use App\Services\GeracaoTituloDescricaoService;
use App\Services\RelevanciaCondominio\RelevanciaCondominioService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class GerarDescricaoImovelJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Recebe só o id (não a model) para nunca serializar/reidratar um
     * estado de fila obsoleto — o status real é sempre lido do banco no
     * momento em que o job efetivamente roda. O título NUNCA passa por
     * aqui: é síncrono/determinístico, já persistido antes deste job ser
     * despachado.
     */
    public function __construct(
        public readonly int $imovelStagingId,
        // Regeneração pedida pelo corretor ("Gerar descrição novamente"):
        // a descrição atual continua salva e visível até a nova ser
        // concluída e só é substituída se a geração der certo. O hash é o
        // da descrição no momento do clique — se ela mudar enquanto a IA
        // gera (edição humana salva), o texto humano prevalece.
        public readonly bool $regenerar = false,
        public readonly ?string $hashDescricaoBase = null,
    ) {}

    /** Hash da descrição usado para detectar edição durante a regeneração. */
    public static function hashDescricao(?string $descricao): string
    {
        return hash('sha256', (string) $descricao);
    }

    public const ERRO_EDITADA_DURANTE_REGENERACAO = 'A descrição foi editada enquanto a nova era gerada; o texto editado foi mantido.';

    public function handle(GeracaoTituloDescricaoService $service): void
    {
        $imovelStaging = ImovelStaging::find($this->imovelStagingId);

        // Já foi processado (ou a linha não existe mais) — nunca reprocessa
        // fora da transição pendente → processando. Cobre também chamadas
        // duplicadas: um segundo job para o mesmo staging encontra o status
        // já em "processando" (ou além) e simplesmente não faz nada.
        if ($imovelStaging === null || $imovelStaging->descricao_geracao_status !== ImovelStaging::DESCRICAO_PENDENTE) {
            return;
        }

        // O corretor pode ter preenchido/editado manualmente a descrição
        // enquanto o job esperava na fila — texto humano nunca é
        // sobrescrito pela IA, então nem chega a chamar o serviço. Na
        // regeneração, a descrição existente é a que o corretor PEDIU para
        // substituir; só uma edição posterior ao clique a protege.
        if ($this->regenerar && $this->editadaDesdeOPedido($imovelStaging)) {
            $this->marcarErro($imovelStaging, self::ERRO_EDITADA_DURANTE_REGENERACAO);

            return;
        }

        if (! $this->regenerar && ! empty($imovelStaging->descricao_gerada)) {
            $this->marcarConcluidaComTextoHumano($imovelStaging);

            return;
        }

        $imovelStaging->update([
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_PROCESSANDO,
            'descricao_geracao_iniciada_em' => now(),
        ]);

        // Relevância do Edifício/Condomínio (interna): pesquisada só quando
        // há nome e a análise do par nome+endereço ainda não é definitiva.
        // Falha nunca impede a descrição — vira "não verificado", e o nome
        // simplesmente não é destacado na abertura.
        try {
            app(RelevanciaCondominioService::class)->atualizarSeNecessario($imovelStaging);
        } catch (Throwable $e) {
            Log::warning('GerarDescricaoImovelJob: análise de relevância do condomínio falhou; seguindo sem destacar o nome.', [
                'imovel_staging_id' => $imovelStaging->id,
                'mensagem' => $e->getMessage(),
            ]);
        }

        try {
            $descricao = $service->gerarDescricao($imovelStaging);

            // Re-checagem: as tentativas internas do serviço podem levar
            // dezenas de segundos — o corretor pode ter salvo manualmente
            // ENQUANTO a IA ainda estava gerando. Texto humano continua
            // prevalecendo, mesmo com a IA já tendo terminado com sucesso.
            $atual = $imovelStaging->fresh();

            if ($atual === null) {
                return;
            }

            if ($this->regenerar) {
                if ($this->editadaDesdeOPedido($atual)) {
                    $this->marcarErro($atual, self::ERRO_EDITADA_DURANTE_REGENERACAO);

                    return;
                }

                // Título determinístico recalculado com os mesmos dados
                // que geraram a nova descrição (sem IA).
                // Sem dado suficiente para o título, o atual é mantido.
                $titulo = $service->gerarTitulo($atual);

                $atual->update([
                    ...($titulo !== null ? ['titulo_site' => $titulo] : []),
                    'descricao_gerada' => $descricao,
                    'descricao_geracao_status' => ImovelStaging::DESCRICAO_CONCLUIDA,
                    'descricao_geracao_erro' => null,
                    'descricao_gerada_em' => now(),
                ]);

                return;
            }

            if (! empty($atual->descricao_gerada)) {
                $this->marcarConcluidaComTextoHumano($atual);

                return;
            }

            $atual->update([
                'descricao_gerada' => $descricao,
                'descricao_geracao_status' => ImovelStaging::DESCRICAO_CONCLUIDA,
                'descricao_geracao_erro' => null,
                'descricao_gerada_em' => now(),
            ]);
        } catch (GeracaoTituloDescricaoException $e) {
            $this->marcarErro($imovelStaging, $e->getMessage());
        } catch (Throwable $e) {
            Log::error('GerarDescricaoImovelJob: erro inesperado ao gerar descrição.', [
                'imovel_staging_id' => $imovelStaging->id,
                'mensagem' => $e->getMessage(),
                'exception' => $e,
            ]);

            $this->marcarErro($imovelStaging, 'Erro inesperado ao gerar a descrição.');
        }
    }

    /**
     * Rede de segurança: se o worker cair/esgotar tentativas antes de
     * handle() concluir normalmente, a linha não fica presa em
     * "processando" para sempre — vira "erro" de forma visível pro
     * corretor (a menos que ele já tenha preenchido manualmente).
     */
    public function failed(?Throwable $exception): void
    {
        $imovelStaging = ImovelStaging::find($this->imovelStagingId);

        if ($imovelStaging !== null && in_array($imovelStaging->descricao_geracao_status, ImovelStaging::DESCRICAO_EM_ANDAMENTO, true)) {
            $this->marcarErro($imovelStaging, 'Falha ao processar a geração da descrição (fila).');
        }
    }

    /**
     * Ponto único de decisão "erro" — sempre revalida se o corretor não
     * preencheu manualmente enquanto a falha estava sendo tratada (ex.:
     * IA falhou definitivamente, mas o corretor já tinha digitado a
     * descrição à mão nesse meio-tempo).
     */
    private function marcarErro(ImovelStaging $imovelStaging, string $mensagem): void
    {
        $atual = $imovelStaging->fresh();

        // Regeneração: a descrição anterior continua salva, intocada, e o
        // corretor vê o motivo real da falha (com nova tentativa).
        if (! $this->regenerar && $atual !== null && ! empty($atual->descricao_gerada)) {
            $this->marcarConcluidaComTextoHumano($atual);

            return;
        }

        $imovelStaging->update([
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_ERRO,
            'descricao_geracao_erro' => $mensagem,
        ]);
    }

    private function editadaDesdeOPedido(ImovelStaging $imovelStaging): bool
    {
        return $this->hashDescricaoBase !== null
            && ! hash_equals($this->hashDescricaoBase, self::hashDescricao($imovelStaging->descricao_gerada));
    }

    private function marcarConcluidaComTextoHumano(ImovelStaging $imovelStaging): void
    {
        $imovelStaging->update([
            'descricao_geracao_status' => ImovelStaging::DESCRICAO_CONCLUIDA,
            'descricao_geracao_erro' => null,
            'descricao_gerada_em' => $imovelStaging->descricao_gerada_em ?? now(),
        ]);
    }
}
