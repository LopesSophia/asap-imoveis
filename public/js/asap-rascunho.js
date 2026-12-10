/*
 * ASAP — lógica PURA (sem DOM) de rascunho/restauração e do polling da
 * descrição. Fica num arquivo separado de resources/views/asap.blade.php
 * de propósito: assim é testável com `node --test tests/js` sem navegador.
 *
 * Exposto como window.AsapRascunho (no navegador) / globalThis.AsapRascunho
 * (nos testes) — sem build, sem bundler.
 */
(function (global) {
    'use strict';

    const STATUS_EM_ANDAMENTO = ['pendente', 'processando'];
    const CHAVE_ID_ATIVO = 'asap.imovelStagingId';
    const PREFIXO_CHAVE_ETAPA = 'asap.etapa.';
    const ETAPAS_VALIDAS = ['screen-captura', 'screen-revisao', 'screen-fotos', 'screen-revisao-final', 'screen-revisar-fotos', 'screen-sucesso'];

    function comoTexto(valor) {
        if (valor === null || valor === undefined) return '';
        return String(valor);
    }

    function vazio(valor) {
        return comoTexto(valor).trim() === '';
    }

    /**
     * Decide o que fazer com uma resposta de status da descrição (do
     * polling GET .../status-descricao, do POST .../gerar-titulo-descricao
     * ou do GET completo do staging).
     *
     * Regra de ouro: só preenche um campo que está VAZIO na tela — texto
     * digitado pelo corretor nunca é sobrescrito. Depois que o campo da
     * descrição tem conteúdo (da IA ou humano), não há mais nada a
     * aguardar: o polling para, seja qual for o status.
     *
     * @param {{titulo: string, descricao: string}} estadoTela valores atuais dos campos
     * @param {object} dados resposta do backend
     * @returns {{titulo: ?string, descricao: ?string, exibir: 'nada'|'gerando'|'erro', erro: ?string, continuarPolling: boolean}}
     */
    function decidirDescricao(estadoTela, dados) {
        dados = dados || {};
        const decisao = { titulo: null, descricao: null, exibir: 'nada', erro: null, continuarPolling: false };

        if (vazio(estadoTela.titulo) && !vazio(dados.titulo_site)) {
            decisao.titulo = comoTexto(dados.titulo_site);
        }

        if (vazio(estadoTela.descricao) && !vazio(dados.descricao_gerada)) {
            decisao.descricao = comoTexto(dados.descricao_gerada);
        }

        const descricaoResultante = decisao.descricao !== null ? decisao.descricao : estadoTela.descricao;
        if (!vazio(descricaoResultante)) {
            return decisao;
        }

        const status = dados.descricao_geracao_status;

        if (STATUS_EM_ANDAMENTO.includes(status)) {
            decisao.exibir = 'gerando';
            decisao.continuarPolling = true;
            return decisao;
        }

        if (status === 'erro') {
            decisao.exibir = 'erro';
            decisao.erro = dados.descricao_geracao_erro || null;
        }

        // "concluida" (ou null/desconhecido) sem texto: nada mais a aguardar.
        return decisao;
    }

    /**
     * "Gerar descrição novamente": a descrição atual fica na tela (e no
     * banco) enquanto a nova é gerada. Diferente de decidirDescricao, aqui
     * o resultado CONCLUÍDO substitui título e descrição — o corretor pediu
     * expressamente. Em erro, nada é substituído e o motivo real aparece.
     *
     * @param {object} dados resposta do backend (POST de geração ou GET de status)
     * @returns {{titulo: ?string, descricao: ?string, exibir: 'nada'|'gerando'|'erro', erro: ?string, continuarPolling: boolean}}
     */
    function decidirRegeneracao(dados) {
        dados = dados || {};
        const decisao = { titulo: null, descricao: null, exibir: 'nada', erro: null, continuarPolling: false };
        const status = dados.descricao_geracao_status;

        if (STATUS_EM_ANDAMENTO.includes(status)) {
            decisao.exibir = 'gerando';
            decisao.continuarPolling = true;
            return decisao;
        }

        if (status === 'erro') {
            decisao.exibir = 'erro';
            decisao.erro = comoTexto(dados.descricao_geracao_erro).trim() || 'Não foi possível gerar a descrição.';
            return decisao;
        }

        if (status === 'concluida' && !vazio(dados.descricao_gerada)) {
            decisao.descricao = comoTexto(dados.descricao_gerada);
            if (!vazio(dados.titulo_site)) decisao.titulo = comoTexto(dados.titulo_site);
        }

        return decisao;
    }

    /**
     * Concluir exige descrição: vazia (ou só espaços) nunca segue para o
     * backend — que também recusa.
     */
    function podeConcluir(descricao) {
        return !vazio(descricao);
    }

    /**
     * Polling com cancelamento seguro. Cada iniciar() invalida qualquer
     * ciclo anterior — inclusive uma requisição que já estava EM VOO: a
     * resposta dela é descartada ao chegar (nunca reagenda um segundo
     * ciclo paralelo nem ressuscita um polling já parado).
     *
     * Uma consulta que nunca responde (servidor travado, conexão pendurada)
     * é abandonada após tempoLimiteMs e tratada como falha transitória —
     * sem isso o ciclo ficava preso para sempre e a tela nunca saía de
     * "Gerando descrição...", mesmo com o backend já em "erro".
     *
     * @param {{consultar: function(): Promise<?object>, aoReceber: function(object): boolean, intervaloMs?: number, tempoLimiteMs?: number, agendar?: function, cancelar?: function}} opcoes
     *   consultar: devolve os dados (ou null em falha transitória — tenta de novo)
     *   aoReceber: aplica os dados e devolve true para continuar consultando
     */
    function criarPolling(opcoes) {
        const intervaloMs = opcoes.intervaloMs ?? 3000;
        const tempoLimiteMs = opcoes.tempoLimiteMs ?? 15000;
        const agendar = opcoes.agendar || ((fn, ms) => setTimeout(fn, ms));
        const cancelar = opcoes.cancelar || ((id) => clearTimeout(id));

        let timer = null;
        let geracao = 0;
        let ativo = false;

        function limparTimer() {
            if (timer !== null) {
                cancelar(timer);
                timer = null;
            }
        }

        function parar() {
            ativo = false;
            geracao++;
            limparTimer();
        }

        function agendarTick(minhaGeracao, atrasoMs) {
            timer = agendar(() => tick(minhaGeracao), atrasoMs);
        }

        async function tick(minhaGeracao) {
            timer = null;
            if (!ativo || minhaGeracao !== geracao) return;

            let dados = null;
            let timerLimite = null;
            try {
                dados = await Promise.race([
                    new Promise((resolve) => resolve(opcoes.consultar())),
                    new Promise((resolve) => { timerLimite = agendar(() => resolve(null), tempoLimiteMs); }),
                ]);
            } catch (e) {
                dados = null;
            } finally {
                if (timerLimite !== null) cancelar(timerLimite);
            }

            // Cancelado (ou reiniciado) enquanto a requisição estava em voo.
            if (!ativo || minhaGeracao !== geracao) return;

            if (dados) {
                let continuar = false;
                try {
                    continuar = opcoes.aoReceber(dados) === true;
                } catch (e) {
                    // Falha ao aplicar na tela nunca pode matar o polling em
                    // silêncio deixando "Gerando descrição..." pra sempre.
                    continuar = true;
                }
                if (!continuar) {
                    ativo = false;
                    return;
                }
            }

            if (ativo && minhaGeracao === geracao) {
                agendarTick(minhaGeracao, intervaloMs);
            }
        }

        function iniciar(imediato) {
            parar();
            ativo = true;
            agendarTick(++geracao, imediato ? 0 : intervaloMs);
        }

        /** Consulta já (ex.: aba voltou a ficar visível), sem duplicar ciclos. */
        function verificarAgora() {
            if (ativo) iniciar(true);
        }

        return {
            iniciar,
            parar,
            verificarAgora,
            get ativo() { return ativo; },
        };
    }

    // ---- Persistência do rascunho ativo (URL + localStorage) ----

    function lerStorage(storage, chave) {
        try {
            return storage ? storage.getItem(chave) : null;
        } catch (e) {
            return null;
        }
    }

    function gravarStorage(storage, chave, valor) {
        try {
            if (!storage) return;
            if (valor === null || valor === undefined) {
                storage.removeItem(chave);
            } else {
                storage.setItem(chave, String(valor));
            }
        } catch (e) {
            // Modo privado/armazenamento bloqueado: a URL continua valendo.
        }
    }

    function idValido(valor) {
        return /^[1-9]\d*$/.test(comoTexto(valor).trim()) ? Number(valor) : null;
    }

    function lerIdDaUrl(search) {
        try {
            return idValido(new URLSearchParams(search || '').get('staging'));
        } catch (e) {
            return null;
        }
    }

    /**
     * URL (?staging=18) tem prioridade — é o link explícito para reabrir
     * um cadastro; senão, o último rascunho ativo deste navegador.
     */
    function resolverIdRascunho(search, storage) {
        const daUrl = lerIdDaUrl(search);
        if (daUrl !== null) return { id: daUrl, origem: 'url' };

        const salvo = idValido(lerStorage(storage, CHAVE_ID_ATIVO));
        if (salvo !== null) return { id: salvo, origem: 'storage' };

        return { id: null, origem: null };
    }

    function urlComStaging(href, id) {
        const url = new URL(href);
        if (id === null || id === undefined) {
            url.searchParams.delete('staging');
        } else {
            url.searchParams.set('staging', String(id));
        }
        return url.toString();
    }

    function lembrarRascunhoAtivo(storage, id) {
        gravarStorage(storage, CHAVE_ID_ATIVO, id);
    }

    function esquecerRascunhoAtivo(storage, id) {
        gravarStorage(storage, CHAVE_ID_ATIVO, null);
        if (id) gravarStorage(storage, PREFIXO_CHAVE_ETAPA + id, null);
    }

    function lembrarEtapa(storage, id, etapa) {
        if (!id || !ETAPAS_VALIDAS.includes(etapa)) return;
        gravarStorage(storage, PREFIXO_CHAVE_ETAPA + id, etapa);
    }

    function lerEtapa(storage, id) {
        return lerStorage(storage, PREFIXO_CHAVE_ETAPA + id);
    }

    /**
     * Etapa em que a tela deve reabrir. A etapa lembrada só é usada se
     * ainda fizer sentido com o estado REAL do backend (ex.: revisão final
     * exige análise de fotos válida — se uma foto mudou depois, volta pra
     * etapa de fotos).
     */
    function etapaParaRestaurar(staging, etapaLembrada) {
        const analisado = !!staging.fotos_analisadas_em;

        // Relatório já gerado: reabre nele, salvo se o corretor voltou à
        // revisão de fotos para ajustar algo (depois gera o relatório de novo).
        if (staging.status_propagacao && staging.status_propagacao !== 'rascunho') {
            return etapaLembrada === 'screen-revisar-fotos' && analisado ? 'screen-revisar-fotos' : 'screen-sucesso';
        }

        // A captura (texto livre) não é persistida — um rascunho que já
        // existe reabre, no mínimo, na revisão dos dados.
        if (etapaLembrada === 'screen-captura' || etapaLembrada === 'screen-revisao') return 'screen-revisao';
        if (etapaLembrada === 'screen-fotos') return 'screen-fotos';
        if (etapaLembrada === 'screen-revisao-final' && analisado) return 'screen-revisao-final';
        if (etapaLembrada === 'screen-revisar-fotos' && analisado) return 'screen-revisar-fotos';

        return analisado ? 'screen-revisao-final' : 'screen-fotos';
    }

    /**
     * Plano de restauração — leitura pura, nunca pede geração nova.
     * "retomarPolling" só quando a descrição está vazia e o backend diz que
     * um job JÁ está cuidando dela (pendente/processando).
     */
    function planoRestauracao(staging, etapaLembrada) {
        const descricaoVazia = vazio(staging.descricao_gerada);
        return {
            etapa: etapaParaRestaurar(staging, etapaLembrada),
            retomarPolling: descricaoVazia && STATUS_EM_ANDAMENTO.includes(staging.descricao_geracao_status),
            dispararGeracao: false,
            dispararAnalise: false,
        };
    }

    /**
     * Título e descrição só vão no PUT quando o CORRETOR mexeu neles. O
     * conteúdo gerado pela IA mora no backend e a tela só o espelha —
     * mandar o valor da tela sem edição humana poderia apagar (com null)
     * uma descrição que o job acabou de gravar e que o polling ainda não
     * trouxe para a tela.
     */
    function aplicarCamposEditaveis(payload, valoresTela, editados) {
        const resultado = { ...payload };
        ['titulo_site', 'descricao_gerada'].forEach((campo) => {
            if (editados[campo]) {
                resultado[campo] = vazio(valoresTela[campo]) ? null : comoTexto(valoresTela[campo]).trim();
            } else {
                delete resultado[campo];
            }
        });
        return resultado;
    }

    /**
     * Valor do select "Estado de conservação" (fonte canônica). O toggle
     * legado "Reformado?" não existe mais na tela: um registro antigo com
     * estado_conservacao nulo e reformado = true aparece como "reformado";
     * se estado_conservacao estiver preenchido, reformado é ignorado.
     */
    function estadoConservacaoParaTela(dados) {
        dados = dados || {};
        if (!vazio(dados.estado_conservacao)) return comoTexto(dados.estado_conservacao);
        return dados.reformado === true || dados.reformado === 1 || dados.reformado === '1' ? 'reformado' : '';
    }

    /**
     * Condição da mobília: três opções distintas e mutuamente exclusivas
     * (o valor '' = "Não informado"). Nunca é presumida.
     */
    const CONDICOES_MOBILIA = ['mobiliado', 'semimobiliado', 'sem_mobilia'];

    function condicaoMobiliaValida(valor) {
        return CONDICOES_MOBILIA.includes(valor) ? valor : '';
    }

    /**
     * Valor do grupo "Condição da mobília" ao preencher a tela.
     *
     *  - origem 'rascunho' (reabrir/F5): restaura exatamente a condição
     *    salva. Registro antigo sem condição canônica fica SEM seleção —
     *    nunca vira "Sem mobília" por presunção — e, se tinha o booleano
     *    legado preenchido, pede revisão.
     *  - origem 'extracao': uma escolha humana já feita na tela
     *    (escolhaHumana) prevalece sobre a extração automática.
     *
     * @returns {{valor: string, revisar: boolean}}
     */
    function condicaoMobiliaParaTela(dados, opcoes) {
        dados = dados || {};
        opcoes = opcoes || {};
        const humana = condicaoMobiliaValida(opcoes.escolhaHumana);
        if (opcoes.origem === 'extracao' && humana) {
            return { valor: humana, revisar: false };
        }
        const canonica = condicaoMobiliaValida(dados.condicao_mobilia);
        if (canonica) {
            return { valor: canonica, revisar: false };
        }
        const legado = dados.mobiliado;
        return { valor: '', revisar: opcoes.origem !== 'extracao' && legado !== null && legado !== undefined };
    }

    /**
     * Seleção ÚNICA num grupo de opções (.toggle-opcao): marca só a opção
     * com o valor pedido e desmarca todas as outras. Valor desconhecido
     * cai em '' ("Não informado").
     */
    function aplicarEscolhaUnica(grupo, valor) {
        const opcoes = [...grupo.querySelectorAll('.toggle-opcao')];
        const alvo = opcoes.some((o) => o.dataset.valor === valor) ? valor : '';
        grupo.dataset.value = alvo;
        opcoes.forEach((o) => {
            const selecionada = o.dataset.valor === alvo;
            o.classList.toggle('selecionada', selecionada);
            if (o.setAttribute) o.setAttribute('aria-checked', selecionada ? 'true' : 'false');
        });
        return alvo;
    }

    /** Valor do grupo de opção única: null quando "Não informado". */
    function valorEscolha(grupo) {
        const v = grupo && grupo.dataset ? grupo.dataset.value : '';
        return v === '' || v === undefined || v === null ? null : v;
    }

    function urlStaging(base, id) {
        return id ? `${base}/${id}` : base;
    }

    /**
     * PUT (staging existente) ou POST (novo). Lança um erro com
     * `resposta` (Response original, corpo intacto para quem precisar
     * ler os erros de validação) quando o HTTP não é 2xx; erro de rede
     * propaga como veio.
     */
    async function enviarRascunho({ fetch: fetchFn, base, id, payload, keepalive }) {
        const resposta = await fetchFn(urlStaging(base, id), {
            method: id ? 'PUT' : 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(payload),
            keepalive: !!keepalive,
        });
        if (!resposta.ok) {
            const erro = new Error('salvar_rascunho_falhou');
            erro.resposta = resposta;
            throw erro;
        }
        return resposta.json();
    }

    /**
     * Texto para o corretor quando o salvamento falha — sempre o motivo
     * REAL: mensagens de validação (422), status do servidor (5xx) ou
     * falta de conexão. Lê um clone da resposta (o corpo original
     * continua disponível).
     */
    async function descreverFalhaSalvamento(erro) {
        const resposta = erro && erro.resposta;
        if (!resposta) {
            return 'Não salvo: sem conexão com o servidor. Tente novamente.';
        }
        let corpo = {};
        try {
            corpo = await (resposta.clone ? resposta.clone() : resposta).json();
        } catch (e) {
            corpo = {};
        }
        if (resposta.status === 422) {
            const mensagens = corpo && corpo.errors
                ? Object.values(corpo.errors).flat().filter(Boolean)
                : [];
            const detalhe = mensagens.length ? mensagens.join(' ') : (corpo.message || 'dados inválidos');
            return `Não salvo (verifique os campos): ${detalhe}`;
        }
        const detalhe = corpo && corpo.message ? `: ${corpo.message}` : '';
        return `Não salvo: erro no servidor (HTTP ${resposta.status})${detalhe}. Tente novamente.`;
    }

    /**
     * Salvamento automático com debounce e indicador honesto:
     * "salvando..." → "alterações salvas" (só após HTTP 2xx) ou a
     * mensagem real do erro, com nova tentativa disponível
     * (tentarNovamente ou a próxima edição).
     *
     * @param {{salvar: function(): Promise, aoMudarStatus: function({tipo: string, texto: string}), atrasoMs?: number, agendar?: function, cancelar?: function}} opcoes
     */
    function criarAutosave(opcoes) {
        const agendar = opcoes.agendar || setTimeout;
        const cancelarTimer = opcoes.cancelar || clearTimeout;
        const atrasoMs = opcoes.atrasoMs ?? 1500;
        let timer = null;
        let pendente = false;

        function cancelar() {
            if (timer) {
                cancelarTimer(timer);
                timer = null;
            }
        }

        async function salvarAgora() {
            cancelar();
            opcoes.aoMudarStatus({ tipo: 'salvando', texto: 'salvando...' });
            try {
                await opcoes.salvar();
                pendente = false;
                opcoes.aoMudarStatus({ tipo: 'salvo', texto: 'alterações salvas' });
                return true;
            } catch (erro) {
                pendente = true;
                opcoes.aoMudarStatus({ tipo: 'erro', texto: await descreverFalhaSalvamento(erro) });
                return false;
            }
        }

        function registrar() {
            pendente = true;
            opcoes.aoMudarStatus({ tipo: 'salvando', texto: 'salvando...' });
            cancelar();
            timer = agendar(() => {
                timer = null;
                return salvarAgora();
            }, atrasoMs);
        }

        return {
            registrar,
            tentarNovamente: salvarAgora,
            cancelar,
            get pendente() { return pendente; },
            set pendente(v) { pendente = !!v; },
        };
    }

    /**
     * Pontos de revisão da descrição salva (validador do backend, sem IA):
     * "Descrição gerada. Revise os pontos abaixo antes de concluir." + lista.
     * Sem pontos (ou sem campo na resposta) → nada é exibido. Geração em
     * andamento nunca mostra pontos antigos.
     */
    function decidirRevisaoDescricao(dados) {
        const revisao = dados && typeof dados === 'object' ? dados.revisao_descricao : null;
        const emAndamento = dados && STATUS_EM_ANDAMENTO.includes(dados.descricao_geracao_status);
        const pontos = revisao && Array.isArray(revisao.pontos)
            ? revisao.pontos.map((p) => comoTexto(p).trim()).filter(Boolean)
            : [];
        if (emAndamento || pontos.length === 0) {
            return { visivel: false, mensagem: '', pontos: [] };
        }
        return {
            visivel: true,
            mensagem: comoTexto(revisao.mensagem).trim() || 'Descrição gerada. Revise os pontos abaixo antes de concluir.',
            pontos,
        };
    }

    // ---- Importação de ficha técnica em PDF ----
    const MENSAGEM_FICHA_ILEGIVEL = 'Não foi possível ler esta ficha automaticamente. Preencha os dados manualmente.';
    const MENSAGEM_FICHA_ERRO_SERVIDOR = 'Erro no servidor ao importar a ficha. Tente novamente ou preencha os dados manualmente.';
    const MENSAGEM_FICHA_SEM_CONEXAO = 'Não foi possível conectar ao servidor para importar a ficha. Verifique a conexão e tente novamente.';
    const MENSAGEM_SEM_FOTOS = 'Fotos ainda não adicionadas';

    /**
     * Interpreta a resposta de POST /api/importar-ficha-tecnica. Sucesso
     * traz os dados que PREENCHEM o formulário de revisão (nada foi salvo
     * ainda); qualquer falha devolve uma mensagem simples e nenhum dado —
     * o corretor segue preenchendo à mão.
     */
    function resultadoImportacaoFicha(status, corpo) {
        const dados = corpo && typeof corpo === 'object' ? corpo : {};
        if (status === 200 && dados.dados && typeof dados.dados === 'object') {
            return {
                ok: true,
                mensagem: comoTexto(dados.message).trim(),
                dados: dados.dados,
                camposAusentes: Array.isArray(dados.campos_ausentes) ? dados.campos_ausentes : [],
            };
        }
        const mensagem = comoTexto(dados.message).trim();
        // 422 = a própria ficha (não é PDF, ilegível...): mensagem do servidor.
        // Erro do servidor ou de rede NÃO é "ficha ilegível" — dizer isso
        // esconderia a causa real (ex.: extensão do PHP ausente).
        let mensagemFalha = MENSAGEM_FICHA_ILEGIVEL;
        if (status === 422 && mensagem) mensagemFalha = mensagem;
        else if (status === 0) mensagemFalha = MENSAGEM_FICHA_SEM_CONEXAO;
        else if (status >= 500) mensagemFalha = MENSAGEM_FICHA_ERRO_SERVIDOR;
        return {
            ok: false,
            mensagem: mensagemFalha,
            dados: null,
            camposAusentes: [],
        };
    }

    /**
     * Ano de construção informado na ficha (campo da revisão): só entra no
     * payload quando há um ano válido — campo vazio nunca apaga um ano já
     * salvo (ex.: o encontrado pelo enriquecimento).
     */
    function aplicarAnoConstrucao(payload, valorTela) {
        const texto = comoTexto(valorTela).trim();
        if (!/^\d{4}$/.test(texto)) return payload;
        return { ...payload, ano_construcao: Number(texto) };
    }

    function avisoFotos(total) {
        return Number(total) > 0 ? '' : MENSAGEM_SEM_FOTOS;
    }

    global.AsapRascunho = {
        resultadoImportacaoFicha,
        aplicarAnoConstrucao,
        avisoFotos,
        MENSAGEM_FICHA_ILEGIVEL,
        MENSAGEM_FICHA_ERRO_SERVIDOR,
        MENSAGEM_FICHA_SEM_CONEXAO,
        MENSAGEM_SEM_FOTOS,
        decidirRegeneracao,
        decidirRevisaoDescricao,
        podeConcluir,
        STATUS_EM_ANDAMENTO,
        valorEscolha,
        urlStaging,
        enviarRascunho,
        descreverFalhaSalvamento,
        criarAutosave,
        CONDICOES_MOBILIA,
        condicaoMobiliaParaTela,
        aplicarEscolhaUnica,
        estadoConservacaoParaTela,
        CHAVE_ID_ATIVO,
        decidirDescricao,
        criarPolling,
        resolverIdRascunho,
        lerIdDaUrl,
        urlComStaging,
        lembrarRascunhoAtivo,
        esquecerRascunhoAtivo,
        lembrarEtapa,
        lerEtapa,
        etapaParaRestaurar,
        planoRestauracao,
        aplicarCamposEditaveis,
    };
})(typeof window !== 'undefined' ? window : globalThis);
