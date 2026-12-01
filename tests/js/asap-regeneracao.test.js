// "Gerar descrição novamente" e resumo dos resultados da pesquisa de
// entorno (lógica pura, sem DOM). Rodar: node --test tests/js
import { test } from 'node:test';
import assert from 'node:assert/strict';

await import('../../public/js/asap-rascunho.js');
await import('../../public/js/asap-entorno.js');
const R = globalThis.AsapRascunho;
const E = globalThis.AsapEntorno;

const ANTERIOR = { titulo: 'Título anterior', descricao: 'Descrição anterior.' };

function statusEntorno(categorias) {
    return { pesquisado: true, categorias };
}

const COM_RESULTADOS = statusEntorno([
    { chave: 'vias_acesso', rotulo: 'VIAS DE ACESSO', tem_dados: true, itens: ['Av. Celso Garcia', 'Metrô: Tatuapé — 0,2 km'] },
    { chave: 'shoppings', rotulo: 'SHOPPINGS PRÓXIMOS', tem_dados: true, itens: ['Shopping Metrô Tatuapé — 0,2 km'] },
    { chave: 'comercios', rotulo: 'COMÉRCIOS PRÓXIMOS', tem_dados: true, itens: ['2 padarias', '1 farmácia'] },
    { chave: 'lazer', rotulo: 'OPÇÕES DE LAZER', tem_dados: false, itens: [] },
    { chave: 'educacao', rotulo: 'COLÉGIOS E UNIVERSIDADES', tem_dados: false, itens: [] },
]);

// ---- Resultados do entorno exibidos ----

test('resultados do entorno: só categorias com dado, na ordem, com os itens', () => {
    const r = E.resultadosEntorno(COM_RESULTADOS);
    assert.deepEqual(r.map((c) => c.rotulo), ['VIAS DE ACESSO', 'SHOPPINGS PRÓXIMOS', 'COMÉRCIOS PRÓXIMOS']);
    assert.deepEqual(r[2].itens, ['2 padarias', '1 farmácia']);
});

test('resultados do entorno: sem pesquisa ou status inválido não exibe nada', () => {
    assert.deepEqual(E.resultadosEntorno(null), []);
    assert.deepEqual(E.resultadosEntorno({ pesquisado: false, categorias: [] }), []);
    assert.deepEqual(E.resultadosEntorno({ pesquisado: true }), []);
});

// ---- Botão disponível após pesquisa bem-sucedida ----

test('pesquisa bem-sucedida com dados oferece "Gerar descrição novamente" sem pedir para apagar', () => {
    const r = E.aposPesquisaBemSucedida(COM_RESULTADOS, true);
    assert.equal(r.oferecerRegeneracao, true);
    assert.match(r.mensagem, /Gerar descrição novamente/);
    assert.doesNotMatch(r.mensagem, /limpe/i);
});

test('pesquisa sem nenhum dado não oferece regeneração', () => {
    const vazio = statusEntorno(COM_RESULTADOS.categorias.map((c) => ({ ...c, tem_dados: false, itens: [] })));
    assert.deepEqual(E.aposPesquisaBemSucedida(vazio, true), { mensagem: '', oferecerRegeneracao: false });
});

// ---- Regeneração ----

test('em andamento: mostra "gerando", continua o polling e não troca o texto', () => {
    for (const status of ['pendente', 'processando']) {
        const d = R.decidirRegeneracao({ descricao_geracao_status: status, titulo_site: ANTERIOR.titulo, descricao_gerada: ANTERIOR.descricao });
        assert.equal(d.exibir, 'gerando');
        assert.equal(d.continuarPolling, true);
        assert.equal(d.titulo, null);
        assert.equal(d.descricao, null);
    }
});

test('concluída: substitui título e descrição na tela (mesmo com texto anterior)', () => {
    const d = R.decidirRegeneracao({ descricao_geracao_status: 'concluida', titulo_site: 'Título novo', descricao_gerada: 'Descrição nova.' });
    assert.equal(d.titulo, 'Título novo');
    assert.equal(d.descricao, 'Descrição nova.');
    assert.equal(d.exibir, 'nada');
    assert.equal(d.continuarPolling, false);
});

test('erro: preserva o texto anterior e mostra o motivo real', () => {
    const d = R.decidirRegeneracao({ descricao_geracao_status: 'erro', descricao_geracao_erro: 'A IA está sobrecarregada.', descricao_gerada: ANTERIOR.descricao });
    assert.equal(d.exibir, 'erro');
    assert.equal(d.erro, 'A IA está sobrecarregada.');
    assert.equal(d.titulo, null);
    assert.equal(d.descricao, null);
    assert.equal(d.continuarPolling, false);
});

test('falha técnica: mostra o motivo curto do servidor e preserva a descrição anterior', () => {
    const motivo = 'O serviço de geração não respondeu. Nenhum texto novo foi salvo. Tente novamente.';
    const d = R.decidirRegeneracao({ descricao_geracao_status: 'erro', descricao_geracao_erro: motivo, descricao_gerada: ANTERIOR.descricao });
    assert.equal(d.exibir, 'erro');
    assert.equal(d.erro, motivo);
    assert.equal(d.descricao, null, 'a descrição anterior não é trocada');
    assert.doesNotMatch(d.erro, /critérios de qualidade|bloqueio|validador|prompt/i);
});

test('erro sem motivo informado ainda mostra mensagem', () => {
    assert.equal(R.decidirRegeneracao({ descricao_geracao_status: 'erro' }).erro, 'Não foi possível gerar a descrição.');
});

test('concluída sem texto não apaga o que está na tela', () => {
    const d = R.decidirRegeneracao({ descricao_geracao_status: 'concluida', descricao_gerada: '   ', titulo_site: '' });
    assert.equal(d.descricao, null);
    assert.equal(d.titulo, null);
});

// ---- Descrição vazia não conclui ----

test('não conclui com descrição vazia ou só com espaços', () => {
    assert.equal(R.podeConcluir(''), false);
    assert.equal(R.podeConcluir('   \n '), false);
    assert.equal(R.podeConcluir(null), false);
    assert.equal(R.podeConcluir('Descrição.'), true);
});

// ---- Pontos de revisão da descrição (validador do backend, sem IA) ----

test('revisão: lista os pontos com a mensagem padrão', () => {
    const r = R.decidirRevisaoDescricao({
        descricao_geracao_status: 'concluida',
        revisao_descricao: { mensagem: 'Descrição gerada. Revise os pontos abaixo antes de concluir.', pontos: ['Confira a distância informada para o Shopping Anália Franco.', ' ', 'A quantidade de vagas está diferente do cadastro.'] },
    });
    assert.equal(r.visivel, true);
    assert.equal(r.mensagem, 'Descrição gerada. Revise os pontos abaixo antes de concluir.');
    assert.deepEqual(r.pontos, ['Confira a distância informada para o Shopping Anália Franco.', 'A quantidade de vagas está diferente do cadastro.']);
});

test('revisão: sem pontos, sem campo ou com geração em andamento não exibe nada', () => {
    assert.equal(R.decidirRevisaoDescricao({ revisao_descricao: { mensagem: '', pontos: [] } }).visivel, false);
    assert.equal(R.decidirRevisaoDescricao({}).visivel, false);
    assert.equal(R.decidirRevisaoDescricao(null).visivel, false);
    assert.equal(R.decidirRevisaoDescricao({ descricao_geracao_status: 'processando', revisao_descricao: { pontos: ['x'] } }).visivel, false);
});

test('revisão: depois da edição manual sem pontos, o bloco some', () => {
    const antes = R.decidirRevisaoDescricao({ revisao_descricao: { pontos: ['A quantidade de vagas está diferente do cadastro.'] } });
    const depois = R.decidirRevisaoDescricao({ revisao_descricao: { mensagem: '', pontos: [] } });
    assert.equal(antes.visivel, true);
    assert.equal(antes.mensagem, 'Descrição gerada. Revise os pontos abaixo antes de concluir.');
    assert.equal(depois.visivel, false);
});
