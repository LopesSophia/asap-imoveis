/*
 * ASAP — lógica PURA (sem DOM) do aviso de entorno na revisão final.
 *
 * O backend devolve `entorno_status` (atributo calculado do staging):
 *   { pesquisado: bool, categorias: [{ chave, rotulo, tem_dados, itens }] }
 *
 * Categoria sem dado NUNCA vira texto público na descrição — fica só
 * como aviso interno para o corretor, com a ação "Pesquisar novamente".
 * Testável com `node --test tests/js`.
 */
(function (global) {
    'use strict';

    /**
     * @param {?{pesquisado: boolean, categorias: Array<{chave: string, rotulo: string, tem_dados: boolean}>}} status
     * @returns {{exibir: boolean, mensagem: string, semDados: string[], podePesquisar: boolean}}
     */
    function resumirEntorno(status) {
        if (!status || typeof status !== 'object') {
            return { exibir: false, mensagem: '', semDados: [], podePesquisar: false };
        }

        if (!status.pesquisado) {
            return {
                exibir: true,
                mensagem: 'A pesquisa de entorno ainda não foi feita. Sem ela, a descrição não terá seções de vias, shoppings, comércios, lazer e colégios.',
                semDados: [],
                podePesquisar: true,
            };
        }

        const categorias = Array.isArray(status.categorias) ? status.categorias : [];
        const semDados = categorias.filter((c) => c && !c.tem_dados).map((c) => String(c.rotulo));

        if (semDados.length === 0) {
            return { exibir: false, mensagem: '', semDados: [], podePesquisar: false };
        }

        return {
            exibir: true,
            mensagem: 'A pesquisa de entorno não retornou dados para: ' + semDados.join(', ')
                + '. Essas seções ficam fora da descrição.',
            semDados,
            podePesquisar: true,
        };
    }

    /**
     * Resultados encontrados pela pesquisa, por categoria (só as que têm
     * dado — os mesmos que a geração da descrição recebe).
     *
     * @returns {Array<{chave: string, rotulo: string, itens: string[]}>}
     */
    function resultadosEntorno(status) {
        if (!status || !status.pesquisado || !Array.isArray(status.categorias)) return [];
        return status.categorias
            .filter((c) => c && c.tem_dados && Array.isArray(c.itens) && c.itens.length > 0)
            .map((c) => ({ chave: String(c.chave), rotulo: String(c.rotulo), itens: c.itens.map(String) }));
    }

    /**
     * Depois de uma pesquisa BEM-SUCEDIDA: o que mostrar e se o botão
     * "Gerar descrição novamente" deve ser oferecido. A descrição atual
     * nunca precisa ser apagada pelo corretor.
     *
     * @returns {{mensagem: string, oferecerRegeneracao: boolean}}
     */
    function aposPesquisaBemSucedida(status, descricaoPreenchida) {
        const encontrados = resultadosEntorno(status).length;
        if (encontrados === 0) {
            return { mensagem: '', oferecerRegeneracao: false };
        }
        return {
            mensagem: descricaoPreenchida
                ? 'Pesquisa atualizada. Para incluir os novos dados, clique em "Gerar descrição novamente".'
                : 'Pesquisa atualizada.',
            oferecerRegeneracao: true,
        };
    }

    global.AsapEntorno = { resumirEntorno, resultadosEntorno, aposPesquisaBemSucedida };
})(typeof window !== 'undefined' ? window : globalThis);
