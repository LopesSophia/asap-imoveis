// Contagem de fotos por tipo e geometria do seletor de área (recorte/marcação).
// Rodar: node --test tests/js
import { test } from 'node:test';
import assert from 'node:assert/strict';

await import('../../public/js/asap-fotos.js');
const F = globalThis.AsapFotos;

test('mínimo por tipo e subtipo igual ao do servidor', () => {
    assert.equal(F.minimoFotos('casa'), 25);
    assert.equal(F.minimoFotos('casa', 'sobrado'), 25);
    assert.equal(F.minimoFotos('apartamento'), 25);
    assert.equal(F.minimoFotos('cobertura'), 25);
    assert.equal(F.minimoFotos('apartamento', 'studio'), 13);
    assert.equal(F.minimoFotos('apartamento', 'kitnet'), 13);
    assert.equal(F.minimoFotos('comercial', 'sala_comercial'), 13);
    assert.equal(F.minimoFotos('comercial', 'salao_comercial'), 13);
    assert.equal(F.minimoFotos('comercial', 'galpao'), 13);
    assert.equal(F.minimoFotos(''), 25);
});

test('subtipo só vale para o tipo certo', () => {
    assert.ok(F.subtipoValido('apartamento', 'studio'));
    assert.ok(F.subtipoValido('casa', ''));
    assert.ok(!F.subtipoValido('casa', 'studio'));
    assert.deepEqual(Object.keys(F.subtiposDe('comercial')), ['sala_comercial', 'salao_comercial', 'galpao']);
});

test('contador mostra prontas, mínimo e quantas faltam; sem máximo', () => {
    const falta = F.resumoContagem({ total: 26, minimo: 25, prontas: 23, faltam: 2, foraDoPadrao: 3 });
    assert.equal(falta.contador, '23 / 25 fotos prontas');
    assert.equal(falta.ok, false);
    assert.match(falta.detalhe, /Faltam 2\./);
    assert.match(falta.detalhe, /3 foto\(s\) precisam de ajuste/);
    assert.match(falta.detalhe, /sem limite máximo/);

    const muitas = F.resumoContagem({ total: 60, minimo: 25, prontas: 60, faltam: 0 });
    assert.equal(muitas.contador, '60 / 25 fotos prontas');
    assert.equal(muitas.ok, true);
    assert.doesNotMatch(muitas.detalhe, /Faltam/);

    // Antes da primeira revisão do servidor: usa o total.
    assert.equal(F.resumoContagem({ total: 12, minimo: 13 }).faltam, 1);
});

test('mover não deixa o retângulo sair da imagem', () => {
    const limites = { largura: 2000, altura: 1500 };
    const ret = { x: 100, y: 100, largura: 1000, altura: 750 };
    assert.deepEqual(F.moverRetangulo(ret, 5000, -5000, limites), { x: 1000, y: 0, largura: 1000, altura: 750 });
});

test('redimensionar respeita o mínimo de 800 × 600 e a borda', () => {
    const limites = { largura: 2000, altura: 1500 };
    const ret = { x: 200, y: 200, largura: 1000, altura: 750 };
    const minimo = { largura: 800, altura: 600 };

    // Puxar o canto inferior direito para dentro: para no mínimo.
    assert.deepEqual(F.redimensionarRetangulo(ret, 'se', -900, -900, limites, minimo), { x: 200, y: 200, largura: 800, altura: 600 });
    // Puxar o canto superior esquerdo para fora: para na borda; o oposto fica parado.
    assert.deepEqual(F.redimensionarRetangulo(ret, 'nw', -500, -500, limites, minimo), { x: 0, y: 0, largura: 1200, altura: 950 });
});

test('marcação desenhada em qualquer direção e convertida em fração', () => {
    const limites = { largura: 1000, altura: 500 };
    const ret = F.retanguloEntre({ x: 900, y: 450 }, { x: 700, y: 400 }, limites);
    assert.deepEqual(ret, { x: 700, y: 400, largura: 200, altura: 50 });
    assert.deepEqual(F.retanguloEmFracao(ret, limites), { x: 0.7, y: 0.8, largura: 0.2, altura: 0.1 });
});
