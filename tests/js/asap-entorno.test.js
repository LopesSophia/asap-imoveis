// Aviso de entorno na revisão final (categoria sem dado nunca vira texto
// público — só aviso interno + "Pesquisar novamente").
// Rodar: node --test tests/js
import { test } from 'node:test';
import assert from 'node:assert/strict';

await import('../../public/js/asap-entorno.js');
const E = globalThis.AsapEntorno;

const ROTULOS = {
    vias_acesso: 'VIAS DE ACESSO',
    shoppings: 'SHOPPINGS PRÓXIMOS',
    comercios: 'COMÉRCIOS PRÓXIMOS',
    lazer: 'OPÇÕES DE LAZER',
    educacao: 'COLÉGIOS E UNIVERSIDADES',
};

function status(comDados) {
    return {
        pesquisado: true,
        categorias: Object.entries(ROTULOS).map(([chave, rotulo]) => ({ chave, rotulo, tem_dados: comDados.includes(chave) })),
    };
}

test('cinco categorias vazias: mostra aviso com todas e oferece pesquisar novamente', () => {
    const r = E.resumirEntorno(status([]));
    assert.equal(r.exibir, true);
    assert.equal(r.podePesquisar, true);
    assert.equal(r.semDados.length, 5);
    assert.match(r.mensagem, /não retornou dados/);
    assert.match(r.mensagem, /fora da descrição/);
});

test('categorias parcialmente vazias: lista só as vazias', () => {
    const r = E.resumirEntorno(status(['vias_acesso', 'comercios']));
    assert.deepEqual(r.semDados, ['SHOPPINGS PRÓXIMOS', 'OPÇÕES DE LAZER', 'COLÉGIOS E UNIVERSIDADES']);
    assert.doesNotMatch(r.mensagem, /VIAS DE ACESSO/);
});

test('todas com dados: nenhum aviso', () => {
    const r = E.resumirEntorno(status(Object.keys(ROTULOS)));
    assert.equal(r.exibir, false);
    assert.equal(r.podePesquisar, false);
});

test('pesquisa ainda não feita: aviso e ação de pesquisar', () => {
    const r = E.resumirEntorno({ pesquisado: false, categorias: [] });
    assert.equal(r.exibir, true);
    assert.equal(r.podePesquisar, true);
    assert.match(r.mensagem, /ainda não foi feita/);
});

test('status ausente (staging antigo / reset de tela): nada a exibir', () => {
    assert.equal(E.resumirEntorno(null).exibir, false);
    assert.equal(E.resumirEntorno(undefined).exibir, false);
});

test('mensagem nunca usa frases proibidas no anúncio público', () => {
    const r = E.resumirEntorno(status([]));
    assert.doesNotMatch(r.mensagem, /consulte|entre em contato/i);
});
