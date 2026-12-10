<?php

namespace App\Models;

use App\Services\ConsolidacaoFatosImovelService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

#[Fillable([
    'corretor_id',
    'tipo_imovel',
    'subtipo_imovel',
    'duplicidades_ignoradas',
    'negociacao',
    'utilizacao',
    'bairro',
    'logradouro',
    'numero',
    'sem_numero',
    'cidade',
    'cep',
    'estado',
    'complemento',
    'endereco_informado',
    'metragem',
    'area_total',
    'quartos',
    'suites',
    'banheiros',
    'salas',
    'vagas',
    'valor',
    'valor_locacao',
    'condominio',
    'iptu',
    'iptu_isento',
    'andar',
    'ano_construcao',
    'em_condominio',
    'reformado',
    'estado_conservacao',
    'vagas_cobertura',
    'mobiliado',
    'condicao_mobilia',
    'nome_edificio',
    'condominio_relevancia_status',
    'condominio_relevancia_justificativa',
    'condominio_relevancia_metricas',
    'condominio_relevancia_fontes',
    'condominio_relevancia_verificado_em',
    'condominio_relevancia_chave',
    'data_confirmacao_proprietario',
    'condominio_situacao',
    'iptu_situacao',
    'iptu_periodicidade',
    'outros_encargos',
    'disponibilidade_visita',
    'previsao_entrega',
    'pontuacao_qualidade',
    'data_ultima_validacao',
    'pendencias_confirmadas',
    'chaves',
    'diferenciais',
    'diferenciais_outros',
    'diferenciais_fotos',
    'diferenciais_outros_fotos',
    'observacoes_visuais',
    'alertas_fotos',
    'fotos_analisadas_em',
    'foto_capa_sugerida_id',
    'foto_capa_motivo',
    'foto_capa_id',
    'titulo_site',
    'descricao_gerada',
    'descricao_geracao_status',
    'descricao_geracao_erro',
    'descricao_geracao_iniciada_em',
    'descricao_gerada_em',
    'observacoes_corretor',
    'localizacao',
    'status_propagacao',
    'criado_em',
])]
class ImovelStaging extends Model
{
    use HasFactory;

    /**
     * Estados de geração da descrição (assíncrona — ver
     * GerarDescricaoImovelJob). O título nunca usa isto: é síncrono e
     * determinístico, sem IA.
     */
    public const DESCRICAO_PENDENTE = 'pendente';

    public const DESCRICAO_PROCESSANDO = 'processando';

    public const DESCRICAO_CONCLUIDA = 'concluida';

    public const DESCRICAO_ERRO = 'erro';

    /**
     * Status que significam "já existe (ou já existiu) um job cuidando
     * disso" — usado pra decidir se um NOVO job precisa ser despachado
     * (idempotência contra clique duplo/chamadas concorrentes).
     */
    public const DESCRICAO_EM_ANDAMENTO = [self::DESCRICAO_PENDENTE, self::DESCRICAO_PROCESSANDO];

    /**
     * Uma execução do job leva no máximo ~8 min (3 tentativas de até 150s
     * + espera). Passado este prazo em "pendente"/"processando", o worker
     * morreu ou não está rodando: o status vira "erro" para a tela sair de
     * "Gerando descrição..." e oferecer "Tentar novamente".
     */
    public const DESCRICAO_PRAZO_MAXIMO_MINUTOS = 12;

    public const DESCRICAO_ERRO_PRAZO = 'A geração da descrição demorou mais que o esperado. Tente novamente.';

    /**
     * Condição de mobília CANÔNICA (coluna condicao_mobilia). null =
     * desconhecida, aguardando revisão humana — nunca é presumida como
     * "sem mobília". O booleano legado "mobiliado" (toggle do Prontos) é
     * DERIVADO daqui sempre que a condição é gravada: só "mobiliado" vira
     * true; semimobiliado e sem mobília viram false.
     */
    public const MOBILIA_MOBILIADO = 'mobiliado';

    public const MOBILIA_SEMIMOBILIADO = 'semimobiliado';

    public const MOBILIA_SEM_MOBILIA = 'sem_mobilia';

    public const CONDICOES_MOBILIA = [self::MOBILIA_MOBILIADO, self::MOBILIA_SEMIMOBILIADO, self::MOBILIA_SEM_MOBILIA];

    /**
     * Relevância do Edifício/Condomínio (nome_edificio) — processo
     * INTERNO, nunca publicado. Só "relevante" autoriza destacar o nome no
     * primeiro parágrafo. "nao_verificado" = a pesquisa não pôde ser feita
     * (sem provedor, falha ou identidade não confirmada): nunca é tratado
     * como ausência de relevância.
     */
    public const RELEVANCIA_PENDENTE = 'pendente';

    public const RELEVANCIA_RELEVANTE = 'relevante';

    public const RELEVANCIA_NAO_RELEVANTE = 'nao_relevante';

    public const RELEVANCIA_NAO_VERIFICADO = 'nao_verificado';

    /** Campos que identificam o condomínio: mudou algum, a verificação anterior deixa de valer. */
    public const CAMPOS_IDENTIDADE_CONDOMINIO = ['nome_edificio', 'logradouro', 'numero', 'bairro', 'cidade', 'estado'];

    protected static function booted(): void
    {
        static::saving(function (ImovelStaging $imovel) {
            if ($imovel->isDirty('condicao_mobilia')) {
                $imovel->mobiliado = self::mobiliadoLegadoPara($imovel->condicao_mobilia);
            }

            // Nome ou endereço alterado: a análise anterior não vale para
            // o novo par nome+endereço (evita homônimos). Nunca é disparado
            // por gravação da própria análise.
            if ($imovel->exists && $imovel->isDirty(self::CAMPOS_IDENTIDADE_CONDOMINIO) && ! $imovel->isDirty('condominio_relevancia_chave')) {
                $imovel->condominio_relevancia_chave = null;
                $imovel->condominio_relevancia_status = trim((string) $imovel->nome_edificio) !== '' ? self::RELEVANCIA_PENDENTE : null;
                $imovel->condominio_relevancia_justificativa = null;
                $imovel->condominio_relevancia_metricas = null;
                $imovel->condominio_relevancia_fontes = null;
                $imovel->condominio_relevancia_verificado_em = null;
            }
        });
    }

    /**
     * Chave da combinação nome + endereço pesquisada. Uma análise só é
     * reaproveitada enquanto esta chave não mudar.
     */
    public function chaveRelevanciaCondominio(): ?string
    {
        $nome = trim((string) $this->nome_edificio);
        if ($nome === '') {
            return null;
        }
        $partes = array_map(
            fn ($valor) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $valor))),
            [$nome, $this->logradouro, $this->numero, $this->bairro, $this->cidade, $this->estado]
        );

        return hash('sha256', implode('|', $partes));
    }

    /**
     * Status vigente: sem nome → null; com nome mas sem análise para o par
     * nome+endereço atual → "pendente".
     */
    public function statusRelevanciaCondominio(): ?string
    {
        $chave = $this->chaveRelevanciaCondominio();
        if ($chave === null) {
            return null;
        }
        if ($this->condominio_relevancia_chave !== $chave || $this->condominio_relevancia_status === null) {
            return self::RELEVANCIA_PENDENTE;
        }

        return $this->condominio_relevancia_status;
    }

    /**
     * Valor do booleano legado para uma condição canônica: true SÓ para
     * mobiliado; semimobiliado e sem mobília → false; desconhecida → null
     * (nunca anunciada como mobiliada).
     */
    public static function mobiliadoLegadoPara(?string $condicao): ?bool
    {
        return match ($condicao) {
            self::MOBILIA_MOBILIADO => true,
            self::MOBILIA_SEMIMOBILIADO, self::MOBILIA_SEM_MOBILIA => false,
            default => null,
        };
    }

    /**
     * "Mobiliado" para integrações (pacote Prontos): derivado SOMENTE da
     * condição canônica. Registro antigo sem condição revisada nunca é
     * anunciado como mobiliado, mesmo com o booleano legado = true.
     */
    public function mobiliadoParaIntegracao(): ?bool
    {
        return self::mobiliadoLegadoPara($this->condicao_mobilia);
    }

    /**
     * Rede de segurança chamada nas leituras de status. Devolve true se
     * expirou (e marcou erro) uma geração travada.
     */
    public function expirarGeracaoDescricaoTravada(): bool
    {
        // Vale também com descrição preenchida: na regeneração, o texto
        // anterior continua salvo enquanto a nova é gerada, e um job
        // travado não pode bloquear "Gerar descrição novamente".
        if (! in_array($this->descricao_geracao_status, self::DESCRICAO_EM_ANDAMENTO, true)) {
            return false;
        }

        $referencia = $this->descricao_geracao_status === self::DESCRICAO_PROCESSANDO
            ? ($this->descricao_geracao_iniciada_em ?? $this->updated_at)
            : $this->updated_at;

        if ($referencia === null || $referencia->gt(now()->subMinutes(self::DESCRICAO_PRAZO_MAXIMO_MINUTOS))) {
            return false;
        }

        $this->update([
            'descricao_geracao_status' => self::DESCRICAO_ERRO,
            'descricao_geracao_erro' => self::DESCRICAO_ERRO_PRAZO,
        ]);

        return true;
    }

    // Calculados a cada serialização, nunca persistidos — a revisão final
    // exibe a união sem duplicidades entre o que veio da fala/digitação
    // (diferenciais) e o que a análise de fotos detectou (diferenciais_fotos),
    // sem que isso signifique mesclar os dados de origem de verdade.
    protected $appends = ['diferenciais_uniao', 'diferenciais_outros_uniao', 'alertas_fotos_normalizados', 'entorno_status'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metragem' => 'decimal:2',
            'area_total' => 'decimal:2',
            'valor' => 'decimal:2',
            'valor_locacao' => 'decimal:2',
            'condominio' => 'decimal:2',
            'iptu' => 'decimal:2',
            'sem_numero' => 'boolean',
            'em_condominio' => 'boolean',
            'reformado' => 'boolean',
            'mobiliado' => 'boolean',
            'iptu_isento' => 'boolean',
            'duplicidades_ignoradas' => 'array',
            'data_confirmacao_proprietario' => 'date',
            'pontuacao_qualidade' => 'integer',
            'data_ultima_validacao' => 'datetime',
            'pendencias_confirmadas' => 'array',
            'descricao_geracao_iniciada_em' => 'datetime',
            'descricao_gerada_em' => 'datetime',
            'diferenciais' => 'array',
            'diferenciais_outros' => 'array',
            'diferenciais_fotos' => 'array',
            'diferenciais_outros_fotos' => 'array',
            'observacoes_visuais' => 'array',
            'alertas_fotos' => 'array',
            'localizacao' => 'array',
            'criado_em' => 'datetime',
            'fotos_analisadas_em' => 'datetime',
            'condominio_relevancia_metricas' => 'array',
            'condominio_relevancia_fontes' => 'array',
            'condominio_relevancia_verificado_em' => 'datetime',
        ];
    }

    public function corretor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corretor_id');
    }

    /**
     * União (sem duplicatas) entre diferenciais informados (fala/digitação/
     * revisão humana) e diferenciais detectados pela análise de fotos.
     *
     * @return string[]
     */
    public function getDiferenciaisUniaoAttribute(): array
    {
        return array_values(array_unique(array_merge($this->diferenciais ?? [], $this->diferenciais_fotos ?? [])));
    }

    /**
     * Quais categorias de entorno têm dado real (e portanto podem virar
     * seção na descrição). A tela usa isto para avisar o corretor e
     * oferecer "Pesquisar novamente" — categoria vazia nunca vira texto
     * público. Calculado, nunca persistido.
     *
     * @return array{pesquisado: bool, categorias: array<int, array{chave: string, rotulo: string, tem_dados: bool}>}
     */
    public function getEntornoStatusAttribute(): array
    {
        return ConsolidacaoFatosImovelService::statusEntorno($this->localizacao);
    }

    /**
     * @return string[]
     */
    public function getDiferenciaisOutrosUniaoAttribute(): array
    {
        return array_values(array_unique(array_merge($this->diferenciais_outros ?? [], $this->diferenciais_outros_fotos ?? [])));
    }

    /**
     * "alertas_fotos" (a coluna crua) sempre foi um array — ANTES desta
     * versão, de strings soltas ("3 fotos parecem..."); agora, de objetos
     * {foto_id, mensagem}. Este accessor normaliza SEMPRE para o formato
     * novo — nunca quebra a exibição de um cadastro analisado antes desta
     * mudança. A coluna crua "alertas_fotos" nunca é reescrita por causa
     * disto — só esta representação, calculada a cada serialização.
     *
     * Análises antigas em string às vezes ecoavam literalmente o rótulo
     * interno "Foto id=NNN" (usado só pra identificar a foto pra IA) dentro
     * do texto — reconhecemos esse padrão e, se o id ainda pertencer a uma
     * foto real deste imóvel, o alerta vira vinculado (foto_id preenchido,
     * rótulo removido do texto); se o id não existir mais (foto removida)
     * ou não houver padrão nenhum, vira alerta geral — o rótulo bruto NUNCA
     * aparece na mensagem apresentada, em nenhum dos dois casos.
     *
     * @return array<int, array{foto_id: ?int, mensagem: string}>
     */
    public function getAlertasFotosNormalizadosAttribute(): array
    {
        $idsFotos = null; // calculado sob demanda (só se houver alerta em string) pra não gastar query à toa no caso comum (formato novo).

        return collect($this->alertas_fotos ?? [])
            ->map(function ($alerta) use (&$idsFotos) {
                if (is_string($alerta)) {
                    $idsFotos ??= $this->fotos()->pluck('id')->all();

                    return $this->normalizarAlertaLegadoEmString($alerta, $idsFotos);
                }

                if (! is_array($alerta)) {
                    return null;
                }

                $fotoId = $alerta['foto_id'] ?? null;

                return [
                    'foto_id' => is_numeric($fotoId) ? (int) $fotoId : null,
                    'mensagem' => (string) ($alerta['mensagem'] ?? ''),
                ];
            })
            ->filter(fn ($alerta) => $alerta !== null && $alerta['mensagem'] !== '')
            ->values()
            ->all();
    }

    /**
     * @param  int[]  $idsFotosValidos
     * @return array{foto_id: ?int, mensagem: string}
     */
    private function normalizarAlertaLegadoEmString(string $alerta, array $idsFotosValidos): array
    {
        $fotoId = null;

        if (preg_match('/foto\s*id\s*=\s*(\d+)/i', $alerta, $match)) {
            $idEncontrado = (int) $match[1];

            if (in_array($idEncontrado, $idsFotosValidos, true)) {
                $fotoId = $idEncontrado;
            }

            // Remove o rótulo bruto do texto de qualquer forma — vinculado
            // ou não, o id interno nunca pode sobrar na mensagem exibida.
            $alerta = trim((string) preg_replace('/foto\s*id\s*=\s*\d+\s*[:,]?\s*/i', '', $alerta));
        }

        return ['foto_id' => $fotoId, 'mensagem' => $alerta];
    }

    /**
     * Anúncio publicado (fotos públicas). Status configurável em
     * config/fotos.php; o padrão é só "propagado".
     */
    public function estaPublicado(): bool
    {
        return in_array($this->status_propagacao, (array) config('fotos.status_publicados', ['propagado']), true);
    }

    public function fotos(): HasMany
    {
        return $this->hasMany(ImovelStagingFoto::class)->orderBy('ordem');
    }

    /** Vídeos e tour virtual (cadastrados pelo administrador), na ordem definida. */
    public function links(): HasMany
    {
        return $this->hasMany(ImovelStagingLink::class)->orderBy('ordem')->orderBy('id');
    }

    /**
     * Todas as tentativas de edição de foto (de QUALQUER foto) deste
     * imóvel — usado por EdicaoFotoCotaService para o limite "por imóvel".
     */
    public function edicoesFotos(): HasManyThrough
    {
        return $this->hasManyThrough(ImovelStagingFotoEdicao::class, ImovelStagingFoto::class);
    }

    /**
     * Invalida o resultado EXCLUSIVAMENTE fotográfico de uma análise já
     * feita — usado tanto quando o conjunto de fotos muda (upload/remoção,
     * via ImovelStagingFotoController) quanto quando uma edição de foto é
     * aprovada (o conteúdo visual ativo mudou, via
     * ImovelStagingFotoEdicaoController): em ambos os casos o resultado
     * anterior pode não refletir mais o que está nas fotos. Nunca toca
     * foto_capa_id — a escolha manual do corretor sobrevive, só a sugestão
     * automática é invalidada.
     */
    public function invalidarAnaliseFotografica(): void
    {
        if ($this->fotos_analisadas_em === null) {
            return;
        }

        $this->update([
            'fotos_analisadas_em' => null,
            'diferenciais_fotos' => [],
            'diferenciais_outros_fotos' => [],
            'observacoes_visuais' => [],
            'alertas_fotos' => [],
            'foto_capa_sugerida_id' => null,
            'foto_capa_motivo' => null,
        ]);
    }

    /**
     * Recomendação da IA — pode divergir da foto de capa efetivamente ativa
     * (fotoCapa()) sempre que o corretor já tiver escolhido manualmente.
     */
    public function fotoCapaSugerida(): BelongsTo
    {
        return $this->belongsTo(ImovelStagingFoto::class, 'foto_capa_sugerida_id');
    }

    /**
     * Foto de capa efetivamente ativa do imóvel. Definida automaticamente a
     * partir da sugestão da IA na primeira vez (quando null); depois disso só
     * muda por escolha manual do corretor via endpoint próprio.
     */
    public function fotoCapa(): BelongsTo
    {
        return $this->belongsTo(ImovelStagingFoto::class, 'foto_capa_id');
    }
}
