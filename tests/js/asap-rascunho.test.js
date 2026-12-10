// Regressão do polling da descrição e da restauração de rascunho (F5).
// Rodar: node --test tests/js
import { test } from 'node:test';
import assert from 'node:assert/strict';

await import('../../public/js/asap-rascunho.js');
const R = globalThis.AsapRascunho;

const DESCRICAO_IA = 'Apartamento de 36 m² no Tatuapé...'.padEnd(4460, '.');

/** Relógio manual: controla setTimeout/clearTimeout do polling. */
function relogioFalso() {
    let seq = 0;
    const pendentes = new Map();
    return {
        agendar: (fn, ms) => { const id = ++seq; pendentes.set(id, { fn, ms }); return id; },
        cancelar: (id) => { pendentes.delete(id); },
        get pendentes() { return pendentes.size; },
        async disparar() {
            const [id, item] = pendentes.entries().next().value ?? [];
            if (!item) return false;
            pendentes.delete(id);
            await item.fn();
            return true;
        },
    };
}

function armazenamentoFalso(inicial = {}) {
    const dados = new Map(Object.entries(inicial));
    return {
        getItem: (k) => (dados.has(k) ? dados.get(k) : null),
        setItem: (k, v) => dados.set(k, String(v)),
        removeItem: (k) => dados.delete(k),
        dados,
    };
}

// ---------------------------------------------------------------------
// 1. Polling concluído preenche a descrição
// ---------------------------------------------------------------------

test('status "concluida" preenche título e descrição vazios e remove "Gerando descrição..."', () => {
    const decisao = R.decidirDescricao({ titulo: '', descricao: '' }, {
        titulo_site: 'Apartamento 36 m², 1 quarto, locação Tatuapé',
        descricao_gerada: DESCRICAO_IA,
        descricao_geracao_status: 'concluida',
    });

    assert.equal(decisao.titulo, 'Apartamento 36 m², 1 quarto, locação Tatuapé');
    assert.equal(decisao.descricao, DESCRICAO_IA);
    assert.equal(decisao.exibir, 'nada');
    assert.equal(decisao.continuarPolling, false);
});

test('status "pendente"/"processando" sem texto mantém "Gerando descrição..." e continua o polling', () => {
    for (const status of ['pendente', 'processando']) {
        const decisao = R.decidirDescricao({ titulo: 'T', descricao: '' }, { descricao_geracao_status: status });
        assert.equal(decisao.exibir, 'gerando');
        assert.equal(decisao.continuarPolling, true);
    }
});

test('status "erro" para o polling e expõe a mensagem', () => {
    const decisao = R.decidirDescricao({ titulo: '', descricao: '' }, {
        descricao_geracao_status: 'erro',
        descricao_geracao_erro: 'Falhou.',
    });
    assert.equal(decisao.exibir, 'erro');
    assert.equal(decisao.erro, 'Falhou.');
    assert.equal(decisao.continuarPolling, false);
});

// ---------------------------------------------------------------------
// 2. Polling para depois da conclusão
// ---------------------------------------------------------------------

test('polling consulta até "concluida", aplica o texto e não agenda mais nada', async () => {
    const relogio = relogioFalso();
    const respostas = [
        { descricao_geracao_status: 'pendente', descricao_gerada: null },
        null, // falha transitória (HTTP 500) — não pode matar o polling
        { descricao_geracao_status: 'processando', descricao_gerada: null },
        { descricao_geracao_status: 'concluida', descricao_gerada: DESCRICAO_IA, titulo_site: 'T' },
    ];
    let consultas = 0;
    const tela = { titulo: '', descricao: '' };

    const polling = R.criarPolling({
        agendar: relogio.agendar,
        cancelar: relogio.cancelar,
        consultar: async () => respostas[consultas++] ?? assert.fail('consultou depois de concluir'),
        aoReceber: (dados) => {
            const d = R.decidirDescricao(tela, dados);
            if (d.titulo !== null) tela.titulo = d.titulo;
            if (d.descricao !== null) tela.descricao = d.descricao;
            tela.exibir = d.exibir;
            return d.continuarPolling;
        },
    });

    polling.iniciar();
    while (await relogio.disparar()) { /* executa todos os ciclos agendados */ }

    assert.equal(consultas, 4);
    assert.equal(tela.descricao, DESCRICAO_IA);
    assert.equal(tela.exibir, 'nada');
    assert.equal(polling.ativo, false);
    assert.equal(relogio.pendentes, 0);
});

test('resposta de requisição em voo é descartada se o polling foi parado/reiniciado', async () => {
    const relogio = relogioFalso();
    let liberar;
    let aplicados = 0;
    const polling = R.criarPolling({
        agendar: relogio.agendar,
        cancelar: relogio.cancelar,
        consultar: () => new Promise((resolve) => { liberar = resolve; }),
        aoReceber: () => { aplicados++; return true; },
    });

    polling.iniciar();
    const emVoo = relogio.disparar();
    polling.parar();
    liberar({ descricao_geracao_status: 'pendente' });
    await emVoo;

    assert.equal(aplicados, 0);
    assert.equal(relogio.pendentes, 0, 'nunca ressuscita um polling parado');
});

test('erro ao aplicar na tela não mata o polling em silêncio', async () => {
    const relogio = relogioFalso();
    let chamadas = 0;
    const polling = R.criarPolling({
        agendar: relogio.agendar,
        cancelar: relogio.cancelar,
        consultar: async () => ({ descricao_geracao_status: 'pendente' }),
        aoReceber: () => { chamadas++; if (chamadas === 1) throw new Error('DOM'); return false; },
    });

    polling.iniciar();
    await relogio.disparar();
    assert.equal(polling.ativo, true);
    await relogio.disparar();
    assert.equal(polling.ativo, false);
});

// ---------------------------------------------------------------------
// 3. Descrição humana nunca é sobrescrita
// ---------------------------------------------------------------------

test('texto digitado pelo corretor nunca é sobrescrito pelo resultado da IA', () => {
    const decisao = R.decidirDescricao(
        { titulo: 'Título do corretor', descricao: 'Descrição escrita pelo corretor.' },
        { titulo_site: 'Título IA', descricao_gerada: DESCRICAO_IA, descricao_geracao_status: 'concluida' },
    );
    assert.equal(decisao.titulo, null);
    assert.equal(decisao.descricao, null);
    assert.equal(decisao.continuarPolling, false);
});

test('texto humano digitado durante a geração encerra a espera sem sobrescrever', () => {
    const decisao = R.decidirDescricao({ titulo: '', descricao: 'Comecei a escrever' }, { descricao_geracao_status: 'processando' });
    assert.equal(decisao.descricao, null);
    assert.equal(decisao.exibir, 'nada');
    assert.equal(decisao.continuarPolling, false);
});

test('PUT só envia título/descrição editados pelo corretor (nunca apaga o texto da IA com null)', () => {
    const base = { tipo_imovel: 'apartamento', titulo_site: null, descricao_gerada: null };

    const semEdicao = R.aplicarCamposEditaveis(base, { titulo_site: '', descricao_gerada: '' }, { titulo_site: false, descricao_gerada: false });
    assert.equal('titulo_site' in semEdicao, false);
    assert.equal('descricao_gerada' in semEdicao, false);

    const comEdicao = R.aplicarCamposEditaveis(base, { titulo_site: '', descricao_gerada: ' Texto humano ' }, { titulo_site: false, descricao_gerada: true });
    assert.equal(comEdicao.descricao_gerada, 'Texto humano');
    assert.equal('titulo_site' in comEdicao, false);

    const limpouDeProposito = R.aplicarCamposEditaveis(base, { titulo_site: '', descricao_gerada: '  ' }, { titulo_site: false, descricao_gerada: true });
    assert.equal(limpouDeProposito.descricao_gerada, null);
});

// ---------------------------------------------------------------------
// 4. Reload restaura o staging (ID, etapa) sem disparar geração
// ---------------------------------------------------------------------

test('ID do rascunho vem da URL (?staging=18) com prioridade sobre o localStorage', () => {
    const storage = armazenamentoFalso({ [R.CHAVE_ID_ATIVO]: '7' });
    assert.deepEqual(R.resolverIdRascunho('?staging=18', storage), { id: 18, origem: 'url' });
    assert.deepEqual(R.resolverIdRascunho('', storage), { id: 7, origem: 'storage' });
    assert.deepEqual(R.resolverIdRascunho('?staging=abc', armazenamentoFalso()), { id: null, origem: null });
    assert.deepEqual(R.resolverIdRascunho('?staging=0', armazenamentoFalso()), { id: null, origem: null });
});

test('localStorage indisponível (modo privado) não quebra a resolução do ID', () => {
    const quebrado = { getItem() { throw new Error('SecurityError'); }, setItem() { throw new Error('x'); }, removeItem() { throw new Error('x'); } };
    assert.deepEqual(R.resolverIdRascunho('?staging=18', quebrado), { id: 18, origem: 'url' });
    assert.deepEqual(R.resolverIdRascunho('', quebrado), { id: null, origem: null });
    R.lembrarRascunhoAtivo(quebrado, 18); // não lança
});

test('URL do rascunho ativo preserva outros parâmetros e pode ser limpa', () => {
    assert.equal(R.urlComStaging('http://localhost/asap-imoveis/public/asap?x=1', 18), 'http://localhost/asap-imoveis/public/asap?x=1&staging=18');
    assert.equal(R.urlComStaging('http://localhost/asap?staging=18', null), 'http://localhost/asap');
});

test('lembra e esquece rascunho ativo e etapa', () => {
    const storage = armazenamentoFalso();
    R.lembrarRascunhoAtivo(storage, 18);
    R.lembrarEtapa(storage, 18, 'screen-revisao-final');
    assert.equal(R.resolverIdRascunho('', storage).id, 18);
    assert.equal(R.lerEtapa(storage, 18), 'screen-revisao-final');

    R.esquecerRascunhoAtivo(storage, 18);
    assert.equal(R.resolverIdRascunho('', storage).id, null);
    assert.equal(R.lerEtapa(storage, 18), null);
});

const STAGING_18 = {
    id: 18,
    status_propagacao: 'rascunho',
    fotos_analisadas_em: '2026-11-11T12:04:47.000000Z',
    titulo_site: 'Apartamento 36 m², 1 quarto, locação Tatuapé',
    descricao_gerada: DESCRICAO_IA,
    descricao_geracao_status: 'concluida',
};

test('staging 18 (analisado, descrição concluída) reabre na revisão final, sem polling e sem geração', () => {
    const plano = R.planoRestauracao(STAGING_18, null);
    assert.deepEqual(plano, { etapa: 'screen-revisao-final', retomarPolling: false, dispararGeracao: false, dispararAnalise: false });
});

test('restauração com descrição ainda em andamento só retoma o polling — nunca dispara novo job', () => {
    const plano = R.planoRestauracao({ ...STAGING_18, descricao_gerada: null, descricao_geracao_status: 'processando' }, 'screen-revisao-final');
    assert.equal(plano.retomarPolling, true);
    assert.equal(plano.dispararGeracao, false);
    assert.equal(plano.dispararAnalise, false);
});

test('etapa lembrada é respeitada só quando coerente com o backend', () => {
    assert.equal(R.etapaParaRestaurar(STAGING_18, 'screen-fotos'), 'screen-fotos');
    assert.equal(R.etapaParaRestaurar(STAGING_18, 'screen-revisao'), 'screen-revisao');
    assert.equal(R.etapaParaRestaurar(STAGING_18, 'screen-captura'), 'screen-revisao');
    // Análise invalidada (foto mudou): revisão final não é mais válida.
    assert.equal(R.etapaParaRestaurar({ ...STAGING_18, fotos_analisadas_em: null }, 'screen-revisao-final'), 'screen-fotos');
    assert.equal(R.etapaParaRestaurar({ ...STAGING_18, fotos_analisadas_em: null }, null), 'screen-fotos');
    assert.equal(R.etapaParaRestaurar({ ...STAGING_18, status_propagacao: 'pendente' }, 'screen-fotos'), 'screen-sucesso');
    // Revisar fotos (antes do relatório final) e a volta do relatório para ela.
    assert.equal(R.etapaParaRestaurar(STAGING_18, 'screen-revisar-fotos'), 'screen-revisar-fotos');
    assert.equal(R.etapaParaRestaurar({ ...STAGING_18, fotos_analisadas_em: null }, 'screen-revisar-fotos'), 'screen-fotos');
    assert.equal(R.etapaParaRestaurar({ ...STAGING_18, status_propagacao: 'pendente' }, 'screen-revisar-fotos'), 'screen-revisar-fotos');
    assert.equal(R.etapaParaRestaurar({ ...STAGING_18, status_propagacao: 'pendente' }, 'screen-revisao-final'), 'screen-sucesso');
});

// ---------------------------------------------------------------------
// Regressão staging 18: a tela nunca fica em "Gerando descrição..."
// depois de o backend marcar "erro".
// ---------------------------------------------------------------------

test('polling sai de "Gerando descrição..." quando o status vira erro', async () => {
    const relogio = relogioFalso();
    const respostas = [
        { descricao_geracao_status: 'processando', descricao_gerada: null },
        { descricao_geracao_status: 'erro', descricao_gerada: null, descricao_geracao_erro: 'Não foi possível gerar a descrição no momento: o serviço não respondeu. Nenhum texto novo foi salvo. Tente novamente.' },
    ];
    let consultas = 0;
    const tela = { titulo: '', descricao: '', exibir: 'gerando', erro: null };

    const polling = R.criarPolling({
        agendar: relogio.agendar,
        cancelar: relogio.cancelar,
        consultar: async () => respostas[consultas++] ?? assert.fail('consultou depois do erro'),
        aoReceber: (dados) => {
            const d = R.decidirDescricao(tela, dados);
            tela.exibir = d.exibir;
            tela.erro = d.erro;
            return d.continuarPolling;
        },
    });

    polling.iniciar();
    while (await relogio.disparar()) { /* executa todos os ciclos */ }

    assert.equal(consultas, 2);
    assert.equal(tela.exibir, 'erro');
    // Motivo específico do servidor, exibido como veio (sem mensagem genérica).
    assert.equal(tela.erro, 'Não foi possível gerar a descrição no momento: o serviço não respondeu. Nenhum texto novo foi salvo. Tente novamente.');
    assert.doesNotMatch(tela.erro, /critérios de qualidade/);
    assert.equal(polling.ativo, false);
    assert.equal(relogio.pendentes, 0);
});

test('consulta pendurada é abandonada pelo tempo limite e o polling segue até o erro', async () => {
    const relogio = relogioFalso();
    let consultas = 0;
    const tela = { titulo: '', descricao: '', exibir: 'gerando' };

    const polling = R.criarPolling({
        agendar: relogio.agendar,
        cancelar: relogio.cancelar,
        tempoLimiteMs: 15000,
        consultar: () => {
            consultas++;
            if (consultas === 1) return new Promise(() => {}); // nunca responde
            return Promise.resolve({ descricao_geracao_status: 'erro', descricao_geracao_erro: 'Falhou.' });
        },
        aoReceber: (dados) => {
            const d = R.decidirDescricao(tela, dados);
            tela.exibir = d.exibir;
            return d.continuarPolling;
        },
    });

    polling.iniciar();
    const primeiroTick = relogio.disparar(); // fica preso na consulta
    await relogio.disparar(); // dispara o tempo limite
    await primeiroTick;
    assert.equal(polling.ativo, true, 'consulta pendurada não pode matar o ciclo');

    while (await relogio.disparar()) { /* próximo ciclo */ }

    assert.equal(consultas, 2);
    assert.equal(tela.exibir, 'erro');
    assert.equal(polling.ativo, false);
    assert.equal(relogio.pendentes, 0);
});

test('estado de conservação canônico prevalece sobre o booleano legado reformado', () => {
    assert.equal(R.estadoConservacaoParaTela({ estado_conservacao: 'novo', reformado: true }), 'novo');
    assert.equal(R.estadoConservacaoParaTela({ estado_conservacao: 'usado', reformado: 1 }), 'usado');
    assert.equal(R.estadoConservacaoParaTela({ estado_conservacao: null, reformado: true }), 'reformado');
    assert.equal(R.estadoConservacaoParaTela({ estado_conservacao: null, reformado: false }), '');
    assert.equal(R.estadoConservacaoParaTela({}), '');
});

// ---------------------------------------------------------------------
// Condição da mobília: Mobiliado / Semimobiliado / Sem mobília
// ---------------------------------------------------------------------

/** Grupo de opções falso, com a mesma API usada pela tela. */
function grupoFalso(valores) {
    const opcoes = valores.map((valor) => {
        const classes = new Set();
        const atributos = {};
        return {
            dataset: { valor },
            classList: {
                toggle: (c, ligar) => (ligar ? classes.add(c) : classes.delete(c)),
                contains: (c) => classes.has(c),
            },
            setAttribute: (k, v) => { atributos[k] = v; },
            atributos,
        };
    });
    return {
        dataset: { value: '' },
        opcoes,
        querySelectorAll: () => opcoes,
        selecionadas: () => opcoes.filter((o) => o.classList.contains('selecionada')).map((o) => o.dataset.valor),
    };
}

const OPCOES_MOBILIA = ['', 'mobiliado', 'semimobiliado', 'sem_mobilia'];

test('mobília: as três condições existem e são distintas', () => {
    assert.deepEqual(R.CONDICOES_MOBILIA, ['mobiliado', 'semimobiliado', 'sem_mobilia']);
});

test('mobília: somente uma opção fica selecionada', () => {
    const grupo = grupoFalso(OPCOES_MOBILIA);
    for (const valor of ['mobiliado', 'semimobiliado', 'sem_mobilia', '']) {
        assert.equal(R.aplicarEscolhaUnica(grupo, valor), valor);
        assert.deepEqual(grupo.selecionadas(), [valor]);
        assert.equal(grupo.dataset.value, valor);
        assert.equal(grupo.opcoes.filter((o) => o.atributos['aria-checked'] === 'true').length, 1);
    }
    // Valor desconhecido nunca marca nada além de "Não informado".
    assert.equal(R.aplicarEscolhaUnica(grupo, 'talvez'), '');
    assert.deepEqual(grupo.selecionadas(), ['']);
});

test('mobília: rascunho restaura exatamente a condição salva', () => {
    for (const condicao of ['mobiliado', 'semimobiliado', 'sem_mobilia']) {
        assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: condicao, mobiliado: condicao === 'mobiliado' }, { origem: 'rascunho' }), { valor: condicao, revisar: false });
    }
});

test('mobília: staging antigo desconhecido nunca vira "Sem mobília" e pede revisão', () => {
    assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: null, mobiliado: false }, { origem: 'rascunho' }), { valor: '', revisar: true });
    assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: null, mobiliado: true }, { origem: 'rascunho' }), { valor: '', revisar: true });
    assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: null, mobiliado: null }, { origem: 'rascunho' }), { valor: '', revisar: false });
    assert.deepEqual(R.condicaoMobiliaParaTela({}, { origem: 'rascunho' }), { valor: '', revisar: false });
});

test('mobília: escolha humana prevalece sobre a extração automática', () => {
    assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: 'mobiliado' }, { origem: 'extracao', escolhaHumana: 'semimobiliado' }), { valor: 'semimobiliado', revisar: false });
    assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: null }, { origem: 'extracao', escolhaHumana: 'sem_mobilia' }), { valor: 'sem_mobilia', revisar: false });
    // Sem escolha humana, a extração preenche.
    assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: 'semimobiliado' }, { origem: 'extracao', escolhaHumana: '' }), { valor: 'semimobiliado', revisar: false });
    assert.deepEqual(R.condicaoMobiliaParaTela({ condicao_mobilia: null }, { origem: 'extracao' }), { valor: '', revisar: false });
});

// ---------------------------------------------------------------------
// Salvamento da condição da mobília: clique → payload → PUT → indicador
// ---------------------------------------------------------------------

/** Resposta HTTP falsa com clone() e json(), como a do fetch. */
function respostaFalsa(status, corpo) {
    const r = {
        status,
        ok: status >= 200 && status < 300,
        json: async () => corpo,
        clone: () => respostaFalsa(status, corpo),
    };
    return r;
}

/** Monta o mesmo payload que a tela envia para a condição da mobília. */
function payloadDaTela(grupo, extras = {}) {
    return { corretor_id: 1, tipo_imovel: 'apartamento', ...extras, condicao_mobilia: R.valorEscolha(grupo) };
}

/** Tela mínima: grupo de mobília + autosave real com relógio manual. */
function telaDeMobilia({ respostas, search = '?staging=21' }) {
    const relogio = relogioFalso();
    const grupo = grupoFalso(OPCOES_MOBILIA);
    const chamadas = [];
    const statusVistos = [];
    const id = R.lerIdDaUrl(search);
    const fila = [...respostas];
    const fetchFalso = async (url, init) => {
        chamadas.push({ url, metodo: init.method, corpo: JSON.parse(init.body) });
        const proxima = fila.length > 1 ? fila.shift() : fila[0];
        if (proxima instanceof Error) throw proxima;
        return proxima;
    };
    const autosave = R.criarAutosave({
        salvar: () => R.enviarRascunho({ fetch: fetchFalso, base: '/api/imoveis-staging', id, payload: payloadDaTela(grupo) }),
        aoMudarStatus: (s) => statusVistos.push(s),
        agendar: relogio.agendar,
        cancelar: relogio.cancelar,
    });
    const clicar = (valor) => { R.aplicarEscolhaUnica(grupo, valor); autosave.registrar(); };
    return { relogio, grupo, chamadas, statusVistos, autosave, clicar, ultimoStatus: () => statusVistos[statusVistos.length - 1] };
}

for (const condicao of ['mobiliado', 'semimobiliado', 'sem_mobilia']) {
    test(`mobília: selecionar ${condicao} dispara o salvamento e envia condicao_mobilia=${condicao}`, async () => {
        const tela = telaDeMobilia({ respostas: [respostaFalsa(200, { id: 21, condicao_mobilia: condicao })] });

        tela.clicar(condicao);
        assert.deepEqual(tela.grupo.selecionadas(), [condicao]);
        assert.equal(tela.ultimoStatus().texto, 'salvando...');
        assert.equal(tela.chamadas.length, 0, 'debounce: ainda não enviou');

        await tela.relogio.disparar();

        assert.equal(tela.chamadas.length, 1);
        assert.equal(tela.chamadas[0].metodo, 'PUT');
        assert.equal(tela.chamadas[0].corpo.condicao_mobilia, condicao);
        // O booleano legado não é enviado: o backend o deriva.
        assert.equal('mobiliado' in tela.chamadas[0].corpo, false);
        assert.deepEqual(tela.ultimoStatus(), { tipo: 'salvo', texto: 'alterações salvas' });
        assert.equal(tela.autosave.pendente, false);
    });
}

test('mobília: o PUT usa o ID do staging da URL', async () => {
    const tela = telaDeMobilia({ respostas: [respostaFalsa(200, { id: 21 })], search: '?staging=21' });
    tela.clicar('semimobiliado');
    await tela.relogio.disparar();
    assert.equal(tela.chamadas[0].url, '/api/imoveis-staging/21');
    assert.equal(R.urlStaging('/api/imoveis-staging', null), '/api/imoveis-staging');
});

test('mobília: cliques seguidos geram um único PUT com a última opção', async () => {
    const tela = telaDeMobilia({ respostas: [respostaFalsa(200, { id: 21 })] });
    tela.clicar('mobiliado');
    tela.clicar('sem_mobilia');
    tela.clicar('semimobiliado');
    assert.equal(tela.relogio.pendentes, 1);
    await tela.relogio.disparar();
    assert.equal(tela.chamadas.length, 1);
    assert.equal(tela.chamadas[0].corpo.condicao_mobilia, 'semimobiliado');
    assert.deepEqual(tela.grupo.selecionadas(), ['semimobiliado']);
});

test('mobília: "alterações salvas" só aparece após HTTP 200', async () => {
    const tela = telaDeMobilia({ respostas: [respostaFalsa(200, { id: 21 })] });
    tela.clicar('semimobiliado');
    assert.notEqual(tela.ultimoStatus().texto, 'alterações salvas');
    await tela.relogio.disparar();
    assert.equal(tela.ultimoStatus().texto, 'alterações salvas');
});

test('mobília: resposta 422 exibe a mensagem de validação real', async () => {
    const tela = telaDeMobilia({ respostas: [respostaFalsa(422, { message: 'invalid', errors: { condicao_mobilia: ['A condição da mobília selecionada é inválida.'] } })] });
    tela.clicar('semimobiliado');
    await tela.relogio.disparar();
    const status = tela.ultimoStatus();
    assert.equal(status.tipo, 'erro');
    assert.match(status.texto, /A condição da mobília selecionada é inválida\./);
    assert.doesNotMatch(status.texto, /alterações salvas/);
    assert.equal(tela.autosave.pendente, true);
});

test('mobília: resposta 500 exibe o erro e permite nova tentativa bem-sucedida', async () => {
    const tela = telaDeMobilia({ respostas: [respostaFalsa(500, { message: 'Server Error' }), respostaFalsa(200, { id: 21, condicao_mobilia: 'semimobiliado' })] });
    tela.clicar('semimobiliado');
    await tela.relogio.disparar();
    assert.equal(tela.ultimoStatus().tipo, 'erro');
    assert.match(tela.ultimoStatus().texto, /HTTP 500/);
    assert.match(tela.ultimoStatus().texto, /Tente novamente/);

    assert.equal(await tela.autosave.tentarNovamente(), true);
    assert.equal(tela.chamadas.length, 2);
    assert.equal(tela.chamadas[1].corpo.condicao_mobilia, 'semimobiliado');
    assert.deepEqual(tela.ultimoStatus(), { tipo: 'salvo', texto: 'alterações salvas' });
});

test('mobília: falha de rede exibe "sem conexão" e não fica preso', async () => {
    const tela = telaDeMobilia({ respostas: [new TypeError('Failed to fetch'), respostaFalsa(200, { id: 21 })] });
    tela.clicar('semimobiliado');
    await tela.relogio.disparar();
    assert.match(tela.ultimoStatus().texto, /sem conexão/);
    // A próxima edição também tenta de novo.
    tela.clicar('semimobiliado');
    await tela.relogio.disparar();
    assert.equal(tela.ultimoStatus().texto, 'alterações salvas');
});

test('mobília: o corpo da resposta de erro continua legível para a tela', async () => {
    const resposta = respostaFalsa(422, { errors: { estado: ['UF inválida.'] } });
    const erro = Object.assign(new Error('x'), { resposta });
    assert.match(await R.descreverFalhaSalvamento(erro), /UF inválida/);
    assert.deepEqual(await resposta.json(), { errors: { estado: ['UF inválida.'] } });
});

test('mobília: reabrir o staging salvo como semimobiliado restaura a seleção', () => {
    const grupo = grupoFalso(OPCOES_MOBILIA);
    const { valor } = R.condicaoMobiliaParaTela({ condicao_mobilia: 'semimobiliado', mobiliado: false }, { origem: 'rascunho' });
    R.aplicarEscolhaUnica(grupo, valor);
    assert.deepEqual(grupo.selecionadas(), ['semimobiliado']);
    assert.equal(R.valorEscolha(grupo), 'semimobiliado');
});
