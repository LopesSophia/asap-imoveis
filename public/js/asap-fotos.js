/*
 * ASAP — fotos: contagem para a entrega, subtipo, e a geometria do seletor
 * de área (recorte e marcação de objeto) com mouse ou toque.
 *
 * A parte pura (sem DOM) é testável com `node --test tests/js`; o seletor
 * só usa DOM quando chamado no navegador. Exposto como window.AsapFotos.
 */
(function (global) {
    'use strict';

    const SUBTIPOS = {
        casa: { sobrado: 'Sobrado' },
        apartamento: { studio: 'Studio', kitnet: 'Kitnet' },
        comercial: { sala_comercial: 'Sala comercial', salao_comercial: 'Salão comercial', galpao: 'Galpão' },
    };

    const MINIMO_RESIDENCIAL = 25;
    const MINIMO_COMPACTO = 13;

    /** Mesmo cálculo de App\Support\RegraFotosImovel::minimo(). */
    function minimoFotos(tipo, subtipo) {
        if (tipo === 'comercial' || tipo === 'terreno' || subtipo === 'studio' || subtipo === 'kitnet') {
            return MINIMO_COMPACTO;
        }
        return MINIMO_RESIDENCIAL;
    }

    function subtiposDe(tipo) {
        return SUBTIPOS[tipo] || {};
    }

    function subtipoValido(tipo, subtipo) {
        return !subtipo || Object.prototype.hasOwnProperty.call(subtiposDe(tipo), subtipo);
    }

    /**
     * Texto do contador e do resumo a partir de GET .../fotos-revisao
     * (ou só do total/mínimo antes da primeira resposta).
     */
    function resumoContagem({ total = 0, minimo = MINIMO_RESIDENCIAL, prontas = null, faltam = null, foraDoPadrao = 0 } = {}) {
        const prontasReais = prontas === null ? total : prontas;
        const faltamReais = faltam === null ? Math.max(0, minimo - prontasReais) : faltam;
        const ok = faltamReais === 0;

        const contador = `${prontasReais} / ${minimo} fotos prontas`;

        let detalhe = `${prontasReais} foto(s) pronta(s) para o Prontos · mínimo ${minimo} · sem limite máximo.`;
        if (!ok) detalhe += ` Faltam ${faltamReais}.`;
        if (foraDoPadrao > 0) detalhe += ` ${foraDoPadrao} foto(s) precisam de ajuste.`;

        return { contador, detalhe, ok, faltam: faltamReais, prontas: prontasReais };
    }

    // ---- Geometria do retângulo (coordenadas em pixels de quem chama) ----

    function limitar(valor, min, max) {
        return Math.min(Math.max(valor, min), max);
    }

    /** Move sem sair da imagem. */
    function moverRetangulo(ret, dx, dy, limites) {
        return {
            ...ret,
            x: limitar(ret.x + dx, 0, limites.largura - ret.largura),
            y: limitar(ret.y + dy, 0, limites.altura - ret.altura),
        };
    }

    /**
     * Redimensiona puxando um canto ("ne", "nw", "se", "sw"), respeitando o
     * tamanho mínimo e as bordas da imagem. O canto oposto fica parado.
     */
    function redimensionarRetangulo(ret, canto, dx, dy, limites, minimo = { largura: 1, altura: 1 }) {
        let x1 = ret.x;
        let y1 = ret.y;
        let x2 = ret.x + ret.largura;
        let y2 = ret.y + ret.altura;

        if (canto.includes('w')) x1 = limitar(x1 + dx, 0, x2 - minimo.largura);
        if (canto.includes('e')) x2 = limitar(x2 + dx, x1 + minimo.largura, limites.largura);
        if (canto.includes('n')) y1 = limitar(y1 + dy, 0, y2 - minimo.altura);
        if (canto.includes('s')) y2 = limitar(y2 + dy, y1 + minimo.altura, limites.altura);

        return { x: x1, y: y1, largura: x2 - x1, altura: y2 - y1 };
    }

    /** Retângulo desenhado do ponto A ao ponto B (marcação nova), dentro da imagem. */
    function retanguloEntre(a, b, limites) {
        const x1 = limitar(Math.min(a.x, b.x), 0, limites.largura);
        const y1 = limitar(Math.min(a.y, b.y), 0, limites.altura);
        const x2 = limitar(Math.max(a.x, b.x), 0, limites.largura);
        const y2 = limitar(Math.max(a.y, b.y), 0, limites.altura);
        return { x: x1, y: y1, largura: x2 - x1, altura: y2 - y1 };
    }

    function escalarRetangulo(ret, fator) {
        return { x: ret.x * fator, y: ret.y * fator, largura: ret.largura * fator, altura: ret.altura * fator };
    }

    function arredondarRetangulo(ret) {
        return { x: Math.round(ret.x), y: Math.round(ret.y), largura: Math.round(ret.largura), altura: Math.round(ret.altura) };
    }

    /** Fração 0–1 da imagem (o que a remoção de objeto envia ao servidor). */
    function retanguloEmFracao(ret, limites) {
        const r = (v) => Math.round(v * 10000) / 10000;
        return {
            x: r(ret.x / limites.largura),
            y: r(ret.y / limites.altura),
            largura: r(ret.largura / limites.largura),
            altura: r(ret.altura / limites.altura),
        };
    }

    /**
     * Seletor de área sobre uma <img>, com mouse ou toque (Pointer Events).
     * Trabalha em pixels da IMAGEM ORIGINAL (baseLargura × baseAltura);
     * converte para a tela internamente.
     *
     * modo "recorte": um retângulo que se move e redimensiona pelos cantos,
     *   nunca menor que `minimo`.
     * modo "marcacao": arrastar desenha um retângulo novo; ele também pode
     *   ser movido e redimensionado.
     */
    function criarSeletorArea(container, img, opcoes) {
        const doc = container.ownerDocument;
        const base = { largura: opcoes.baseLargura, altura: opcoes.baseAltura };
        const minimo = opcoes.minimo || { largura: 1, altura: 1 };
        const modo = opcoes.modo || 'recorte';
        let ret = opcoes.inicial ? { ...opcoes.inicial } : null;
        let arraste = null;

        container.classList.add('seletor-area');
        const caixa = doc.createElement('div');
        caixa.className = 'seletor-caixa';
        caixa.innerHTML = '<span class="seletor-medida"></span>'
            + ['nw', 'ne', 'sw', 'se'].map(c => `<span class="seletor-alca" data-canto="${c}"></span>`).join('');
        container.appendChild(caixa);
        const medida = caixa.querySelector('.seletor-medida');

        function fator() {
            return img.clientWidth > 0 ? img.clientWidth / base.largura : 1;
        }

        function desenhar() {
            if (!ret) { caixa.style.display = 'none'; return; }
            const f = fator();
            const tela = escalarRetangulo(ret, f);
            caixa.style.display = 'block';
            caixa.style.left = `${img.offsetLeft + tela.x}px`;
            caixa.style.top = `${img.offsetTop + tela.y}px`;
            caixa.style.width = `${tela.largura}px`;
            caixa.style.height = `${tela.altura}px`;
            const r = arredondarRetangulo(ret);
            medida.textContent = modo === 'recorte' ? `${r.largura} × ${r.altura} px` : '';
            if (opcoes.aoMudar) opcoes.aoMudar(r);
        }

        function pontoNaBase(evento) {
            const caixaImg = img.getBoundingClientRect();
            const f = fator();
            return {
                x: limitar((evento.clientX - caixaImg.left) / f, 0, base.largura),
                y: limitar((evento.clientY - caixaImg.top) / f, 0, base.altura),
            };
        }

        function iniciar(evento) {
            if (evento.button !== undefined && evento.button > 0) return;
            const alca = evento.target.closest('.seletor-alca');
            const dentro = evento.target.closest('.seletor-caixa');
            const ponto = pontoNaBase(evento);

            if (alca && ret) {
                arraste = { tipo: 'canto', canto: alca.dataset.canto, origem: ponto, inicial: { ...ret } };
            } else if (dentro && ret) {
                arraste = { tipo: 'mover', origem: ponto, inicial: { ...ret } };
            } else if (modo === 'marcacao') {
                arraste = { tipo: 'desenhar', origem: ponto };
                ret = { x: ponto.x, y: ponto.y, largura: 0, altura: 0 };
            } else {
                return;
            }

            evento.preventDefault();
            container.setPointerCapture?.(evento.pointerId);
        }

        function mover(evento) {
            if (!arraste) return;
            evento.preventDefault();
            const ponto = pontoNaBase(evento);
            const dx = ponto.x - arraste.origem.x;
            const dy = ponto.y - arraste.origem.y;

            if (arraste.tipo === 'mover') ret = moverRetangulo(arraste.inicial, dx, dy, base);
            else if (arraste.tipo === 'canto') ret = redimensionarRetangulo(arraste.inicial, arraste.canto, dx, dy, base, minimo);
            else ret = retanguloEntre(arraste.origem, ponto, base);
            desenhar();
        }

        function terminar(evento) {
            if (!arraste) return;
            arraste = null;
            container.releasePointerCapture?.(evento.pointerId);
            if (modo === 'marcacao' && ret && (ret.largura < base.largura * 0.01 || ret.altura < base.altura * 0.01)) {
                ret = null;
            }
            desenhar();
        }

        container.addEventListener('pointerdown', iniciar);
        container.addEventListener('pointermove', mover);
        container.addEventListener('pointerup', terminar);
        container.addEventListener('pointercancel', terminar);
        const aoRedimensionar = () => desenhar();
        global.addEventListener?.('resize', aoRedimensionar);
        if (img.complete) desenhar(); else img.addEventListener('load', desenhar, { once: true });

        return {
            obter: () => (ret ? arredondarRetangulo(ret) : null),
            obterFracao: () => (ret ? retanguloEmFracao(ret, base) : null),
            definir: (novo) => { ret = novo ? { ...novo } : null; desenhar(); },
            limpar: () => { ret = null; desenhar(); },
            destruir: () => {
                container.removeEventListener('pointerdown', iniciar);
                container.removeEventListener('pointermove', mover);
                container.removeEventListener('pointerup', terminar);
                container.removeEventListener('pointercancel', terminar);
                global.removeEventListener?.('resize', aoRedimensionar);
                caixa.remove();
                container.classList.remove('seletor-area');
            },
        };
    }

    global.AsapFotos = {
        SUBTIPOS,
        MINIMO_RESIDENCIAL,
        MINIMO_COMPACTO,
        minimoFotos,
        subtiposDe,
        subtipoValido,
        resumoContagem,
        moverRetangulo,
        redimensionarRetangulo,
        retanguloEntre,
        escalarRetangulo,
        arredondarRetangulo,
        retanguloEmFracao,
        criarSeletorArea,
    };
})(typeof window !== 'undefined' ? window : globalThis);
