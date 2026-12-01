// Importação de ficha técnica em PDF (lógica pura, sem DOM).
// Rodar: node --test tests/js
import { test } from 'node:test';
import assert from 'node:assert/strict';

await import('../../public/js/asap-rascunho.js');
const R = globalThis.AsapRascunho;

test('importação bem-sucedida devolve os dados para preencher a revisão', () => {
    const r = R.resultadoImportacaoFicha(200, {
        message: 'Ficha importada.',
        dados: { tipo_imovel: 'apartamento', banheiros: 2 },
        campos_ausentes: ['nome_edificio'],
    });
    assert.equal(r.ok, true);
    assert.equal(r.mensagem, 'Ficha importada.');
    assert.deepEqual(r.dados, { tipo_imovel: 'apartamento', banheiros: 2 });
    assert.deepEqual(r.camposAusentes, ['nome_edificio']);
});

test('PDF ilegível mostra a mensagem do servidor e nenhum dado', () => {
    const msg = 'Não foi possível ler esta ficha automaticamente. Preencha os dados manualmente.';
    const r = R.resultadoImportacaoFicha(422, { message: msg });
    assert.equal(r.ok, false);
    assert.equal(r.mensagem, msg);
    assert.equal(r.dados, null);
});

test('erro do servidor ou de rede não é apresentado como ficha ilegível', () => {
    // Regressão: o 500 do servidor (fileinfo ausente) aparecia como "Não foi
    // possível ler esta ficha", escondendo a causa real.
    const servidor = R.resultadoImportacaoFicha(500, { message: 'Unable to guess the MIME type' });
    assert.equal(servidor.ok, false);
    assert.equal(servidor.mensagem, R.MENSAGEM_FICHA_ERRO_SERVIDOR);
    assert.notEqual(servidor.mensagem, R.MENSAGEM_FICHA_ILEGIVEL);
    assert.equal(R.resultadoImportacaoFicha(0, null).mensagem, R.MENSAGEM_FICHA_SEM_CONEXAO);
    assert.equal(R.resultadoImportacaoFicha(200, {}).ok, false);
    assert.equal(R.resultadoImportacaoFicha(200, {}).mensagem, R.MENSAGEM_FICHA_ILEGIVEL);
});

test('ano de construção só entra no payload quando preenchido', () => {
    const base = { tipo_imovel: 'apartamento' };
    assert.deepEqual(R.aplicarAnoConstrucao(base, '2022'), { tipo_imovel: 'apartamento', ano_construcao: 2022 });
    // Vazio nunca envia null (não apaga um ano já salvo).
    assert.deepEqual(R.aplicarAnoConstrucao(base, ''), base);
    assert.deepEqual(R.aplicarAnoConstrucao(base, '20'), base);
    assert.equal('ano_construcao' in R.aplicarAnoConstrucao(base, null), false);
});

test('sem fotos, a tela informa "Fotos ainda não adicionadas"', () => {
    assert.equal(R.avisoFotos(0), 'Fotos ainda não adicionadas');
    assert.equal(R.avisoFotos(undefined), 'Fotos ainda não adicionadas');
    assert.equal(R.avisoFotos(3), '');
});
