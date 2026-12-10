<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ASAP — Cadastro de Imóvel</title>
    <style>
        :root {
            /* Marca Lopes Premier (mesmas cores dos projetos Lopes). */
            --marca: #E81E4D;
            --marca-escura: #B91640;
            --marca-clara: #FDE8ED;
            --grafite: #1A1A1A;
            /* "azul" era a cor de ação da tela: agora é a cor da marca. */
            --azul: var(--marca);
            --azul-escuro: var(--marca-escura);
            --cinza-fundo: #f3f4f6;
            --cinza-borda: #d1d5db;
            --texto: #1f2937;
            --texto-suave: #6b7280;
            --vazio-borda: #f59e0b;
            --vazio-fundo: #fffbeb;
            --erro: #dc2626;
            --erro-fundo: #fef2f2;
            --sucesso: #16a34a;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
            background: var(--cinza-fundo);
            color: var(--texto);
        }
        .app {
            max-width: 480px;
            margin: 0 auto;
            min-height: 100vh;
            background: #fff;
            box-shadow: 0 0 24px rgba(0,0,0,.06);
            display: flex;
            flex-direction: column;
        }
        header.topo {
            padding: 16px 20px;
            border-bottom: 1px solid var(--cinza-borda);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        header.topo h1 {
            font-size: 16px;
            margin: 0;
            color: var(--azul-escuro);
        }
        .passos {
            display: flex;
            gap: 6px;
        }
        .passos span {
            width: 22px;
            height: 4px;
            border-radius: 2px;
            background: var(--cinza-borda);
        }
        .passos span.ativo { background: var(--azul); }

        .topo-status {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 6px;
        }
        .contador-fotos {
            font-size: 11px;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: 999px;
            white-space: nowrap;
        }
        .contador-fotos.contador-baixo { color: var(--vazio-borda); background: var(--vazio-fundo); }
        .contador-fotos.contador-ok { color: var(--sucesso); background: #f0fdf4; }

        .screen {
            display: none;
            flex-direction: column;
            padding: 20px;
            gap: 16px;
            flex: 1;
        }
        .screen.active { display: flex; }

        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: var(--texto-suave);
            margin-bottom: 4px;
        }
        .campo { margin-bottom: 4px; }
        input[type=text], input[type=number], select, textarea {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid var(--cinza-borda);
            border-radius: 8px;
            font-size: 15px;
            background: #fff;
            color: var(--texto);
        }
        textarea { resize: vertical; font-family: inherit; }
        input.vazio, select.vazio, textarea.vazio {
            border-color: var(--vazio-borda);
            background: var(--vazio-fundo);
        }
        .erro-msg {
            color: var(--erro);
            font-size: 12px;
            margin-top: 2px;
            min-height: 14px;
        }
        .checkbox-linha {
            display: flex;
            align-items: center;
            gap: 6px;
            margin-top: 6px;
            font-size: 13px;
            font-weight: 600;
            color: var(--texto-suave);
            cursor: pointer;
        }
        .checkbox-linha input[type=checkbox] {
            width: 16px;
            height: 16px;
            cursor: pointer;
        }

        .linha-icones {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px;
        }
        .linha-icones .item { text-align: center; }
        .linha-icones .item .rotulo { font-size: 18px; }
        .linha-icones .item input {
            text-align: center;
            padding: 8px 4px;
        }

        .linha-3 {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
        }

        .toggle-grupo {
            display: flex;
            border: 1px solid var(--cinza-borda);
            border-radius: 8px;
            overflow: hidden;
        }
        .toggle-grupo.vazio { border-color: var(--vazio-borda); }
        .toggle-opcao {
            flex: 1;
            padding: 8px 4px;
            text-align: center;
            font-size: 13px;
            font-family: inherit;
            cursor: pointer;
            background: #fff;
            color: var(--texto-suave);
            border: none;
            user-select: none;
        }
        .toggle-opcao + .toggle-opcao { border-left: 1px solid var(--cinza-borda); }
        /* Condição da mobília (4 opções): em tela estreita, 2 × 2. */
        @media (max-width: 420px) {
            .toggle-grupo[data-toggle="condicao_mobilia"] { display: grid; grid-template-columns: 1fr 1fr; }
            .toggle-grupo[data-toggle="condicao_mobilia"] .toggle-opcao:nth-child(odd) { border-left: none; }
            .toggle-grupo[data-toggle="condicao_mobilia"] .toggle-opcao:nth-child(n+3) { border-top: 1px solid var(--cinza-borda); }
        }

        /* Não selecionada, grupo "vazio": fundo âmbar claro, texto escuro legível. */
        .toggle-grupo.vazio .toggle-opcao { background: var(--vazio-fundo); color: var(--texto-suave); }

        /* Selecionada: sempre fundo azul + texto branco — a regra abaixo tem
           especificidade maior de propósito que ".toggle-grupo.vazio .toggle-opcao"
           (4 classes vs. 3), pra nunca repetir o bug de texto branco sobre fundo
           claro no botão "Não informado" quando o grupo está vazio. */
        .toggle-opcao.selecionada { background: var(--azul); color: #fff; font-weight: 600; }
        .toggle-grupo.vazio .toggle-opcao.selecionada { background: var(--azul); color: #fff; }

        .toggle-opcao:focus-visible {
            outline: 2px solid var(--azul-escuro);
            outline-offset: -2px;
            position: relative;
            z-index: 1;
        }
        .toggle-opcao:disabled {
            cursor: not-allowed;
            opacity: .55;
            color: var(--texto-suave);
        }

        .chips {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            padding: 8px;
            border: 1px solid var(--cinza-borda);
            border-radius: 8px;
        }
        .chip {
            padding: 6px 12px;
            border-radius: 999px;
            border: 1px solid var(--cinza-borda);
            font-size: 13px;
            cursor: pointer;
            background: #fff;
            color: var(--texto-suave);
            user-select: none;
        }
        .chip.selecionado { background: var(--azul); color: #fff; border-color: var(--azul); }

        .botoes {
            margin-top: auto;
            display: flex;
            gap: 10px;
            padding-top: 12px;
        }
        button {
            font-size: 15px;
            font-weight: 600;
            border-radius: 8px;
            border: none;
            padding: 12px 16px;
            cursor: pointer;
        }
        button.primario { background: var(--azul); color: #fff; flex: 1; }
        button.primario:active { background: var(--azul-escuro); }
        button.secundario { background: #fff; color: var(--texto-suave); border: 1px solid var(--cinza-borda); }
        button.secundario:active { background: var(--cinza-fundo); }
        button:disabled { opacity: .5; cursor: not-allowed; }

        .captura-textarea { flex: 1; min-height: 200px; }
        .mic-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: #fff;
            border: 1px solid var(--cinza-borda);
            color: var(--texto);
        }
        .mic-btn.gravando { background: var(--erro-fundo); border-color: var(--erro); color: var(--erro); }

        .banner-erro {
            background: var(--erro-fundo);
            color: var(--erro);
            border: 1px solid var(--erro);
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 13px;
            display: none;
        }
        .banner-erro.active { display: block; }

        .banner-alerta {
            background: var(--vazio-fundo);
            color: #92400e;
            border: 1px solid var(--vazio-borda);
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 13px;
            display: none;
            text-align: left;
        }
        .banner-alerta.active { display: block; }

        /* Importação de ficha técnica em PDF (entrada alternativa). */
        .importar-ficha {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-top: 14px;
            padding-top: 14px;
            border-top: 1px solid var(--cinza-borda);
        }
        .importar-ficha-ou { font-size: 12px; color: var(--texto-suave); text-align: center; }
        button.btn-importar-ficha {
            background: #fff;
            color: var(--azul-escuro);
            border: 1px solid var(--azul);
        }
        button.btn-importar-ficha:disabled { opacity: .6; cursor: wait; }
        .banner-info {
            background: #eff6ff;
            color: var(--azul-escuro);
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 13px;
            display: none;
        }
        .banner-info.active { display: block; }
        .dados-ficha { border-top: 1px dashed var(--cinza-borda); padding-top: 10px; }
        .dica-campo { font-size: 12px; color: var(--texto-suave); margin-top: 2px; }
        .aviso-sem-fotos { font-size: 13px; font-weight: 600; color: #92400e; }
        .aviso-sem-fotos:empty { display: none; }

        .sucesso-caixa {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            gap: 12px;
        }
        .sucesso-icone {
            width: 64px; height: 64px;
            border-radius: 50%;
            background: var(--sucesso);
            color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-size: 32px;
            align-self: center;
        }

        .entrega-caixa {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 12px;
            overflow-y: auto;
            padding-bottom: 24px;
        }
        .entrega-caixa .botoes { justify-content: center; }
        /* Relatório final: etapas → blocos → linhas → campos (ordem do Prontos). */
        .relatorio-prontos { width: 100%; text-align: left; display: flex; flex-direction: column; gap: 14px; }
        .indice-etapas { display: flex; flex-wrap: wrap; gap: 6px; justify-content: center; }
        .indice-etapas a { font-size: 12px; padding: 4px 10px; border: 1px solid var(--cinza-borda); border-radius: 999px; color: var(--marca-escura); text-decoration: none; }
        .relatorio-etapa > h3 { margin: 0 0 8px; font-size: 16px; }
        .relatorio-aviso-etapa { margin: 0; font-size: 14px; font-weight: 600; color: var(--marca-escura); }
        .relatorio-bloco { border: 1px solid var(--cinza-borda); border-radius: 8px; padding: 10px 12px; margin-bottom: 10px; }
        .relatorio-bloco > h4 { margin: 0 0 8px; font-size: 14px; }
        .relatorio-linha { display: flex; flex-wrap: wrap; gap: 8px; padding: 6px 0; border-top: 1px dashed var(--cinza-borda); }
        .relatorio-linha:first-of-type { border-top: 0; }
        .relatorio-campo { flex: 1 1 180px; min-width: 0; display: flex; flex-direction: column; gap: 2px; font-size: 13px; }
        .relatorio-campo.area-texto { flex-basis: 100%; }
        .relatorio-rotulo { font-weight: 600; font-size: 12px; color: var(--texto-suave); }
        .relatorio-valor { white-space: pre-wrap; word-break: break-word; }
        .relatorio-acao { font-size: 12px; color: var(--marca-escura); }
        .relatorio-campo.preencher .relatorio-acao { color: #9a3412; }
        .relatorio-campo .btn-copiar-valor { align-self: flex-start; font-size: 12px; padding: 3px 10px; }
        .galeria-entrega { display: grid; grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 10px; margin-top: 8px; }
        .galeria-entrega figure { margin: 0; font-size: 12px; border: 1px solid var(--cinza-borda); border-radius: 6px; padding: 6px; }
        .galeria-entrega figure.capa { border: 2px solid var(--azul); }
        .galeria-entrega img { width: 100%; aspect-ratio: 4 / 3; object-fit: contain; background: #f3f4f6; border-radius: 4px; display: block; }
        .galeria-entrega a { color: var(--marca-escura); font-weight: 600; display: inline-block; margin-top: 4px; }
        .galeria-entrega figure .relatorio-campo { margin-top: 6px; }
        .grade-revisar { grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); }
        /* Cartão com a foto (4:3, inteira) e, abaixo, as informações e ações. */
        #grade-revisar-fotos .thumb { aspect-ratio: auto; display: flex; flex-direction: column; background: #fff; }
        #grade-revisar-fotos .thumb img { height: auto; aspect-ratio: 4 / 3; object-fit: contain; background: #f3f4f6; }
        #grade-revisar-fotos .thumb .numero-foto { top: 4px; right: 4px; bottom: auto; }
        #grade-revisar-fotos .info-foto { font-size: 11px; color: var(--texto-suave); padding: 4px 6px; }
        #grade-revisar-fotos .acoes-revisar { display: flex; flex-wrap: wrap; gap: 4px; padding: 0 6px 6px; }
        #grade-revisar-fotos .acoes-revisar button { font-size: 11px; padding: 3px 8px; }
        #grade-revisar-fotos .thumb.precisa-ajuste { border: 2px solid #ea580c; }
        .previa-foto img { max-width: 100%; max-height: 70vh; display: block; margin: 0 auto; }

        .grade-fotos {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            margin-top: 8px;
        }
        .grade-fotos .thumb {
            position: relative;
            aspect-ratio: 1;
            border-radius: 8px;
            overflow: hidden;
            border: 1px solid var(--cinza-borda);
            background: var(--cinza-fundo);
        }
        .grade-fotos .thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }
        .grade-fotos .thumb .remover-foto {
            position: absolute;
            top: 4px;
            right: 4px;
            background: rgba(0,0,0,.6);
            color: #fff;
            border: none;
            border-radius: 50%;
            width: 22px;
            height: 22px;
            font-size: 14px;
            line-height: 1;
            cursor: pointer;
            padding: 0;
        }
        .aviso-fotos {
            font-size: 12px;
            color: var(--erro);
            min-height: 14px;
        }
        .aviso-mobilia {
            font-size: 12px;
            color: var(--erro);
            margin-top: 4px;
        }
        .aviso-mobilia:empty { display: none; }
        .status-fotos {
            font-size: 12px;
            color: var(--texto-suave);
            min-height: 14px;
        }
        .legenda-capa {
            font-size: 12px;
            color: var(--texto-suave);
            min-height: 14px;
        }
        .grade-fotos .thumb.capa-ativa {
            border: 2px solid var(--azul);
        }
        .grade-fotos .thumb.capa-sugerida:not(.capa-ativa) {
            border: 2px solid var(--vazio-borda);
        }
        .grade-fotos .thumb .numero-foto {
            position: absolute;
            bottom: 4px;
            right: 4px;
            background: rgba(0,0,0,.6);
            color: #fff;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 999px;
            line-height: 1.4;
        }
        .grade-fotos .thumb.destaque-temporario {
            outline: 3px solid var(--azul);
            outline-offset: 2px;
        }
        .analise-interna {
            margin-top: 10px;
            padding: 6px 10px;
            border: 1px dashed var(--texto-suave);
            border-radius: 6px;
            font-size: 0.85em;
            color: var(--texto-suave);
        }
        .analise-interna summary {
            cursor: pointer;
            font-weight: 600;
        }
        .analise-interna-aviso {
            margin: 6px 0;
        }
        .analise-interna ul {
            margin: 0;
            padding-left: 18px;
        }
        .lista-alertas-fotos {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-top: 8px;
        }
        .alerta-item {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 6px 8px;
            border: 1px solid var(--erro);
            border-radius: 6px;
            background: #fff;
        }
        .alerta-item.clicavel {
            cursor: pointer;
        }
        .alerta-item img {
            width: 40px;
            height: 40px;
            object-fit: cover;
            border-radius: 4px;
            flex-shrink: 0;
        }
        .alerta-item .alerta-texto {
            font-size: 13px;
            line-height: 1.4;
        }
        .alerta-item .alerta-foto-numero {
            font-weight: 700;
            margin-right: 4px;
        }

        .status-descricao {
            margin-top: 6px;
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
        }
        .status-descricao-texto {
            color: var(--texto-suave, #666);
        }
        .status-descricao-erro {
            color: var(--erro);
        }
        .revisao-descricao {
            margin-top: 8px;
            padding: 8px 12px;
            border-left: 3px solid #d9a400;
            background: #fff8e1;
            font-size: 13px;
        }
        .revisao-descricao-titulo {
            margin: 0 0 4px;
            font-weight: 600;
        }
        .revisao-descricao-pontos {
            margin: 0;
            padding-left: 18px;
        }
        .entorno-status {
            margin-top: 8px;
            display: none;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: var(--texto-suave, #666);
            background: #fff8e6;
            border: 1px solid #f0d98c;
            border-radius: 6px;
            padding: 8px 10px;
        }
        .entorno-status.ativo {
            display: flex;
        }
        .entorno-status-texto {
            flex: 1 1 220px;
        }
        .btn-pesquisar-entorno {
            border: 1px solid #b8860b;
            color: #7a5a00;
            background: #fff;
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 13px;
            cursor: pointer;
        }
        .btn-pesquisar-entorno:disabled {
            opacity: .6;
            cursor: default;
        }
        .acoes-descricao {
            margin-top: 8px;
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }
        .btn-gerar-novamente {
            border: 1px solid var(--azul-escuro);
            color: var(--azul-escuro);
            background: #fff;
            border-radius: 6px;
            padding: 6px 12px;
            font-size: 14px;
            cursor: pointer;
        }
        .btn-gerar-novamente:disabled {
            opacity: .6;
            cursor: default;
        }
        .entorno-resultados {
            margin-top: 8px;
            font-size: 13px;
            border: 1px solid #d6e4f0;
            background: #f5f9fc;
            border-radius: 6px;
            padding: 8px 10px;
        }
        .entorno-resultados h4 {
            margin: 0 0 6px;
            font-size: 13px;
        }
        .entorno-resultados-categoria {
            margin: 6px 0 0;
        }
        .entorno-resultados-categoria strong {
            display: block;
            font-size: 12px;
        }
        .entorno-resultados-categoria ul {
            margin: 2px 0 0;
            padding-left: 18px;
        }
        .btn-tentar-novamente {
            border: 1px solid var(--erro);
            color: var(--erro);
            background: #fff;
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 13px;
            cursor: pointer;
        }

        .selos-capa {
            position: absolute;
            top: 4px;
            left: 4px;
            display: flex;
            flex-direction: column;
            gap: 2px;
            align-items: flex-start;
        }
        .grade-fotos .thumb .selo-capa,
        .grade-fotos .thumb .selo-sugestao {
            display: none;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 6px;
            line-height: 1.4;
        }
        .grade-fotos .thumb .selo-capa { background: var(--azul); color: #fff; }
        .grade-fotos .thumb .selo-sugestao { background: var(--vazio-borda); color: #fff; }
        .grade-fotos .thumb.capa-ativa .selo-capa { display: inline-block; }
        .grade-fotos .thumb.capa-sugerida .selo-sugestao { display: inline-block; }
        .grade-fotos .thumb.capa-ativa .btn-capa { display: none; }
        .grade-fotos .thumb .acoes-thumb {
            position: absolute;
            bottom: 4px;
            left: 4px;
            right: 4px;
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .grade-fotos .thumb .acoes-thumb button {
            background: rgba(0,0,0,.6);
            color: #fff;
            border: none;
            border-radius: 6px;
            font-size: 10px;
            padding: 3px 4px;
            cursor: pointer;
        }
        .grade-fotos .thumb .selo-editada {
            display: none;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 6px;
            line-height: 1.4;
            background: #2e7d32;
            color: #fff;
        }
        .grade-fotos .thumb.editada-ativa .selo-editada { display: inline-block; }
        .grade-fotos .thumb.editada-ativa { border: 2px solid #2e7d32; }

        .overlay-edicao {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.5);
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 16px;
        }
        .overlay-edicao.active { display: flex; }
        .painel-edicao-foto {
            background: #fff;
            border-radius: 8px;
            padding: 16px;
            max-width: 480px;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            position: relative;
        }
        .painel-edicao-foto .fechar-painel {
            position: absolute;
            top: 8px;
            right: 8px;
            background: none;
            border: none;
            font-size: 20px;
            line-height: 1;
            cursor: pointer;
        }
        .comparacao-edicao {
            display: flex;
            gap: 8px;
            margin: 12px 0;
        }
        .comparacao-edicao > div { flex: 1; min-width: 0; }
        .comparacao-edicao p {
            font-size: 11px;
            color: var(--texto-suave);
            margin: 0 0 4px;
        }
        .comparacao-edicao img {
            width: 100%;
            border-radius: 6px;
            display: block;
        }
        .selecao-itens-edicao label {
            display: block;
            font-size: 13px;
            margin: 4px 0;
        }
        .status-edicao-foto {
            font-size: 12px;
            color: var(--texto-suave);
            min-height: 14px;
            margin: 8px 0;
        }
        .botoes-edicao {
            display: flex;
            gap: 8px;
            margin-top: 8px;
            flex-wrap: wrap;
        }
        .rascunho-ativo {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            font-size: 12px;
            color: var(--texto-suave);
            margin: 0 0 12px;
        }
        .rascunho-ativo[hidden] { display: none; }
        .rascunho-ativo-salvamento { font-style: italic; }
        .rascunho-ativo-salvamento.erro-salvamento { color: var(--erro); font-style: normal; font-weight: 600; }
        .btn-salvar-novamente {
            margin-left: 8px;
            padding: 2px 8px;
            font-size: 12px;
            font-family: inherit;
            border: 1px solid var(--erro);
            border-radius: 6px;
            background: #fff;
            color: var(--erro);
            cursor: pointer;
        }
        .btn-salvar-novamente[hidden] { display: none; }
        .link-acao {
            background: none;
            border: none;
            padding: 0;
            color: inherit;
            text-decoration: underline;
            cursor: pointer;
            font-size: 12px;
            width: auto;
        }

        /* ============ Layout Lopes Premier ============ */
        body { color: var(--grafite); }
        .app { max-width: 1040px; box-shadow: none; background: var(--cinza-fundo); }
        header.topo {
            position: sticky; top: 0; z-index: 20;
            background: #fff; border-bottom: 3px solid var(--marca);
            padding: 12px 24px;
            display: grid;
            grid-template-columns: auto 1fr auto;
            grid-template-areas: "marca etapas acoes";
            align-items: center; gap: 12px 24px;
        }
        .topo-marca { grid-area: marca; display: flex; align-items: center; gap: 14px; min-width: 0; }
        .logo-lopes { height: 40px; width: auto; display: block; flex: none; }
        .topo-titulo { display: flex; flex-direction: column; line-height: 1.1; padding-left: 14px; border-left: 1px solid var(--cinza-borda); }
        header.topo .topo-app { font-size: 22px; font-weight: 800; letter-spacing: .06em; color: var(--marca); }
        .topo-sub { font-size: 13px; font-weight: 600; color: var(--texto-suave); }
        .topo-etapas { grid-area: etapas; display: flex; align-items: center; justify-content: center; gap: 14px; flex-wrap: wrap; }
        .topo-acoes { grid-area: acoes; display: flex; align-items: center; gap: 8px; justify-self: end; }
        .topo-acoes form { margin: 0; }
        .link-topo, .btn-sair {
            font-size: 13px; font-weight: 600; text-decoration: none; white-space: nowrap;
            border-radius: 8px; padding: 7px 12px; cursor: pointer; font-family: inherit;
        }
        .link-topo { color: var(--marca-escura); background: var(--marca-clara); }
        .aviso-conta { margin: 10px 16px 0; padding: 10px 12px; border-radius: 8px; background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; font-size: 14px; }
        .btn-sair { color: var(--grafite); background: #fff; border: 1px solid var(--cinza-borda); }
        /* Criar usuário (só administrador): mesmo formato, contorno na cor da marca. */
        .link-topo.link-criar { display: inline-flex; align-items: center; gap: 5px; background: #fff; color: var(--marca-escura); border: 1px solid var(--marca); }
        .link-topo.link-criar:hover { background: var(--marca-clara); }
        .link-topo .icone-mais { flex: none; }
        .passos { gap: 4px; margin: 0; padding: 0; list-style: none; }
        .passos li { display: flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: var(--texto-suave); }
        .passos li + li::before { content: ""; width: 18px; height: 2px; background: var(--cinza-borda); margin-right: 2px; }
        .passos .num {
            width: 22px; height: 22px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
            border: 2px solid var(--cinza-borda); background: #fff; font-size: 11px;
        }
        /* A regra antiga ".passos span" (barrinhas) não vale para os rótulos novos. */
        .passos .rot { width: auto; height: auto; background: none; border-radius: 0; }
        .passos li.ativo { color: var(--marca-escura); }
        .passos li.ativo .num { border-color: var(--marca); background: var(--marca); color: #fff; }
        .passos li.ativo + li::before, .passos li.ativo::before { background: var(--marca); }
        .passos li.atual .rot { color: var(--grafite); }
        .contador-fotos { font-size: 12px; padding: 4px 10px; }

        .screen { width: 100%; max-width: 880px; margin: 0 auto; padding: 24px; gap: 18px; }
        .bloco-captura {
            background: #fff; border: 1px solid var(--cinza-borda); border-radius: 12px; padding: 18px 20px;
            display: flex; flex-direction: column; gap: 10px;
        }
        .bloco-captura .cabeca { display: flex; justify-content: space-between; align-items: flex-end; gap: 12px; flex-wrap: wrap; }
        .bloco-captura h2 { font-size: 16px; margin: 0; color: var(--grafite); }
        .bloco-captura .dica { font-size: 13px; color: var(--texto-suave); margin: 2px 0 0; }
        .bloco-captura label { margin: 0; }
        #texto-livre { min-height: 190px; }
        #endereco-completo { min-height: 76px; flex: none; }
        .captura-textarea { font-size: 16px; line-height: 1.45; }
        textarea:focus, input:focus, select:focus { outline: 2px solid var(--marca); outline-offset: 0; border-color: var(--marca); }

        /* Botão Falar: microfone + texto; vermelho pulsante enquanto grava. */
        button.mic-btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 8px;
            padding: 10px 18px; border-radius: 999px; font-size: 15px; font-weight: 700;
            border: 2px solid var(--marca); background: #fff; color: var(--marca-escura); width: auto; cursor: pointer;
        }
        button.mic-btn:hover:not(:disabled) { background: var(--marca-clara); }
        button.mic-btn svg { width: 20px; height: 20px; flex: none; }
        button.mic-btn .icone-parar { display: none; }
        button.mic-btn.gravando { background: var(--marca); color: #fff; border-color: var(--marca); }
        button.mic-btn.gravando .icone-mic { display: none; }
        button.mic-btn.gravando .icone-parar { display: block; }
        button.mic-btn.gravando .ponto-gravando {
            width: 10px; height: 10px; border-radius: 50%; background: #fff; animation: pulsar 1s ease-in-out infinite;
        }
        button.mic-btn:disabled { border-color: var(--cinza-borda); color: var(--texto-suave); cursor: not-allowed; }
        @keyframes pulsar { 0%, 100% { opacity: 1; transform: scale(1); } 50% { opacity: .35; transform: scale(.7); } }

        .acoes-captura { display: flex; flex-direction: column; gap: 12px; align-items: stretch; }
        .acoes-captura button.primario { font-size: 17px; padding: 15px; border-radius: 10px; font-weight: 700; }
        .importar-ficha { margin-top: 0; }
        button.btn-importar-ficha { color: var(--marca-escura); border-color: var(--marca); }

        .bloco-endereco-informado { background: var(--marca-clara); border: 1px solid #f7b6c5; border-radius: 10px; padding: 12px 14px; }
        .bloco-endereco-informado label { color: var(--marca-escura); }
        .bloco-endereco-informado .dica-campo { font-size: 12px; color: var(--texto-suave); margin-top: 4px; }
        #endereco_informado { min-height: 56px; background: #fff; }

        @media (min-width: 900px) {
            /* Revisão: mais largura útil, campos curtos lado a lado. */
            #screen-revisao .linha-3 { grid-template-columns: repeat(3, 1fr); }
        }
        @media (max-width: 760px) {
            header.topo {
                grid-template-columns: 1fr auto;
                grid-template-areas: "marca acoes" "etapas etapas";
                padding: 10px 14px; gap: 8px 10px;
            }
            .logo-lopes { height: 30px; }
            .topo-marca { gap: 10px; }
            .topo-titulo { padding-left: 10px; }
            header.topo .topo-app { font-size: 18px; }
            .topo-sub { font-size: 11px; }
            .topo-etapas { justify-content: space-between; gap: 8px; }
            .passos li .rot { display: none; }
            .passos li.atual .rot { display: inline; }
            .link-topo, .btn-sair { padding: 6px 9px; font-size: 12px; }
            .screen { padding: 16px 14px; }
            .bloco-captura { padding: 14px; }
            button.mic-btn { width: 100%; }
        }
        .link-topo .rot-curto { display: none; }
        @media (max-width: 520px) {
            .link-topo .rot-longo { display: none; }
            .link-topo .rot-curto { display: inline; }
            #endereco-completo { min-height: 104px; }
        }
        /* Administrador em tela estreita: os três botões ganham uma linha própria,
           abaixo da marca, para que Liberações/Acessos e Criar usuário caibam inteiros. */
        @media (max-width: 640px) {
            header.topo.topo-admin { grid-template-columns: 1fr; grid-template-areas: "marca" "acoes" "etapas"; }
            header.topo.topo-admin .topo-acoes { justify-self: stretch; }
            header.topo.topo-admin .topo-acoes > * { flex: 1 1 0; min-width: 0; }
            header.topo.topo-admin .topo-acoes .link-topo,
            header.topo.topo-admin .topo-acoes .btn-sair { width: 100%; display: inline-flex; align-items: center; justify-content: center; min-height: 36px; }
        }

        /* ============ Fotos: entrega, duplicadas, recorte e marcação ============ */
        .resumo-fotos { font-size: 13px; margin: 6px 0; color: var(--texto-suave); }
        .resumo-fotos.resumo-ok { color: var(--sucesso); }
        .resumo-fotos.resumo-baixo { color: var(--vazio-borda); font-weight: 600; }
        .lista-ajuste { margin: 6px 0; }
        .lista-ajuste:empty { display: none; }
        .lista-ajuste p { font-size: 12px; color: var(--erro); margin: 2px 0; }
        .grade-fotos .thumb .selo-estado {
            position: absolute; top: 4px; left: 4px; font-size: 10px; font-weight: 700;
            padding: 2px 6px; border-radius: 999px; line-height: 1.4; color: #fff;
        }
        .grade-fotos .thumb .selo-estado.ajuste { background: var(--erro); }
        .grade-fotos .thumb .selo-estado.recortada { background: #2e7d32; }
        .grade-fotos .thumb .selo-estado.ampliada { background: #1565c0; }
        .grade-fotos .thumb.fora-do-padrao { border: 2px solid var(--erro); }
        .grade-fotos .thumb .btn-reajustar {
            position: absolute; left: 4px; bottom: 4px; font-size: 11px; padding: 2px 8px;
            width: auto; border-radius: 999px; border: none; background: rgba(0,0,0,.65); color: #fff; cursor: pointer;
        }
        .painel-duplicidades { border: 1px solid var(--vazio-borda); background: var(--vazio-fundo); border-radius: 10px; padding: 12px; margin: 10px 0; }
        .painel-duplicidades[hidden] { display: none; }
        .painel-duplicidades h4 { margin: 0 0 4px; font-size: 14px; }
        .painel-duplicidades .dica { font-size: 12px; color: var(--texto-suave); margin: 0 0 8px; }
        .par-duplicado { background: #fff; border-radius: 8px; padding: 10px; margin-top: 8px; border: 1px solid var(--cinza-borda); }
        .par-duplicado > p { font-size: 12px; margin: 0 0 8px; }
        .par-fotos { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
        .par-fotos figure { margin: 0; }
        .par-fotos img { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 6px; display: block; background: var(--cinza-fundo); }
        .par-fotos figcaption { font-size: 11px; color: var(--texto-suave); margin: 4px 0; }
        .par-fotos .acoes-par { display: flex; flex-wrap: wrap; gap: 6px; }
        .par-fotos .acoes-par button, .par-duplicado .btn-manter { width: auto; font-size: 12px; padding: 6px 10px; }
        .par-duplicado .btn-manter { margin-top: 8px; }
        .mensagem-par { font-size: 12px; color: var(--erro); min-height: 0; margin-top: 6px; }
        .mensagem-par:empty { display: none; }

        .painel-edicao-foto.painel-largo { max-width: 760px; }
        .seletor-area { position: relative; touch-action: none; user-select: none; -webkit-user-select: none; line-height: 0; }
        .seletor-area img { max-width: 100%; max-height: 60vh; display: block; margin: 0 auto; pointer-events: none; -webkit-user-drag: none; }
        .seletor-caixa {
            position: absolute; border: 2px solid #fff; outline: 1px solid rgba(0,0,0,.6);
            box-shadow: 0 0 0 9999px rgba(0,0,0,.45); cursor: move; display: none; box-sizing: border-box;
        }
        .seletor-area.marcacao .seletor-caixa { box-shadow: none; border-color: var(--marca); background: rgba(232,30,77,.18); }
        .seletor-medida { position: absolute; left: 4px; top: 4px; font-size: 11px; line-height: 1.3; background: rgba(0,0,0,.65); color: #fff; padding: 1px 6px; border-radius: 999px; }
        .seletor-medida:empty { display: none; }
        .seletor-alca { position: absolute; width: 22px; height: 22px; background: #fff; border: 2px solid var(--marca); border-radius: 50%; box-sizing: border-box; }
        .seletor-alca[data-canto="nw"] { left: -11px; top: -11px; cursor: nwse-resize; }
        .seletor-alca[data-canto="ne"] { right: -11px; top: -11px; cursor: nesw-resize; }
        .seletor-alca[data-canto="sw"] { left: -11px; bottom: -11px; cursor: nesw-resize; }
        .seletor-alca[data-canto="se"] { right: -11px; bottom: -11px; cursor: nwse-resize; }
        .resultado-recorte { display: flex; gap: 10px; align-items: center; margin: 8px 0; font-size: 12px; color: var(--texto-suave); }
        .resultado-recorte img { width: 120px; border-radius: 6px; border: 2px solid #2e7d32; }
        .aviso-custo { font-size: 12px; background: #fff7e6; border: 1px solid #f0c36d; border-radius: 8px; padding: 8px 10px; margin: 8px 0; }
        .marcacao-campos { display: grid; grid-template-columns: 1fr 1fr auto; gap: 6px; margin-top: 8px; align-items: center; }
        .marcacao-campos button { width: auto; font-size: 12px; padding: 6px 10px; }
        .lista-marcacoes { list-style: none; padding: 0; margin: 6px 0; font-size: 12px; }
        .lista-marcacoes li { display: flex; justify-content: space-between; gap: 6px; padding: 3px 0; border-bottom: 1px dashed var(--cinza-borda); }
        .lista-marcacoes button { width: auto; font-size: 11px; padding: 2px 8px; }
        .autorizacao-foto { display: flex; gap: 6px; align-items: flex-start; font-size: 12px; margin: 8px 0; }
        .autorizacao-foto input { width: auto; margin-top: 2px; }
        .entrega-fotos { text-align: left; margin: 12px 0; }
        .lista-download { display: grid; grid-template-columns: repeat(auto-fill, minmax(110px, 1fr)); gap: 8px; margin-top: 8px; }
        .lista-download figure { margin: 0; font-size: 11px; }
        .lista-download img { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 6px; display: block; }
        .lista-download a { display: inline-block; margin-top: 3px; color: var(--marca-escura); font-weight: 600; }
        @media (max-width: 520px) {
            .par-fotos { grid-template-columns: 1fr 1fr; }
            .marcacao-campos { grid-template-columns: 1fr; }
            .seletor-alca { width: 28px; height: 28px; }
            .seletor-alca[data-canto="nw"] { left: -14px; top: -14px; }
            .seletor-alca[data-canto="ne"] { right: -14px; top: -14px; }
            .seletor-alca[data-canto="sw"] { left: -14px; bottom: -14px; }
            .seletor-alca[data-canto="se"] { right: -14px; bottom: -14px; }
        }
    </style>
    <meta name="csrf-token" content="{{ csrf_token() }}">
</head>
<body>
    <div class="app">
        <header class="topo{{ auth()->user()?->ehAdministrador() ? ' topo-admin' : '' }}">
            <div class="topo-marca">
                <img src="{{ asset('img/logo-lopes-premier.png') }}" alt="Lopes Premier" class="logo-lopes" width="96" height="40">
                <div class="topo-titulo">
                    <h1 class="topo-app" style="margin:0">ASAP</h1>
                    <span class="topo-sub">Cadastro de imóvel</span>
                </div>
            </div>
            <div class="topo-etapas">
                <ol class="passos" aria-label="Etapas do cadastro">
                    <li id="passo-1" class="ativo atual"><span class="num">1</span><span class="rot">Descrição</span></li>
                    <li id="passo-2"><span class="num">2</span><span class="rot">Revisão</span></li>
                    <li id="passo-3"><span class="num">3</span><span class="rot">Fotos</span></li>
                </ol>
                <div class="contador-fotos contador-baixo" id="contador-fotos">0 / 25 fotos</div>
            </div>
            <div class="topo-acoes">
                @if (auth()->user()?->ehAdministrador())
                    <a href="{{ route('admin.acessos.index') }}" class="link-topo" title="Liberações de acesso"><span class="rot-longo">Liberações de acesso</span><span class="rot-curto">Acessos</span></a>
                    <a href="{{ route('admin.usuarios.index') }}" class="link-topo" id="btn-topo-usuarios" title="Usuários e senhas">Usuários</a>
                    <a href="{{ route('admin.usuarios.create') }}" class="link-topo link-criar" id="btn-topo-criar-usuario" title="Criar usuário"><svg class="icone-mais" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path d="M8 3v10M3 8h10" stroke="currentColor" stroke-width="2" stroke-linecap="round" fill="none"/></svg>Criar usuário</a>
                @endif
                @include('partials.minha-conta', ['classeBotao' => 'btn-sair'])
            </div>
        </header>
        @if (session('sucesso'))
            <div class="aviso-conta" role="status">{{ session('sucesso') }}</div>
        @endif

        {{-- Rascunho ativo: o ID fica na URL (?staging=N) e no localStorage —
             F5 reabre exatamente este cadastro a partir do backend. --}}
        <div class="rascunho-ativo" id="rascunho-ativo" hidden>
            <span>Rascunho <strong>#<span id="rascunho-ativo-id"></span></strong> salvo</span>
            <span class="rascunho-ativo-salvamento" id="rascunho-ativo-salvamento" role="status" aria-live="polite"></span>
            <button type="button" class="btn-salvar-novamente" id="btn-salvar-novamente" hidden>Tentar salvar novamente</button>
            <button type="button" class="link-acao" id="btn-descartar-rascunho">Iniciar novo cadastro</button>
        </div>
        <div class="banner-erro" id="banner-restauracao"></div>

        {{-- 1. CAPTURA --}}
        <section id="screen-captura" class="screen active">
            <div class="bloco-captura">
                <div class="cabeca">
                    <div>
                        <h2><label for="texto-livre" style="font-size:inherit;color:inherit">Descrição do imóvel</label></h2>
                        <p class="dica">Fale ou digite: tipo, quartos, área, vagas, valor, diferenciais…</p>
                    </div>
                    <button type="button" id="btn-mic" class="mic-btn" aria-pressed="false">
                        <svg class="icone-mic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10v1a7 7 0 0 0 14 0v-1"/><line x1="12" y1="18" x2="12" y2="22"/><line x1="8" y1="22" x2="16" y2="22"/></svg>
                        <span class="ponto-gravando" aria-hidden="true"></span>
                        <span class="mic-rotulo">Falar</span>
                        <svg class="icone-parar" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>
                    </button>
                </div>
                <textarea id="texto-livre" class="captura-textarea" placeholder="Ex.: apartamento 2 quartos em Moema, 75m², com vaga, R$ 650 mil..."></textarea>
            </div>

            {{-- Endereço completo é SEPARADO do relato falado/digitado —
                 extraído por um serviço dedicado (ExtracaoEnderecoService),
                 sempre revisável na próxima tela, nunca inventado se vier
                 incompleto. --}}
            <div class="bloco-captura">
                <div>
                    <h2><label for="endereco-completo" style="font-size:inherit;color:inherit">Endereço completo do imóvel *</label></h2>
                    <p class="dica">Rua e número, complemento, bairro, cidade - UF e CEP. Vale este campo, mesmo que a descrição cite outro endereço.</p>
                </div>
                <textarea id="endereco-completo" class="captura-textarea" rows="2" placeholder="Ex.: Rua Vergueiro, 1000, apto 52, Vila Mariana, São Paulo - SP, CEP 04101-000"></textarea>
                <div class="erro-msg" id="erro-endereco-completo"></div>
            </div>

            <div class="acoes-captura">
                <button type="button" class="primario" id="btn-processar">Processar</button>

            {{-- Entrada alternativa: ficha técnica em PDF com texto
                 selecionável. Leitura determinística no backend (sem IA,
                 sem Google); só PREENCHE a revisão — nada é salvo, gerado
                 ou publicado até o corretor revisar e continuar. --}}
            <div class="importar-ficha">
                <span class="importar-ficha-ou">ou</span>
                <input type="file" id="input-ficha-pdf" accept="application/pdf,.pdf" hidden>
                <button type="button" class="btn-importar-ficha" id="btn-importar-ficha">Importar ficha técnica em PDF</button>
                <div class="erro-msg" id="erro-importar-ficha" role="alert"></div>
            </div>
            </div>
        </section>

        {{-- 2. REVISÃO --}}
        <section id="screen-revisao" class="screen">
            <div class="banner-erro" id="aviso-extracao-falhou">Não foi possível extrair os dados automaticamente. Confira e preencha os campos manualmente antes de continuar.</div>
            <div class="banner-info" id="aviso-ficha-importada" role="status"></div>

            <div class="campo">
                <label for="tipo_imovel">Tipo de imóvel *</label>
                <select id="tipo_imovel" data-field>
                    <option value="">— selecione —</option>
                    <option value="apartamento">Apartamento</option>
                    <option value="casa">Casa</option>
                    <option value="terreno">Terreno</option>
                    <option value="comercial">Comercial</option>
                    <option value="cobertura">Cobertura</option>
                </select>
                <div class="erro-msg" id="erro-tipo_imovel"></div>
            </div>

            {{-- Subtipo: refina o tipo e define o mínimo de fotos (13 para
                 sala/salão comercial, galpão, studio e kitnet; 25 para casa,
                 sobrado e apartamento). Opções conforme o tipo. --}}
            <div class="campo" id="campo-subtipo_imovel" hidden>
                <label for="subtipo_imovel">Subtipo</label>
                <select id="subtipo_imovel" data-field>
                    <option value="">— nenhum —</option>
                </select>
                <div class="erro-msg" id="erro-subtipo_imovel"></div>
            </div>

            <div class="campo">
                <label for="negociacao">Negociação</label>
                <select id="negociacao" data-field>
                    <option value="">— selecione —</option>
                    <option value="venda">Venda</option>
                    <option value="locacao">Locação</option>
                    <option value="venda_e_locacao">Venda e locação</option>
                </select>
                <div class="erro-msg" id="erro-negociacao"></div>
            </div>

            <div class="campo">
                <label for="utilizacao">Utilização</label>
                <select id="utilizacao" data-field>
                    <option value="">— selecione —</option>
                    <option value="residencial">Residencial</option>
                    <option value="comercial">Comercial</option>
                </select>
                <div class="erro-msg" id="erro-utilizacao"></div>
            </div>

            {{-- Endereço estruturado: preenchido automaticamente a partir do
                 campo "Endereço completo do imóvel" da tela inicial
                 (ExtracaoEnderecoService), mas sempre revisável aqui à mão —
                 nunca inventamos o que não veio confirmado. --}}
            <div class="campo bloco-endereco-informado">
                <label for="endereco_informado">Endereço informado (texto original)</label>
                <textarea id="endereco_informado" data-field rows="2"></textarea>
                <div class="dica-campo">É o que foi digitado na primeira etapa. Os campos abaixo foram preenchidos a partir dele; confira e corrija se preciso.</div>
            </div>

            <div class="campo">
                <label for="logradouro">Logradouro</label>
                <input type="text" id="logradouro" data-field>
                <div class="erro-msg" id="erro-logradouro"></div>
            </div>

            <div class="linha-3">
                <div class="campo">
                    <label for="numero">Número</label>
                    <input type="text" id="numero" data-field>
                </div>
                <div class="campo">
                    <label class="checkbox-linha">
                        <input type="checkbox" id="sem_numero"> Sem número
                    </label>
                </div>
                <div class="campo">
                    <label for="complemento">Complemento</label>
                    <input type="text" id="complemento" data-field>
                </div>
            </div>

            <div class="campo">
                <label for="bairro">Bairro</label>
                <input type="text" id="bairro" data-field>
                <div class="erro-msg" id="erro-bairro"></div>
            </div>

            <div class="linha-3">
                <div class="campo">
                    <label for="cidade">Cidade</label>
                    <input type="text" id="cidade" data-field>
                    <div class="erro-msg" id="erro-cidade"></div>
                </div>
                <div class="campo">
                    <label for="estado">Estado (UF)</label>
                    <input type="text" id="estado" data-field maxlength="2" placeholder="SP">
                    <div class="erro-msg" id="erro-estado"></div>
                </div>
                <div class="campo">
                    <label for="cep">CEP</label>
                    <input type="text" id="cep" data-field>
                    <div class="erro-msg" id="erro-cep"></div>
                </div>
            </div>

            <div class="campo">
                <label for="nome_edificio">Edifício/Condomínio</label>
                <input type="text" id="nome_edificio" data-field maxlength="120" placeholder="Nome do edifício ou condomínio (opcional) — nunca entra no título">
                <div class="erro-msg" id="erro-nome_edificio"></div>
            </div>

            <div class="linha-3">
                <div class="campo">
                    <label for="metragem">Área útil (m²)</label>
                    <input type="number" step="0.01" min="0" id="metragem" data-field>
                    <div class="erro-msg" id="erro-metragem"></div>
                </div>
                <div class="campo">
                    <label for="area_total">Área total (m²)</label>
                    <input type="number" step="0.01" min="0" id="area_total" data-field>
                </div>
            </div>

            <div class="linha-icones">
                <div class="item">
                    <div class="rotulo">🛏️ Quartos</div>
                    <input type="number" min="0" id="quartos" data-field>
                </div>
                <div class="item">
                    <div class="rotulo">🚪 Suítes</div>
                    <input type="number" min="0" id="suites" data-field>
                </div>
                <div class="item">
                    <div class="rotulo">🚿 Banheiros</div>
                    <input type="number" min="0" id="banheiros" data-field>
                </div>
                <div class="item">
                    <div class="rotulo">🛋️ Salas</div>
                    <input type="number" min="0" id="salas" data-field>
                </div>
                <div class="item">
                    <div class="rotulo">🚗 Vagas</div>
                    <input type="number" min="0" id="vagas" data-field>
                </div>
            </div>

            <div class="campo">
                <label for="vagas_cobertura">Cobertura da vaga</label>
                <select id="vagas_cobertura" data-field>
                    <option value="">— selecione —</option>
                    <option value="coberta">Coberta</option>
                    <option value="descoberta">Descoberta</option>
                    <option value="mista">Mista</option>
                </select>
                <div class="erro-msg" id="erro-vagas_cobertura"></div>
            </div>

            <div class="linha-3">
                <div class="campo">
                    <label for="valor" id="rotulo-valor">Valor (R$)</label>
                    <input type="number" step="0.01" min="0" id="valor" data-field>
                </div>
                {{-- Venda e locação: cada valor no seu campo (e no seu bloco do relatório). --}}
                <div class="campo" id="campo-valor_locacao" hidden>
                    <label for="valor_locacao">Valor da locação (R$)</label>
                    <input type="number" step="0.01" min="0" id="valor_locacao" data-field>
                    <div class="erro-msg" id="erro-valor_locacao"></div>
                </div>
                <div class="campo">
                    <label for="condominio">Condomínio</label>
                    <input type="number" step="0.01" min="0" id="condominio" data-field>
                </div>
                <div class="campo">
                    <label for="iptu">IPTU</label>
                    <input type="number" step="0.01" min="0" id="iptu" data-field>
                    <label class="checkbox-linha">
                        <input type="checkbox" id="iptu_isento">
                        IPTU isento
                    </label>
                    <div class="erro-msg" id="erro-iptu"></div>
                </div>
            </div>

            <div class="campo">
                <label>Em condomínio?</label>
                <div class="toggle-grupo" data-toggle="em_condominio" data-value="">
                    <button type="button" class="toggle-opcao selecionada" data-valor="">Não informado</button>
                    <button type="button" class="toggle-opcao" data-valor="1">Sim</button>
                    <button type="button" class="toggle-opcao" data-valor="0">Não</button>
                </div>
            </div>

            {{-- "Reformado?" (booleano legado) foi removido: o estado de
                 conservação abaixo é a fonte canônica. Registros antigos só
                 com reformado=1 aparecem aqui como "Reformado". --}}
            <div class="campo">
                <label for="estado_conservacao">Estado de conservação</label>
                <select id="estado_conservacao" data-field>
                    <option value="">— selecione —</option>
                    <option value="novo">Novo</option>
                    <option value="reformado">Reformado</option>
                    <option value="usado">Usado</option>
                    <option value="a_reformar">A reformar</option>
                </select>
                <div class="erro-msg" id="erro-estado_conservacao"></div>
            </div>

            <div class="campo">
                <label id="rotulo-condicao_mobilia">Condição da mobília</label>
                {{-- Três condições distintas, seleção única. "Não informado"
                     = desconhecida (nunca presumida como "Sem mobília").
                     Armários planejados não definem a condição. --}}
                <div class="toggle-grupo" data-toggle="condicao_mobilia" data-value="" role="radiogroup" aria-labelledby="rotulo-condicao_mobilia">
                    <button type="button" class="toggle-opcao selecionada" data-valor="" role="radio" aria-checked="true">Não informado</button>
                    <button type="button" class="toggle-opcao" data-valor="mobiliado" role="radio" aria-checked="false">Mobiliado</button>
                    <button type="button" class="toggle-opcao" data-valor="semimobiliado" role="radio" aria-checked="false">Semimobiliado</button>
                    <button type="button" class="toggle-opcao" data-valor="sem_mobilia" role="radio" aria-checked="false">Sem mobília</button>
                </div>
                <div class="aviso-mobilia" id="aviso-condicao_mobilia"></div>
            </div>

            <div class="campo">
                <label for="chaves">Chaves</label>
                <input type="text" id="chaves" data-field placeholder="Ex.: com a imobiliária, com o proprietário...">
                <div class="erro-msg" id="erro-chaves"></div>
            </div>

            {{-- Só aparece após importar uma ficha técnica: o que a ficha
                 informa e não tem campo próprio na revisão (ano de
                 construção; cozinha, vagas fixa/presa, pet, itens,
                 amenidades...). O texto vai para "Observações do corretor"
                 e pode ser editado aqui antes de continuar. --}}
            <div class="dados-ficha" id="dados-ficha" hidden>
                <div class="campo">
                    <label for="ano_construcao_ficha">Ano de construção</label>
                    <input type="number" id="ano_construcao_ficha" min="1800" max="2100" step="1">
                </div>
                <div class="campo">
                    <label for="observacoes_ficha">Informações complementares da ficha</label>
                    <textarea id="observacoes_ficha" rows="7"></textarea>
                    <div class="dica-campo">Este texto vai para "Observações do corretor".</div>
                </div>
            </div>

            <div class="banner-erro" id="banner-erro-revisao"></div>

            <div class="botoes">
                <button type="button" class="secundario" id="btn-revisao-voltar">Voltar</button>
                <button type="button" class="primario" id="btn-revisao-continuar">Continuar</button>
            </div>
        </section>

        {{-- 3. FOTOS: só upload + disparo da análise. A análise em si roda num
             endpoint separado de finalizar() (POST .../analisar-fotos) — não
             finaliza o cadastro, só mescla e persiste o resultado. --}}
        <section id="screen-fotos" class="screen">
            <div class="campo">
                <label for="input-fotos" id="rotulo-fotos">Fotos do imóvel (mínimo 25, sem limite máximo)</label>
                <input type="file" id="input-fotos" accept="image/jpeg,image/png" multiple>
                <div class="aviso-sem-fotos" id="aviso-sem-fotos" role="status"></div>
                <div class="status-fotos" id="status-fotos"></div>
                <div class="aviso-fotos" id="aviso-fotos"></div>
                <div class="resumo-fotos" id="resumo-fotos" role="status" aria-live="polite"></div>
                <div class="lista-ajuste" id="lista-fora-do-padrao"></div>

                {{-- Possíveis duplicadas (assinatura do arquivo / assinatura
                     visual, sem IA): só recomendação — o captador decide. --}}
                <div class="painel-duplicidades" id="painel-duplicidades" hidden>
                    <h4>Possíveis fotos duplicadas</h4>
                    <p class="dica" id="dica-duplicidades"></p>
                    <div id="lista-duplicidades"></div>
                </div>
                <input type="file" id="input-substituir-foto" accept="image/jpeg,image/png" hidden>

                <div class="grade-fotos" id="grade-fotos-upload"></div>
            </div>

            <div class="banner-erro" id="banner-erro-analise"></div>

            <div class="botoes">
                <button type="button" class="secundario" id="btn-fotos-voltar">Voltar</button>
                <button type="button" class="primario" id="btn-analisar-fotos">Analisar fotos</button>
            </div>
        </section>

        {{-- 4. REVISÃO FINAL: só é alcançada depois que a análise (etapa 3)
             já rodou com sucesso — fotos+capa, alertas, diferenciais já
             complementados pela IA, título/descrição (ainda manuais, Etapa 4
             de geração não está conectada) e observações. --}}
        <section id="screen-revisao-final" class="screen">
            <div class="campo">
                <label>Fotos e capa</label>
                <div class="grade-fotos" id="grade-fotos"></div>
                <div class="legenda-capa" id="legenda-capa"></div>
            </div>

            <div class="banner-alerta" id="banner-alerta-fotos"></div>
            <div class="lista-alertas-fotos" id="lista-alertas-fotos"></div>

            {{-- Relatório INTERNO da análise fotográfica: recolhido por
                 padrão, nunca enviado ao anúncio, ao texto copiado, ao
                 pacote do Prontos nem a qualquer exportação pública. Sem
                 data-field: não entra no rascunho nem no payload salvo. --}}
            <details class="analise-interna" id="analise-fotografica-interna" hidden>
                <summary>Análise fotográfica — uso interno (não vai para o anúncio)</summary>
                <p class="analise-interna-aviso">Evidência bruta da análise das fotos. Serve apenas para conferência; a descrição usa somente fatos confirmados e comercialmente relevantes.</p>
                <ul id="lista-analise-fotografica-interna"></ul>
            </details>

            <div class="campo">
                <label>Diferenciais (preenchidos/complementados pela análise das fotos)</label>
                <div class="chips" id="chips-diferenciais" data-field>
                    <div class="chip" data-valor="armario_embutido">Armário embutido</div>
                    <div class="chip" data-valor="cozinha_mobiliada">Cozinha mobiliada</div>
                    <div class="chip" data-valor="portaria">Portaria</div>
                    <div class="chip" data-valor="lavabo">Lavabo</div>
                    <div class="chip" data-valor="churrasqueira">Churrasqueira</div>
                    <div class="chip" data-valor="garagem">Garagem</div>
                    <div class="chip" data-valor="quintal">Quintal</div>
                    <div class="chip" data-valor="dependencia_empregados">Dependência de empregados</div>
                    <div class="chip" data-valor="servicos">Serviços</div>
                    <div class="chip" data-valor="cozinha_americana">Cozinha americana</div>
                    <div class="chip" data-valor="piscina">Piscina</div>
                </div>
            </div>

            <div class="campo">
                <label for="titulo_site">Título para o site</label>
                <textarea id="titulo_site" data-field rows="2"></textarea>
                <div class="erro-msg" id="erro-titulo_site"></div>
            </div>

            <div class="campo">
                <label for="descricao_gerada">Descrição</label>
                <textarea id="descricao_gerada" data-field rows="4"></textarea>
                <div class="status-descricao" id="status-descricao" aria-live="polite"></div>
                {{-- Pontos para o corretor revisar (validador do backend, sem
                     IA). Refeito a cada salvamento da descrição editada. --}}
                <div class="revisao-descricao" id="revisao-descricao" aria-live="polite" hidden>
                    <p class="revisao-descricao-titulo"></p>
                    <ul class="revisao-descricao-pontos"></ul>
                </div>
                <div class="acoes-descricao">
                    {{-- Mesmo endpoint/job/validação da geração automática
                         (?regenerar=1): a descrição atual só é substituída
                         quando a nova é concluída com sucesso. --}}
                    <button type="button" class="btn-gerar-novamente" id="btn-gerar-descricao-novamente">Gerar descrição novamente</button>
                </div>
                <div class="entorno-status" id="entorno-status" aria-live="polite">
                    <span class="entorno-status-texto" id="entorno-status-texto"></span>
                    <button type="button" class="btn-pesquisar-entorno" id="btn-pesquisar-entorno">Pesquisar novamente</button>
                </div>
                <div class="entorno-resultados" id="entorno-resultados" hidden>
                    <h4>Dados de entorno encontrados</h4>
                    <div id="entorno-resultados-lista"></div>
                </div>
                <div class="erro-msg" id="erro-descricao_gerada"></div>
            </div>

            <div class="campo">
                <label for="observacoes_corretor">Observações do corretor</label>
                <textarea id="observacoes_corretor" data-field rows="3"></textarea>
                <div class="erro-msg" id="erro-observacoes_corretor"></div>
            </div>

            <div class="banner-erro" id="banner-erro-final"></div>

            <div class="botoes">
                <button type="button" class="secundario" id="btn-revisao-final-voltar">Voltar</button>
                <button type="button" class="primario" id="btn-ir-revisar-fotos">Revisar fotos</button>
            </div>
        </section>

        {{-- 5. REVISAR FOTOS (antes do relatório final): a versão FINAL de cada
             foto — a mesma do download e do ZIP. Recorte, prévia, desfazer e
             capa são os já existentes; tudo é salvo na hora. --}}
        <section id="screen-revisar-fotos" class="screen">
            <h2 style="margin:0">Revisar fotos</h2>
            <p class="dica" style="margin:0;color:var(--texto-suave);font-size:13px">Confira a versão final de cada foto. Recorte, desfaça o recorte e escolha a capa: as alterações ficam salvas e entram no relatório e no ZIP. Fotos aceitas: JPG ou PNG com pelo menos 800 × 600 px na horizontal ou 600 × 800 px na vertical; as menores são ampliadas automaticamente, sem alterar o original.</p>
            <p class="resumo-fotos" id="resumo-revisar-fotos" role="status"></p>
            <div class="lista-ajuste" id="lista-ajuste-revisar-fotos"></div>
            <div class="grade-fotos grade-revisar" id="grade-revisar-fotos"></div>
            <div class="status-fotos" id="status-revisar-fotos" role="status" aria-live="polite"></div>
            <div class="banner-erro" id="banner-erro-revisar-fotos"></div>
            <div class="botoes">
                <button type="button" class="secundario" id="btn-revisar-fotos-voltar">Voltar</button>
                <button type="button" class="primario" id="btn-concluir">Gerar relatório final</button>
            </div>
        </section>

        {{-- Prévia da versão final de uma foto (mesmo arquivo do download). --}}
        <div class="overlay-edicao" id="overlay-previa-foto">
            <div class="painel-edicao-foto painel-largo previa-foto">
                <button type="button" class="fechar-painel" id="btn-fechar-previa" title="Fechar">×</button>
                <h3 id="titulo-previa-foto">Prévia</h3>
                <img id="img-previa-foto" alt="Versão final da foto">
                <p id="texto-previa-foto" style="font-size:12px;color:var(--texto-suave)"></p>
            </div>
        </div>

        {{-- Edição opcional de foto (remoção de itens temporários via Gemini):
             sugestão -> seleção explícita -> geração assíncrona (polling) ->
             comparação original/editada -> aprovar/rejeitar/voltar ao
             original. Um único painel reaproveitado para qualquer foto. --}}
        <div class="overlay-edicao" id="overlay-edicao-foto">
            <div class="painel-edicao-foto">
                <button type="button" class="fechar-painel" id="btn-fechar-edicao" title="Fechar">×</button>
                <h3>Editar foto</h3>

                <div class="comparacao-edicao">
                    <div>
                        <p>Original</p>
                        <img id="img-edicao-original" alt="Foto original">
                    </div>
                    <div>
                        <p>Editada</p>
                        <img id="img-edicao-editada" alt="Foto editada" style="display:none">
                    </div>
                </div>

                <div class="campo" id="campo-sugestoes-edicao">
                    <label>Itens a remover (sugeridos pela análise)</label>
                    <div class="selecao-itens-edicao" id="selecao-itens-edicao"></div>
                </div>

                {{-- Marcação do captador: objeto temporário, logomarca ou
                     marca d'água (nunca defeitos ou partes do imóvel). --}}
                <div class="campo">
                    <label>Marcar na foto o que remover</label>
                    <p class="dica" style="font-size:12px;color:var(--texto-suave);margin:0 0 6px">Arraste sobre a foto (mouse ou dedo) para marcar o item. Só objetos temporários, logomarcas ou marcas d'água — as condições reais do imóvel são preservadas.</p>
                    <div class="seletor-area marcacao" id="area-marcacao">
                        <img id="img-marcacao" alt="Foto para marcar o item a remover">
                    </div>
                    <div class="marcacao-campos">
                        <select id="categoria-marcacao" aria-label="O que foi marcado"></select>
                        <input type="text" id="descricao-marcacao" maxlength="120" placeholder="Descrição (opcional)" aria-label="Descrição do item marcado">
                        <button type="button" class="secundario" id="btn-adicionar-marcacao">Adicionar marcação</button>
                    </div>
                    <ul class="lista-marcacoes" id="lista-marcacoes"></ul>
                    <label class="autorizacao-foto">
                        <input type="checkbox" id="foto-autorizada">
                        <span>Confirmo que a foto é própria ou que tenho autorização para usá-la e remover a marca.</span>
                    </label>
                </div>

                <div class="aviso-custo" id="aviso-custo-edicao" role="note"></div>

                <div class="status-edicao-foto" id="status-edicao-foto"></div>

                <div class="botoes-edicao">
                    <button type="button" class="primario" id="btn-gerar-edicao">Gerar remoção (cobrada)</button>
                    <button type="button" class="secundario" id="btn-aprovar-edicao" style="display:none">Aprovar</button>
                    <button type="button" class="secundario" id="btn-rejeitar-edicao" style="display:none">Rejeitar</button>
                    <button type="button" class="secundario" id="btn-voltar-original-edicao" style="display:none">Voltar ao original</button>
                </div>
            </div>
        </div>

        {{-- Recorte local (sem IA): o resultado já está aplicado; aqui o
             captador vê, reajusta com mouse/toque, pede outra sugestão ou desfaz. --}}
        <div class="overlay-edicao" id="overlay-recorte">
            <div class="painel-edicao-foto painel-largo">
                <button type="button" class="fechar-painel" id="btn-fechar-recorte" title="Fechar">×</button>
                <h3 id="titulo-recorte">Recorte aplicado</h3>
                <div class="resultado-recorte">
                    <img id="img-resultado-recorte" alt="Resultado do recorte">
                    <span id="texto-resultado-recorte"></span>
                </div>
                <p style="font-size:12px;color:var(--texto-suave);margin:4px 0 8px">Para reajustar, arraste a área clara ou puxe os cantos. O recorte nunca fica menor que 800 × 600 px na horizontal ou 600 × 800 px na vertical.</p>
                <div class="seletor-area" id="area-recorte">
                    <img id="img-base-recorte" alt="Foto inteira para reajustar o recorte">
                </div>
                <div class="status-edicao-foto" id="status-recorte" role="status"></div>
                <div class="botoes-edicao">
                    <button type="button" class="primario" id="btn-aplicar-ajuste">Aplicar ajuste</button>
                    <button type="button" class="secundario" id="btn-outra-sugestao">Outra sugestão</button>
                    <button type="button" class="secundario" id="btn-desfazer-recorte">Desfazer recorte</button>
                    <button type="button" class="secundario" id="btn-concluir-recorte">Concluir</button>
                </div>
            </div>
        </div>

        {{-- RELATÓRIO FINAL --}}
        {{-- Não existe integração com o Prontos nesta versão: o relatório segue
             o formulário do Prontos de cima para baixo (e, em cada linha, da
             esquerda para a direita) para o corretor lançar manualmente. A
             tela e o cadastro-prontos.txt do ZIP vêm da MESMA estrutura
             (RelatorioProntosService). Dados do proprietário não ficam no
             ASAP: aparecem como "Preencher no Prontos". --}}
        <section id="screen-sucesso" class="screen">
            <div class="entrega-caixa">
                <div class="sucesso-icone">✓</div>
                <h2>Cadastro preparado para o Prontos</h2>
                <p style="color: var(--texto-suave)">Siga o formulário do Prontos de cima para baixo e, em cada linha, da esquerda para a direita. "Copiar valor" aparece só onde há um valor para colar.</p>

                <div class="botoes">
                    <button type="button" class="primario" id="btn-copiar-tudo">Copiar todos os dados</button>
                    <button type="button" class="secundario" id="btn-baixar-zip">Baixar pacote (ZIP)</button>
                    <button type="button" class="secundario" id="btn-voltar-revisar-fotos">Voltar à revisão de fotos</button>
                    <button type="button" class="secundario" id="btn-atualizar-relatorio">Atualizar relatório</button>
                </div>
                <a id="link-gerenciar-links" href="#" hidden>Gerenciar vídeos e tour virtual deste imóvel</a>
                <div class="status-fotos" id="status-pacote-prontos" role="status" aria-live="polite"></div>

                <nav class="indice-etapas" id="indice-etapas" aria-label="Etapas do formulário do Prontos"></nav>
                <div class="relatorio-prontos" id="relatorio-prontos"></div>

                <button type="button" class="primario" id="btn-novo-cadastro">Novo cadastro</button>
            </div>
        </section>
    </div>

    <script>
        // Sessão/dispositivo: todas as chamadas à API da mesma origem levam o token CSRF
        // da sessão; se o servidor recusar o acesso (sessão encerrada ou
        // dispositivo trocado/revogado), a página sai para o login/aviso.
        (function () {
            const fetchOriginal = window.fetch.bind(window);
            const token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
            const URL_LOGIN = @json(route('login'));
            const URL_PENDENTE = @json(route('acesso.pendente'));
            const CODIGOS_ACESSO = ['nao_autenticado', 'conta_inativa', 'acesso_pendente', 'navegador_nao_autorizado'];

            window.fetch = async function (recurso, opcoes = {}) {
                const url = new URL(recurso instanceof Request ? recurso.url : String(recurso), window.location.href);
                if (url.origin === window.location.origin) {
                    const headers = new Headers(opcoes.headers || (recurso instanceof Request ? recurso.headers : undefined));
                    headers.set('X-CSRF-TOKEN', token);
                    headers.set('X-Requested-With', 'XMLHttpRequest');
                    opcoes = { ...opcoes, headers, credentials: 'same-origin' };
                }
                const resposta = await fetchOriginal(recurso, opcoes);
                if ((resposta.status === 401 || resposta.status === 403) && url.origin === window.location.origin) {
                    const corpo = await resposta.clone().json().catch(() => null);
                    if (corpo && CODIGOS_ACESSO.includes(corpo.codigo)) {
                        window.location.href = corpo.codigo === 'acesso_pendente' ? URL_PENDENTE : URL_LOGIN;
                    }
                }
                return resposta;
            };
        })();
    </script>
    <script src="{{ asset('js/asap-rascunho.js') }}?v={{ @filemtime(public_path('js/asap-rascunho.js')) }}"></script>
    <script src="{{ asset('js/asap-entorno.js') }}?v={{ @filemtime(public_path('js/asap-entorno.js')) }}"></script>
    <script src="{{ asset('js/asap-fotos.js') }}?v={{ @filemtime(public_path('js/asap-fotos.js')) }}"></script>
    <script>
        // URLs absolutas geradas pelo Laravel: funcionam tanto acessando pelo
        // domínio raiz quanto por subpasta (ex.: http://localhost/asap-imoveis/public/asap).
        const URL_EXTRAIR_IMOVEL = @json(url('/api/extrair-imovel'));
        const URL_EXTRAIR_ENDERECO = @json(url('/api/extrair-endereco'));
        const URL_IMOVEIS_STAGING = @json(url('/api/imoveis-staging'));
        const URL_IMPORTAR_FICHA = @json(url('/api/importar-ficha-tecnica'));

        // Mínimo de fotos PRONTAS para a entrega: depende do tipo/subtipo
        // confirmado no cadastro (25 ou 13). Não existe máximo.
        let minimoFotos = AsapFotos.MINIMO_RESIDENCIAL;
        // Última resposta de GET .../fotos-revisao (prontas, fora do padrão, duplicadas).
        let revisaoFotos = null;

        // O PHP do servidor tem max_file_uploads=20 (não alteramos php.ini) —
        // 10 fica bem abaixo disso, com folga, mesmo que outros campos de
        // arquivo entrem no formulário no futuro.
        const MAX_FOTOS_POR_LOTE_UPLOAD = 10;

        // ---- Estado do rascunho salvo no servidor (id do registro + contagem de fotos) ----
        let imovelStagingId = null;
        let totalFotos = 0;
        // Foto de capa ATIVA (o que realmente vale) vs. sugestão da IA — dois
        // conceitos separados, podem ser fotos diferentes.
        let fotoCapaId = null;
        let fotoCapaSugeridaId = null;
        let fotoCapaSugeridaMotivo = null;

        // ---- Campos do schema (nesta ordem visual) ----
        const CAMPOS_TEXTO = ['tipo_imovel', 'negociacao', 'utilizacao', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'estado', 'cep', 'nome_edificio', 'vagas_cobertura', 'estado_conservacao'];
        const CAMPOS_NUMERO = ['metragem', 'area_total', 'quartos', 'suites', 'banheiros', 'salas', 'vagas', 'valor', 'condominio', 'iptu'];
        const CAMPOS_TEXTAREA = ['chaves', 'titulo_site', 'descricao_gerada', 'observacoes_corretor'];
        const TOGGLES = ['em_condominio', 'condicao_mobilia'];

        // A condição da mobília escolhida pelo corretor (clique ou valor
        // já salvo no rascunho) nunca é sobrescrita pela extração.
        let condicaoMobiliaHumana = '';

        const AVISO_REVISAR_MOBILIA = 'Cadastro antigo: confirme a condição da mobília (Mobiliado, Semimobiliado ou Sem mobília).';

        function definirCondicaoMobilia(dados, origem) {
            const grupo = document.querySelector('[data-toggle="condicao_mobilia"]');
            const resultado = AsapRascunho.condicaoMobiliaParaTela(dados, { origem, escolhaHumana: condicaoMobiliaHumana });
            AsapRascunho.aplicarEscolhaUnica(grupo, resultado.valor);
            if (origem === 'rascunho') {
                condicaoMobiliaHumana = resultado.valor;
            }
            document.getElementById('aviso-condicao_mobilia').textContent = resultado.revisar ? AVISO_REVISAR_MOBILIA : '';
        }

        // ---- Rascunho ativo: ID na URL (?staging=N) + localStorage ----
        // Fonte de verdade é SEMPRE o backend: aqui só guardamos QUAL
        // rascunho reabrir (e em que etapa) depois de um F5.
        const armazenamentoLocal = (() => {
            try { return window.localStorage; } catch (e) { return null; }
        })();

        function registrarRascunhoAtivo(id) {
            if (!id) return;
            AsapRascunho.lembrarRascunhoAtivo(armazenamentoLocal, id);
            try {
                const novaUrl = AsapRascunho.urlComStaging(window.location.href, id);
                if (novaUrl !== window.location.href) {
                    window.history.replaceState(null, '', novaUrl);
                }
            } catch (e) {
                // history indisponível: o localStorage ainda reabre o rascunho.
            }
            document.getElementById('rascunho-ativo-id').textContent = id;
            document.getElementById('rascunho-ativo').hidden = false;
        }

        function esquecerRascunhoAtivo({ limparUrl }) {
            AsapRascunho.esquecerRascunhoAtivo(armazenamentoLocal, imovelStagingId);
            if (limparUrl) {
                try {
                    window.history.replaceState(null, '', AsapRascunho.urlComStaging(window.location.href, null));
                } catch (e) { /* sem history: nada a limpar */ }
            }
            document.getElementById('rascunho-ativo').hidden = true;
        }

        function mostrarTela(id) {
            document.querySelectorAll('.screen').forEach(s => s.classList.remove('active'));
            document.getElementById(id).classList.add('active');
            if (imovelStagingId) AsapRascunho.lembrarEtapa(armazenamentoLocal, imovelStagingId, id);

            const passos = {
                'screen-captura': 1,
                'screen-revisao': 2,
                'screen-fotos': 3,
                'screen-revisao-final': 3,
                'screen-revisar-fotos': 3,
                'screen-sucesso': 3,
            };
            const ativo = passos[id] || 1;
            [1, 2, 3].forEach(n => {
                const passo = document.getElementById('passo-' + n);
                passo.classList.toggle('ativo', n <= ativo);
                passo.classList.toggle('atual', n === ativo);
                if (n === ativo) passo.setAttribute('aria-current', 'step'); else passo.removeAttribute('aria-current');
            });
        }

        // ---- Captura por voz (Web Speech API) ----
        const textoLivre = document.getElementById('texto-livre');
        const btnMic = document.getElementById('btn-mic');
        const SpeechRecognitionAPI = window.SpeechRecognition || window.webkitSpeechRecognition;
        let recognition = null;
        let gravando = false;

        let transcricaoFinal = '';

        if (SpeechRecognitionAPI) {
            recognition = new SpeechRecognitionAPI();
            recognition.lang = 'pt-BR';
            recognition.continuous = true;
            recognition.interimResults = true;

            recognition.onresult = function (evento) {
                let transcricaoParcial = '';
                for (let i = evento.resultIndex; i < evento.results.length; i++) {
                    const transcript = evento.results[i][0].transcript;
                    if (evento.results[i].isFinal) {
                        transcricaoFinal += transcript + ' ';
                    } else {
                        transcricaoParcial += transcript;
                    }
                }
                textoLivre.value = transcricaoFinal + transcricaoParcial;
            };
            recognition.onerror = () => pararGravacao();
            recognition.onend = () => pararGravacao();
        }

        // Só o rótulo muda: o ícone fica no botão.
        function estadoMic(estado) {
            const rotulo = btnMic.querySelector('.mic-rotulo');
            btnMic.classList.toggle('gravando', estado === 'gravando');
            btnMic.setAttribute('aria-pressed', estado === 'gravando' ? 'true' : 'false');
            rotulo.textContent = estado === 'gravando' ? 'Gravando… toque para parar'
                : estado === 'indisponivel' ? 'Ditado indisponível neste navegador' : 'Falar';
            btnMic.title = estado === 'gravando' ? 'Parar a gravação' : (estado === 'indisponivel' ? 'Use o Chrome ou o Edge para ditar' : 'Ditar a descrição');
        }

        if (!SpeechRecognitionAPI) {
            btnMic.disabled = true;
            estadoMic('indisponivel');
        }

        function pararGravacao() {
            gravando = false;
            estadoMic('parado');
        }

        btnMic.addEventListener('click', () => {
            if (!recognition) return;
            if (gravando) {
                recognition.stop();
                pararGravacao();
                return;
            }
            gravando = true;
            transcricaoFinal = textoLivre.value.trim() ? textoLivre.value.trim() + ' ' : '';
            estadoMic('gravando');
            try {
                recognition.start();
            } catch (e) {
                pararGravacao();
            }
        });

        // ---- Preenche a tela de Revisão a partir dos dados extraídos pela IA ----
        function definirValor(id, valor) {
            const el = document.getElementById(id);
            if (!el) return;
            el.value = (valor === null || valor === undefined) ? '' : valor;
        }

        // Mescla dois objetos de extração SEM deixar um campo null/undefined
        // de "sobrepor" apagar um valor já preenchido em "base" — usado ao
        // combinar a extração do relato geral com a extração dedicada de
        // endereço: a dedicada tem prioridade QUANDO tem um valor de
        // verdade, mas nunca "vence" só por ter vindo depois se ela mesma
        // não conseguiu extrair aquele campo (retornou null).
        function mesclarPreferindoNaoNulo(base, sobrepor) {
            const resultado = { ...base };
            for (const chave in sobrepor) {
                const valor = sobrepor[chave];
                if (valor !== null && valor !== undefined) {
                    resultado[chave] = valor;
                }
            }
            return resultado;
        }

        function definirToggleValor(nome, valor) {
            const grupo = document.querySelector(`[data-toggle="${nome}"]`);
            if (!grupo) return;
            const alvo = (valor === null || valor === undefined) ? '' : (valor ? '1' : '0');
            grupo.dataset.value = alvo;
            grupo.querySelectorAll('.toggle-opcao').forEach(o => {
                o.classList.toggle('selecionada', o.dataset.valor === alvo);
            });
        }

        function definirDiferenciais(lista) {
            const selecionados = Array.isArray(lista) ? lista : [];
            document.querySelectorAll('#chips-diferenciais .chip').forEach(chip => {
                chip.classList.toggle('selecionado', selecionados.includes(chip.dataset.valor));
            });
        }

        // IPTU isento e o valor de IPTU são mutuamente exclusivos: marcar a
        // isenção sempre limpa e desabilita o campo de valor; desmarcar sempre
        // reabilita (o corretor digita o valor de novo se quiser).
        function aplicarIptuIsento(isento) {
            const checkbox = document.getElementById('iptu_isento');
            const campoIptu = document.getElementById('iptu');
            checkbox.checked = !!isento;
            campoIptu.disabled = !!isento;
            if (isento) {
                campoIptu.value = '';
            }
            atualizarDestaqueVazios();
        }

        // Rótulo do valor conforme a negociação; "Venda e locação" mostra os dois campos.
        function atualizarCamposValor() {
            const negociacao = document.getElementById('negociacao').value;
            document.getElementById('rotulo-valor').textContent = negociacao === 'locacao'
                ? 'Valor da locação (R$)'
                : (negociacao === 'venda' || negociacao === 'venda_e_locacao' ? 'Valor de venda (R$)' : 'Valor (R$)');
            document.getElementById('campo-valor_locacao').hidden = negociacao !== 'venda_e_locacao';
        }
        document.getElementById('negociacao').addEventListener('change', atualizarCamposValor);

        function preencherRevisaoComDados(dados, origem = 'rascunho') {
            definirValor('endereco_informado', dados.endereco_informado || (origem === 'rascunho' ? montarEnderecoCompleto(dados) : ''));
            definirValor('tipo_imovel', dados.tipo_imovel);
            atualizarOpcoesSubtipo(dados.subtipo_imovel);
            definirValor('negociacao', dados.negociacao);
            definirValor('utilizacao', dados.utilizacao);
            definirValor('logradouro', dados.logradouro);
            definirValor('numero', dados.numero);
            document.getElementById('sem_numero').checked = !!dados.sem_numero;
            definirValor('complemento', dados.complemento);
            definirValor('bairro', dados.bairro);
            definirValor('cidade', dados.cidade);
            definirValor('estado', dados.estado);
            definirValor('cep', dados.cep);
            definirValor('nome_edificio', dados.nome_edificio);
            definirValor('metragem', dados.metragem);
            definirValor('area_total', dados.area_total);
            definirValor('quartos', dados.quartos);
            definirValor('suites', dados.suites);
            definirValor('banheiros', dados.banheiros);
            definirValor('salas', dados.salas);
            definirValor('vagas', dados.vagas);
            definirValor('vagas_cobertura', dados.vagas_cobertura);
            definirValor('valor', dados.valor);
            definirValor('valor_locacao', dados.valor_locacao);
            atualizarCamposValor();
            definirValor('condominio', dados.condominio);
            if (dados.iptu_isento) {
                aplicarIptuIsento(true);
            } else {
                aplicarIptuIsento(false);
                definirValor('iptu', dados.iptu);
            }
            definirToggleValor('em_condominio', dados.em_condominio);
            definirValor('estado_conservacao', AsapRascunho.estadoConservacaoParaTela(dados));
            definirCondicaoMobilia(dados, origem);
            definirValor('chaves', dados.chaves);
            definirDiferenciais(dados.diferenciais);
            definirValor('observacoes_corretor', dados.observacoes_corretor);
        }

        // ---- 1 -> 2: Processar (extração via IA, com fallback manual) ----
        // Endereço completo é SEPARADO do relato falado/digitado e sempre
        // obrigatório: extraído pelo serviço dedicado (ExtracaoEnderecoService)
        // e tem prioridade sobre qualquer bairro/cidade que a extração geral
        // do relato possa ter capturado. Nunca inventa: se vier incompleto
        // ou de baixa confiança, o banner de aviso pede revisão manual — os
        // campos continuam editáveis na tela seguinte.
        const AVISO_EXTRACAO_PADRAO = document.getElementById('aviso-extracao-falhou').textContent;

        // "Endereço informado" editado na revisão volta para a primeira
        // etapa: ao voltar, o campo inferior mostra o mesmo texto.
        document.getElementById('endereco_informado').addEventListener('input', (evento) => {
            document.getElementById('endereco-completo').value = evento.target.value;
        });

        document.getElementById('btn-processar').addEventListener('click', async () => {
            const btnProcessar = document.getElementById('btn-processar');
            const aviso = document.getElementById('aviso-extracao-falhou');
            const erroEndereco = document.getElementById('erro-endereco-completo');
            const texto = textoLivre.value.trim();
            const enderecoCompleto = document.getElementById('endereco-completo').value.trim();

            aviso.classList.remove('active');
            erroEndereco.textContent = '';
            document.getElementById('aviso-ficha-importada').classList.remove('active');
            mostrarDadosFicha(null);

            if (!enderecoCompleto) {
                erroEndereco.textContent = 'Informe o endereço completo do imóvel antes de continuar.';
                return;
            }

            btnProcessar.disabled = true;
            btnProcessar.textContent = 'Processando...';

            // O endereço DIGITADO nunca se perde: vai para "Endereço
            // informado" na revisão (e para o rascunho), independente do que
            // a extração devolver. Antes, se /api/extrair-endereco falhasse
            // (IA fora, resposta inválida → HTTP 500), "dadosCombinados"
            // ficava vazio e a revisão abria sem nenhum dado de endereço.
            let dadosCombinados = {};
            let houveFalha = false;
            let enderecoSemConsulta = false;
            const COMPONENTES_ENDERECO = ['logradouro', 'numero', 'sem_numero', 'complemento', 'bairro', 'cidade', 'estado', 'cep'];

            try {
                const respostaEndereco = await fetch(URL_EXTRAIR_ENDERECO, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ texto: enderecoCompleto }),
                });

                if (!respostaEndereco.ok) throw new Error('extracao_endereco_falhou');

                const dadosEndereco = await respostaEndereco.json();
                COMPONENTES_ENDERECO.forEach(campo => {
                    if (dadosEndereco[campo] !== undefined) dadosCombinados[campo] = dadosEndereco[campo];
                });

                // Consulta indisponível: o servidor leu o que deu do próprio
                // texto. "completo: false": pede conferência — nunca finge
                // que está tudo certo.
                if (dadosEndereco.consulta_indisponivel) enderecoSemConsulta = true;
                else if (dadosEndereco.completo === false) houveFalha = true;
            } catch (e) {
                enderecoSemConsulta = true;
            }

            if (texto) {
                try {
                    const respostaImovel = await fetch(URL_EXTRAIR_IMOVEL, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ texto }),
                    });

                    if (!respostaImovel.ok) throw new Error('extracao_imovel_falhou');

                    const dadosImovel = await respostaImovel.json();
                    // Endereço dedicado tem prioridade QUANDO tem valor de
                    // verdade — mas um campo que a extração dedicada não
                    // conseguiu identificar (null) nunca apaga um valor bom
                    // que o relato geral tenha capturado (ex.: cidade).
                    dadosCombinados = mesclarPreferindoNaoNulo(dadosImovel, dadosCombinados);
                } catch (e) {
                    houveFalha = true;
                    if (!document.getElementById('observacoes_corretor').value.trim()) {
                        document.getElementById('observacoes_corretor').value = texto;
                    }
                }
            }

            dadosCombinados.endereco_informado = enderecoCompleto;
            preencherRevisaoComDados(dadosCombinados, 'extracao');

            btnProcessar.disabled = false;
            btnProcessar.textContent = 'Processar';
            if (enderecoSemConsulta) {
                aviso.textContent = 'Não foi possível consultar o serviço de endereço agora. Os campos abaixo foram preenchidos a partir do endereço digitado: confira antes de continuar.';
                aviso.classList.add('active');
            } else if (houveFalha) {
                aviso.textContent = AVISO_EXTRACAO_PADRAO;
                aviso.classList.add('active');
            }
            mostrarTela('screen-revisao');
            atualizarDestaqueVazios();
        });

        // ---- 1 -> 2: Importar ficha técnica em PDF ----
        // Leitura determinística no backend (sem IA, sem Google, nada
        // salvo): só preenche a revisão. O rascunho só é criado quando o
        // corretor revisa e clica em Continuar; fotos, análise e geração
        // seguem o fluxo atual, sempre acionadas por ele.
        function mostrarDadosFicha(dados) {
            const bloco = document.getElementById('dados-ficha');
            const ano = document.getElementById('ano_construcao_ficha');
            const observacoes = document.getElementById('observacoes_ficha');
            ano.value = dados && dados.ano_construcao ? dados.ano_construcao : '';
            observacoes.value = (dados && dados.observacoes_corretor) || '';
            bloco.hidden = !dados;
        }

        document.getElementById('btn-importar-ficha').addEventListener('click', () => {
            document.getElementById('input-ficha-pdf').click();
        });

        document.getElementById('input-ficha-pdf').addEventListener('change', async (evento) => {
            const input = evento.target;
            const arquivo = input.files && input.files[0];
            const btn = document.getElementById('btn-importar-ficha');
            const erro = document.getElementById('erro-importar-ficha');
            erro.textContent = '';
            if (!arquivo) return;

            btn.disabled = true;
            btn.textContent = 'Lendo ficha...';
            let resultado;
            try {
                const formData = new FormData();
                formData.append('ficha', arquivo);
                const resposta = await fetch(URL_IMPORTAR_FICHA, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                    body: formData,
                });
                resultado = AsapRascunho.resultadoImportacaoFicha(resposta.status, await resposta.json().catch(() => ({})));
            } catch (e) {
                resultado = AsapRascunho.resultadoImportacaoFicha(0, null);
            } finally {
                btn.disabled = false;
                btn.textContent = 'Importar ficha técnica em PDF';
                input.value = '';
            }

            if (!resultado.ok) {
                erro.textContent = resultado.mensagem;
                return;
            }

            // A ficha preenche o cadastro inteiro, endereço incluído: o texto de
            // conferência e o campo da primeira etapa passam a ser o da ficha.
            const enderecoDaFicha = montarEnderecoCompleto(resultado.dados);
            if (enderecoDaFicha) document.getElementById('endereco-completo').value = enderecoDaFicha;
            preencherRevisaoComDados({ ...resultado.dados, endereco_informado: enderecoDaFicha || document.getElementById('endereco-completo').value.trim() }, 'extracao');
            mostrarDadosFicha(resultado.dados);
            document.getElementById('aviso-extracao-falhou').classList.remove('active');
            const aviso = document.getElementById('aviso-ficha-importada');
            aviso.textContent = resultado.mensagem || 'Ficha importada. Revise os dados antes de continuar.';
            aviso.classList.add('active');
            mostrarTela('screen-revisao');
            atualizarDestaqueVazios();
        });

        // O texto complementar da ficha é editável na revisão e espelha
        // "Observações do corretor" (campo salvo no rascunho).
        document.getElementById('observacoes_ficha').addEventListener('input', (evento) => {
            const observacoes = document.getElementById('observacoes_corretor');
            observacoes.value = evento.target.value;
            observacoes.dispatchEvent(new Event('input', { bubbles: true }));
        });
        document.getElementById('ano_construcao_ficha').addEventListener('input', registrarAlteracao);

        // ---- Destaque de campos vazios ----
        function atualizarDestaqueVazios() {
            [...CAMPOS_TEXTO, ...CAMPOS_NUMERO, ...CAMPOS_TEXTAREA].forEach(id => {
                const el = document.getElementById(id);
                if (!el) return;
                // IPTU vazio por causa da isenção, ou número vazio por causa
                // de "sem número", são ausências intencionais — não campos
                // esquecidos — não faz sentido destacar como vazio.
                if (id === 'iptu' && document.getElementById('iptu_isento').checked) {
                    el.classList.remove('vazio');
                    return;
                }
                if (id === 'numero' && document.getElementById('sem_numero').checked) {
                    el.classList.remove('vazio');
                    return;
                }
                el.classList.toggle('vazio', el.value.trim() === '');
            });

            TOGGLES.forEach(nome => {
                const grupo = document.querySelector(`[data-toggle="${nome}"]`);
                grupo.classList.toggle('vazio', grupo.dataset.value === '');
            });

            const chipsBox = document.getElementById('chips-diferenciais');
            chipsBox.classList.toggle('vazio', chipsBox.querySelectorAll('.chip.selecionado').length === 0);
        }

        document.querySelectorAll('[data-field]').forEach(el => {
            el.addEventListener('input', atualizarDestaqueVazios);
            el.addEventListener('change', atualizarDestaqueVazios);
            el.addEventListener('input', registrarAlteracao);
            el.addEventListener('change', registrarAlteracao);
        });

        document.getElementById('iptu_isento').addEventListener('change', (evento) => {
            aplicarIptuIsento(evento.target.checked);
            registrarAlteracao(evento);
        });

        document.getElementById('sem_numero').addEventListener('change', (evento) => {
            if (document.getElementById('sem_numero').checked) {
                document.getElementById('numero').value = '';
            }
            atualizarDestaqueVazios();
            registrarAlteracao(evento);
        });

        // ---- Toggles de 3 estados (não informado / sim / não) ----
        document.querySelectorAll('.toggle-grupo').forEach(grupo => {
            grupo.querySelectorAll('.toggle-opcao').forEach(opcao => {
                opcao.addEventListener('click', () => {
                    // Seleção única: marca só a opção clicada.
                    AsapRascunho.aplicarEscolhaUnica(grupo, opcao.dataset.valor);
                    if (grupo.dataset.toggle === 'condicao_mobilia') {
                        condicaoMobiliaHumana = opcao.dataset.valor;
                        document.getElementById('aviso-condicao_mobilia').textContent = '';
                    }
                    atualizarDestaqueVazios();
                    registrarAlteracao();
                });
            });
        });

        // ---- Chips de diferenciais ----
        document.querySelectorAll('#chips-diferenciais .chip').forEach(chip => {
            chip.addEventListener('click', () => {
                chip.classList.toggle('selecionado');
                atualizarDestaqueVazios();
                registrarAlteracao();
            });
        });

        // ---- Coleta dos dados da tela de revisão ----
        function valorTexto(id) {
            const v = document.getElementById(id).value.trim();
            return v === '' ? null : v;
        }
        function valorNumero(id) {
            const v = document.getElementById(id).value.trim();
            return v === '' ? null : Number(v);
        }
        function valorToggle(nome) {
            const v = document.querySelector(`[data-toggle="${nome}"]`).dataset.value;
            return v === '' ? null : v === '1';
        }
        function valorEscolha(nome) {
            const v = document.querySelector(`[data-toggle="${nome}"]`).dataset.value;
            return v === '' ? null : v;
        }

        // Título/descrição só são enviados no PUT quando o corretor os
        // editou (ver AsapRascunho.aplicarCamposEditaveis) — o texto da IA
        // mora no backend e nunca pode ser apagado por um salvamento feito
        // antes de o polling trazê-lo para a tela.
        const camposTextoEditados = { titulo_site: false, descricao_gerada: false };

        function montarPayload() {
            const payload = AsapRascunho.aplicarCamposEditaveis(montarPayloadCompleto(), {
                titulo_site: document.getElementById('titulo_site').value,
                descricao_gerada: document.getElementById('descricao_gerada').value,
            }, camposTextoEditados);
            // Ano de construção vindo da ficha técnica: só é enviado quando
            // preenchido (vazio nunca apaga um ano já salvo).
            return AsapRascunho.aplicarAnoConstrucao(payload, document.getElementById('ano_construcao_ficha').value);
        }

        function montarPayloadCompleto() {
            return {
                tipo_imovel: valorTexto('tipo_imovel'),
                subtipo_imovel: valorTexto('subtipo_imovel'),
                negociacao: valorTexto('negociacao'),
                utilizacao: valorTexto('utilizacao'),
                logradouro: valorTexto('logradouro'),
                numero: valorTexto('numero'),
                sem_numero: document.getElementById('sem_numero').checked,
                complemento: valorTexto('complemento'),
                endereco_informado: valorTexto('endereco_informado'),
                bairro: valorTexto('bairro'),
                cidade: valorTexto('cidade'),
                estado: valorTexto('estado'),
                cep: valorTexto('cep'),
                nome_edificio: valorTexto('nome_edificio'),
                metragem: valorNumero('metragem'),
                area_total: valorNumero('area_total'),

                quartos: valorNumero('quartos'),
                suites: valorNumero('suites'),
                banheiros: valorNumero('banheiros'),
                salas: valorNumero('salas'),
                vagas: valorNumero('vagas'),
                vagas_cobertura: valorTexto('vagas_cobertura'),

                valor: valorNumero('valor'),
                // Só existe em "venda e locação"; nos outros casos o valor único fica em "valor".
                valor_locacao: valorTexto('negociacao') === 'venda_e_locacao' ? valorNumero('valor_locacao') : null,
                condominio: valorNumero('condominio'),
                iptu: valorNumero('iptu'),
                iptu_isento: document.getElementById('iptu_isento').checked,

                em_condominio: valorToggle('em_condominio'),
                estado_conservacao: valorTexto('estado_conservacao'),
                condicao_mobilia: valorEscolha('condicao_mobilia'),

                chaves: valorTexto('chaves'),
                diferenciais: [...document.querySelectorAll('#chips-diferenciais .chip.selecionado')].map(c => c.dataset.valor),

                titulo_site: valorTexto('titulo_site'),
                descricao_gerada: valorTexto('descricao_gerada'),
                observacoes_corretor: valorTexto('observacoes_corretor'),
            };
        }

        function limparErros() {
            document.querySelectorAll('.erro-msg').forEach(e => e.textContent = '');
        }

        // ---- Contador de fotos (visível em toda a navegação, no cabeçalho) ----
        // "Analisar fotos" fica de fato desabilitado (cinza) enquanto
        // totalFotos < minimoFotos. A validação do servidor continua ativa
        // como defesa em profundidade, mas o estado visual do botão é a
        // fonte de verdade que o corretor vê.
        function atualizarContadorFotos() {
            const revisaoAtual = revisaoFotos && revisaoFotos.total === totalFotos ? revisaoFotos : null;
            const resumo = AsapFotos.resumoContagem({
                total: totalFotos,
                minimo: minimoFotos,
                prontas: revisaoAtual ? revisaoAtual.prontas : null,
                faltam: revisaoAtual ? revisaoAtual.faltam : null,
                foraDoPadrao: revisaoAtual ? revisaoAtual.fora_do_padrao.length : 0,
            });

            const contador = document.getElementById('contador-fotos');
            contador.textContent = resumo.contador;
            contador.classList.toggle('contador-ok', resumo.ok);
            contador.classList.toggle('contador-baixo', !resumo.ok);

            const resumoEl = document.getElementById('resumo-fotos');
            resumoEl.textContent = totalFotos > 0 ? resumo.detalhe : '';
            resumoEl.classList.toggle('resumo-ok', resumo.ok);
            resumoEl.classList.toggle('resumo-baixo', !resumo.ok);
            document.getElementById('rotulo-fotos').textContent = `Fotos do imóvel (mínimo ${minimoFotos}, sem limite máximo)`;

            document.getElementById('btn-analisar-fotos').disabled = totalFotos < minimoFotos;
            document.getElementById('aviso-sem-fotos').textContent = AsapRascunho.avisoFotos(totalFotos);
        }

        // ---- Subtipo (refina o tipo e define o mínimo de fotos) ----
        function atualizarOpcoesSubtipo(valorDesejado) {
            const tipo = document.getElementById('tipo_imovel').value;
            const select = document.getElementById('subtipo_imovel');
            const atual = valorDesejado !== undefined ? (valorDesejado || '') : select.value;
            const opcoes = AsapFotos.subtiposDe(tipo);

            select.innerHTML = '<option value="">— nenhum —</option>'
                + Object.entries(opcoes).map(([valor, rotulo]) => `<option value="${valor}">${rotulo}</option>`).join('');
            select.value = AsapFotos.subtipoValido(tipo, atual) ? atual : '';
            document.getElementById('campo-subtipo_imovel').hidden = Object.keys(opcoes).length === 0;

            minimoFotos = AsapFotos.minimoFotos(tipo, select.value);
            if (revisaoFotos) revisaoFotos = null;
            atualizarContadorFotos();
        }

        document.getElementById('tipo_imovel').addEventListener('change', () => atualizarOpcoesSubtipo());
        document.getElementById('subtipo_imovel').addEventListener('change', () => atualizarOpcoesSubtipo());

        // ---- Revisão das fotos para a entrega (servidor, sem IA) ----
        const urlFoto = (fotoId, sufixo = '') => `${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos/${fotoId}${sufixo}`;

        async function carregarRevisaoFotos() {
            if (!imovelStagingId) return;
            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos-revisao`, { headers: { 'Accept': 'application/json' } });
                if (resposta.ok) aplicarRevisaoFotos(await resposta.json());
            } catch (e) {
                // Sem rede: o contador continua com o total local.
            }
        }

        function aplicarRevisaoFotos(revisao) {
            if (!revisao || typeof revisao.total !== 'number') return;
            revisaoFotos = revisao;
            minimoFotos = revisao.minimo;
            totalFotos = revisao.total;
            atualizarContadorFotos();

            const ajustadaPorId = {};
            (revisao.ajustadas || []).forEach(item => { ajustadaPorId[item.foto_id] = item.mensagem; });
            const foraPorId = {};
            document.getElementById('lista-fora-do-padrao').innerHTML = (revisao.fora_do_padrao || []).map(item => {
                foraPorId[item.foto_id] = item.mensagem;
                return `<p>${escaparHtml(item.mensagem)}</p>`;
            }).join('');

            document.querySelectorAll('#grade-fotos-upload .thumb').forEach(thumb => {
                const msg = foraPorId[thumb.dataset.fotoId];
                thumb.classList.toggle('fora-do-padrao', !!msg);
                const selo = thumb.querySelector('.selo-estado');
                if (msg) {
                    selo.hidden = false; selo.className = 'selo-estado ajuste'; selo.textContent = 'Ajustar'; selo.title = msg;
                } else if (thumb.dataset.recortada === '1') {
                    selo.hidden = false; selo.className = 'selo-estado recortada'; selo.textContent = 'Recortada'; selo.title = '';
                } else if (ajustadaPorId[thumb.dataset.fotoId]) {
                    selo.hidden = false; selo.className = 'selo-estado ampliada'; selo.textContent = '800 × 600'; selo.title = ajustadaPorId[thumb.dataset.fotoId];
                } else {
                    selo.hidden = true;
                }
            });

            renderizarDuplicidades(revisao);
        }

        function escaparHtml(texto) {
            return String(texto ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        }

        function renderizarDuplicidades(revisao) {
            const painel = document.getElementById('painel-duplicidades');
            const lista = document.getElementById('lista-duplicidades');
            const pares = revisao.duplicidades || [];
            painel.hidden = pares.length === 0;
            document.getElementById('dica-duplicidades').textContent = pares.length
                ? `Compare as miniaturas: se for a mesma foto, substitua uma delas ou use "Cortar" para destacar outra área. ${revisao.sugestao_substituicao} Se forem fotos diferentes do mesmo ambiente, mantenha as duas.`
                : '';

            lista.innerHTML = '';
            pares.forEach(par => {
                const bloco = document.createElement('div');
                bloco.className = 'par-duplicado';
                bloco.innerHTML = `
                    <p><strong>${par.tipo === 'identica' ? 'Cópia idêntica' : 'Possível cópia'}</strong> — ${escaparHtml(par.mensagem)}</p>
                    <div class="par-fotos">
                        ${par.fotos.map((f, i) => `
                            <figure>
                                <img src="${f.url}" alt="Foto ${f.numero}">
                                <figcaption>Foto ${f.numero}${f.largura ? ` · ${f.largura} × ${f.altura} px` : ''}${f.recortada ? ' · recortada' : ''}</figcaption>
                                <div class="acoes-par">
                                    <button type="button" class="secundario btn-cortar" data-foto="${f.id}" data-par="${par.fotos[1 - i].id}">Cortar</button>
                                    <button type="button" class="secundario btn-substituir" data-foto="${f.id}">Substituir foto</button>
                                </div>
                            </figure>`).join('')}
                    </div>
                    <button type="button" class="secundario btn-manter">São fotos diferentes — manter as duas</button>
                    <div class="mensagem-par" role="status"></div>
                `;
                const mensagem = bloco.querySelector('.mensagem-par');
                bloco.querySelectorAll('.btn-cortar').forEach(btn => btn.addEventListener('click', () => cortarFoto(Number(btn.dataset.foto), Number(btn.dataset.par), btn, mensagem)));
                bloco.querySelectorAll('.btn-substituir').forEach(btn => btn.addEventListener('click', () => escolherSubstituta(Number(btn.dataset.foto), mensagem)));
                bloco.querySelector('.btn-manter').addEventListener('click', () => manterAsDuas(par.fotos.map(f => f.id), mensagem));
                lista.appendChild(bloco);
            });
        }

        async function manterAsDuas(ids, mensagem) {
            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos-revisao/ignorar-duplicidade`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ fotos: ids }),
                });
                if (!resposta.ok) throw new Error();
                aplicarRevisaoFotos(await resposta.json());
            } catch (e) {
                mensagem.textContent = 'Não foi possível salvar a decisão. Tente novamente.';
            }
        }

        // ---- Substituir foto (mesma posição; capa preservada) ----
        let fotoParaSubstituir = null;
        let mensagemSubstituicao = null;

        function escolherSubstituta(fotoId, mensagem) {
            fotoParaSubstituir = fotoId;
            mensagemSubstituicao = mensagem;
            document.getElementById('input-substituir-foto').click();
        }

        document.getElementById('input-substituir-foto').addEventListener('change', async (evento) => {
            const arquivo = evento.target.files[0];
            evento.target.value = '';
            if (!arquivo || !fotoParaSubstituir) return;
            const mensagem = mensagemSubstituicao;
            mensagem.textContent = 'Enviando a nova foto...';

            const formData = new FormData();
            formData.append('fotos[]', arquivo);
            try {
                const resposta = await fetch(urlFoto(fotoParaSubstituir, '/substituir'), { method: 'POST', headers: { 'Accept': 'application/json' }, body: formData });
                const dados = await resposta.json().catch(() => ({}));
                if (!resposta.ok) throw new Error(dados.message || 'Não foi possível substituir a foto.');

                const antiga = document.querySelector(`#grade-fotos-upload .thumb[data-foto-id="${dados.substituida_id}"]`);
                const nova = criarThumbnailUpload(dados.foto);
                if (antiga) antiga.replaceWith(nova); else document.getElementById('grade-fotos-upload').appendChild(nova);
                if (fotoCapaId !== null && Number(fotoCapaId) === Number(dados.substituida_id)) fotoCapaId = dados.foto.id;
                aplicarRevisaoFotos(dados.revisao);
                document.getElementById('status-fotos').textContent = 'Foto substituída. Reanalise as fotos antes de concluir.';
            } catch (e) {
                mensagem.textContent = e.message;
            } finally {
                fotoParaSubstituir = null;
            }
        });

        // ---- Cortar: o servidor aplica na hora o recorte sugerido (sem IA) ----
        let recorteAtual = null;
        let seletorRecorte = null;

        async function cortarFoto(fotoId, parId, botao, mensagem) {
            if (botao) botao.disabled = true;
            if (mensagem) mensagem.textContent = 'Aplicando recorte...';
            try {
                const resposta = await fetch(urlFoto(fotoId, '/recorte'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(parId ? { par_foto_id: parId } : {}),
                });
                const dados = await resposta.json().catch(() => ({}));
                if (!resposta.ok) {
                    throw new Error(dados.sem_recorte_adequado
                        ? `${dados.message} ${dados.sugestao_substituicao || ''}`
                        : (dados.message || 'Não foi possível recortar a foto.'));
                }
                if (mensagem) mensagem.textContent = '';
                aplicarRecorteNaTela(dados);
                abrirEditorRecorte(dados, parId);
            } catch (e) {
                if (mensagem) mensagem.textContent = e.message;
            } finally {
                if (botao) botao.disabled = false;
            }
        }

        // Atualiza miniaturas (upload e revisão final) com a versão ativa.
        function aplicarRecorteNaTela(dados) {
            const foto = dados.foto;
            const thumb = document.querySelector(`#grade-fotos-upload .thumb[data-foto-id="${foto.id}"]`);
            if (thumb) {
                thumb.querySelector('img').src = foto.url;
                thumb.dataset.recortada = dados.recortada ? '1' : '0';
                thumb.querySelector('.btn-reajustar').hidden = !dados.recortada;
            }
            aplicarEdicaoAtivaNoThumb(foto.id, foto.edicao_ativa_id ? foto.url : null);
            if (fotosPorId[foto.id]) Object.assign(fotosPorId[foto.id], foto);
            if (dados.revisao) aplicarRevisaoFotos(dados.revisao);
        }

        function abrirEditorRecorte(dados, parId) {
            recorteAtual = { fotoId: dados.foto.id, parId: parId || null, sugestao: dados.recorte?.sugestao ?? 0, dados };
            const area = document.getElementById('area-recorte');
            const img = document.getElementById('img-base-recorte');
            if (seletorRecorte) { seletorRecorte.destruir(); seletorRecorte = null; }

            document.getElementById('status-recorte').textContent = '';
            renderizarResultadoRecorte(dados);
            document.getElementById('overlay-recorte').classList.add('active');

            img.onload = () => {
                if (seletorRecorte) seletorRecorte.destruir();
                seletorRecorte = AsapFotos.criarSeletorArea(area, img, {
                    modo: 'recorte',
                    baseLargura: dados.base_largura || img.naturalWidth,
                    baseAltura: dados.base_altura || img.naturalHeight,
                    minimo: dados.minimo,
                    inicial: dados.recorte ? { x: dados.recorte.x, y: dados.recorte.y, largura: dados.recorte.largura, altura: dados.recorte.altura } : null,
                });
            };
            img.src = dados.url_base;
        }

        function renderizarResultadoRecorte(dados) {
            const r = dados.recorte;
            document.getElementById('titulo-recorte').textContent = dados.recortada ? 'Recorte aplicado' : 'Foto sem recorte';
            const imgResultado = document.getElementById('img-resultado-recorte');
            imgResultado.src = dados.foto.url;
            imgResultado.hidden = !dados.recortada;
            document.getElementById('texto-resultado-recorte').textContent = dados.recortada && r
                ? `Versão ativa: ${r.largura} × ${r.altura} px${r.automatico ? ` (sugestão ${Number(r.sugestao) + 1} de ${r.total_sugestoes})` : ' (ajuste manual)'}. O original foi preservado.`
                : 'A foto voltou à versão anterior. O original foi preservado.';
            document.getElementById('btn-desfazer-recorte').disabled = !dados.recortada;
        }

        async function enviarRecorte(corpo, rotulo) {
            const status = document.getElementById('status-recorte');
            const botoes = document.querySelectorAll('#overlay-recorte .botoes-edicao button');
            botoes.forEach(b => b.disabled = true);
            status.textContent = rotulo;
            try {
                const resposta = await fetch(urlFoto(recorteAtual.fotoId, '/recorte'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ ...corpo, par_foto_id: recorteAtual.parId }),
                });
                const dados = await resposta.json().catch(() => ({}));
                if (!resposta.ok) throw new Error(dados.message || 'Não foi possível recortar.');
                recorteAtual.dados = dados;
                recorteAtual.sugestao = dados.recorte?.sugestao ?? recorteAtual.sugestao;
                aplicarRecorteNaTela(dados);
                renderizarResultadoRecorte(dados);
                seletorRecorte?.definir({ x: dados.recorte.x, y: dados.recorte.y, largura: dados.recorte.largura, altura: dados.recorte.altura });
                status.textContent = 'Recorte aplicado.';
            } catch (e) {
                status.textContent = e.message;
            } finally {
                botoes.forEach(b => b.disabled = false);
                document.getElementById('btn-desfazer-recorte').disabled = !recorteAtual.dados.recortada;
            }
        }

        document.getElementById('btn-aplicar-ajuste').addEventListener('click', () => {
            const ret = seletorRecorte?.obter();
            if (!ret) return;
            enviarRecorte(ret, 'Aplicando ajuste...');
        });
        document.getElementById('btn-outra-sugestao').addEventListener('click', () => {
            enviarRecorte({ sugestao: (Number(recorteAtual.sugestao) || 0) + 1 }, 'Buscando outro enquadramento...');
        });
        document.getElementById('btn-desfazer-recorte').addEventListener('click', async () => {
            const status = document.getElementById('status-recorte');
            try {
                const resposta = await fetch(urlFoto(recorteAtual.fotoId, '/recorte'), { method: 'DELETE', headers: { 'Accept': 'application/json' } });
                const dados = await resposta.json().catch(() => ({}));
                if (!resposta.ok) throw new Error(dados.message || 'Não foi possível desfazer.');
                const estado = { foto: dados.foto, recortada: false, recorte: null, revisao: dados.revisao };
                recorteAtual.dados = { ...recorteAtual.dados, ...estado };
                aplicarRecorteNaTela(estado);
                renderizarResultadoRecorte(recorteAtual.dados);
                seletorRecorte?.limpar();
                status.textContent = 'Recorte desfeito. Use "Outra sugestão" para recortar de novo.';
            } catch (e) {
                status.textContent = e.message;
            }
        });
        function fecharEditorRecorte() {
            document.getElementById('overlay-recorte').classList.remove('active');
            if (seletorRecorte) { seletorRecorte.destruir(); seletorRecorte = null; }
            // Na revisão de fotos: a grade passa a mostrar a nova versão final.
            if (document.getElementById('screen-revisar-fotos').classList.contains('active')) carregarRevisarFotos();
        }
        document.getElementById('btn-concluir-recorte').addEventListener('click', fecharEditorRecorte);
        document.getElementById('btn-fechar-recorte').addEventListener('click', fecharEditorRecorte);

        async function reabrirRecorte(fotoId) {
            try {
                const resposta = await fetch(urlFoto(fotoId, '/recorte'), { headers: { 'Accept': 'application/json' } });
                if (!resposta.ok) throw new Error();
                abrirEditorRecorte(await resposta.json(), null);
            } catch (e) {
                document.getElementById('aviso-fotos').textContent = 'Não foi possível abrir o recorte. Tente novamente.';
            }
        }

        // ---- Salva o registro em modo rascunho (cria na primeira vez, atualiza depois) ----
        async function salvarRascunho(opcoes = {}) {
            cancelarAutosave();
            const payload = montarPayload();

            // PUT no staging ativo (ID da URL/rascunho) ou POST se ainda
            // não existe. Erro HTTP lança com a resposta original.
            const dados = await AsapRascunho.enviarRascunho({
                fetch: (...args) => fetch(...args),
                base: URL_IMOVEIS_STAGING,
                id: imovelStagingId,
                payload,
                keepalive: opcoes.keepalive,
            });
            imovelStagingId = dados.id;
            registrarRascunhoAtivo(imovelStagingId);

            // O que foi enviado agora está no backend — só continua
            // "editado" se o corretor digitou mais alguma coisa durante o PUT.
            ['titulo_site', 'descricao_gerada'].forEach(campo => {
                if (campo in payload && (document.getElementById(campo).value.trim() || null) === payload[campo]) {
                    camposTextoEditados[campo] = false;
                }
            });
            houveAlteracaoNaoSalva = false;
            mostrarStatusSalvamento({ tipo: 'salvo', texto: 'alterações salvas' });
            // Descrição editada à mão: pontos refeitos pelo backend, sem IA.
            if ('revisao_descricao' in dados) renderizarRevisaoDescricao(dados);
            return dados;
        }

        // ---- Autosave: toda edição de um rascunho JÁ criado é persistida
        // (debounce) — F5 nunca perde o que o corretor digitou. Nunca cria
        // rascunho novo (isso continua só no "Continuar"/upload de fotos).
        const ATRASO_AUTOSAVE_MS = 1500;
        let houveAlteracaoNaoSalva = false;
        let restaurandoRascunho = false;

        // Indicador honesto: "alterações salvas" só depois de HTTP 2xx; em
        // erro, o motivo REAL (validação 422, HTTP 5xx ou sem conexão) e o
        // botão para tentar de novo — nunca um "não salvas" mudo.
        function mostrarStatusSalvamento(status) {
            const indicador = document.getElementById('rascunho-ativo-salvamento');
            indicador.textContent = status.texto;
            indicador.classList.toggle('erro-salvamento', status.tipo === 'erro');
            document.getElementById('btn-salvar-novamente').hidden = status.tipo !== 'erro';
        }

        const autosave = AsapRascunho.criarAutosave({
            salvar: () => salvarRascunho(),
            atrasoMs: ATRASO_AUTOSAVE_MS,
            aoMudarStatus: mostrarStatusSalvamento,
        });

        function cancelarAutosave() {
            autosave.cancelar();
        }

        function registrarAlteracao(evento) {
            if (restaurandoRascunho) return;
            const id = evento && evento.target && evento.target.id;
            if (id === 'titulo_site' || id === 'descricao_gerada') {
                camposTextoEditados[id] = true;
            }
            if (!imovelStagingId) return;
            houveAlteracaoNaoSalva = true;
            autosave.registrar();
        }

        document.getElementById('btn-salvar-novamente').addEventListener('click', () => {
            if (imovelStagingId) autosave.tentarNovamente();
        });

        // Fechou/recarregou com edição pendente: envia já (keepalive
        // sobrevive ao unload da página).
        window.addEventListener('pagehide', () => {
            if (imovelStagingId && houveAlteracaoNaoSalva) {
                salvarRascunho({ keepalive: true }).catch(() => {});
            }
        });

        // Garante que exista um rascunho salvo antes do primeiro upload de fotos.
        async function garantirRascunhoCriado() {
            if (imovelStagingId) return imovelStagingId;
            await salvarRascunho();
            return imovelStagingId;
        }

        // ---- Thumbnails de fotos já enviadas ----
        // Fase de upload (tela de fotos): miniatura simples, só com remover —
        // a capa ainda não existe (só passa a existir depois da análise).
        function criarThumbnailUpload(foto) {
            const div = document.createElement('div');
            div.className = 'thumb';
            div.dataset.fotoId = foto.id;
            const recortada = foto.edicao_ativa && foto.edicao_ativa.tipo === 'recorte';
            div.dataset.recortada = recortada ? '1' : '0';
            div.innerHTML = `
                <img src="${foto.url}" alt="Foto do imóvel">
                <span class="selo-estado" hidden></span>
                <button type="button" class="remover-foto" title="Remover foto">×</button>
                <button type="button" class="btn-reajustar" ${recortada ? '' : 'hidden'}>Reajustar</button>
            `;
            div.querySelector('.remover-foto').addEventListener('click', () => removerFoto(foto.id, div));
            div.querySelector('.btn-reajustar').addEventListener('click', () => reabrirRecorte(foto.id));
            return div;
        }

        function adicionarThumbnail(foto) {
            document.getElementById('grade-fotos-upload').appendChild(criarThumbnailUpload(foto));
        }

        // Fase de revisão final (pós-análise): miniatura com seleção de capa,
        // sem remover (pra remover, o corretor volta pra tela de fotos, o que
        // invalida a análise e exige reanalisar).
        // "Foto N" é a numeração VISUAL (posição na grade, 1-based) — nunca
        // o id interno do banco. O id interno (foto.id) continua existindo
        // só no backend/atributos internos (data-foto-id, chamadas de API);
        // nada voltado ao corretor mostra esse número.
        function criarThumbnailFinal(foto, indice) {
            const div = document.createElement('div');
            div.className = 'thumb';
            div.id = `foto-thumb-${foto.id}`;
            div.dataset.fotoId = foto.id;
            div.dataset.urlOriginal = foto.url_original;
            if (foto.edicao_ativa_id) div.classList.add('editada-ativa');

            // "Editar foto" só existe quando a foto tem ao menos uma
            // sugestão válida (o backend já filtrou por categoria permitida
            // — qualquer item aqui é, por construção, elegível) — nunca
            // oferecemos edição "no escuro", sem sugestão nenhuma.
            const temSugestaoValida = Array.isArray(foto.itens_removiveis_sugeridos) && foto.itens_removiveis_sugeridos.length > 0;

            div.innerHTML = `
                <img src="${foto.url}" alt="Foto ${indice} do imóvel">
                <span class="numero-foto">Foto ${indice}</span>
                <div class="selos-capa">
                    <span class="selo-capa">Capa selecionada</span>
                    <span class="selo-sugestao">Sugestão da IA</span>
                    <span class="selo-editada">Versão editada ativa</span>
                </div>
                <div class="acoes-thumb">
                    <button type="button" class="btn-capa" title="Definir como foto de capa">Definir capa</button>
                    <button type="button" class="btn-editar" title="Remover objeto temporário, logomarca ou marca d'água">Remover objeto</button>
                </div>
            `;
            div.querySelector('.btn-capa').addEventListener('click', () => selecionarFotoCapa(foto.id));
            div.querySelector('.btn-editar')?.addEventListener('click', () => abrirPainelEdicao(foto));
            return div;
        }

        // Mapas fotoId (interno) -> número visual ("Foto N") / dados da foto
        // — usados pela lista de alertas pra mostrar miniatura + "Foto N" e
        // rolar até a foto certa, sem nunca expor o id interno ao corretor.
        let numeroVisualPorFotoId = {};
        let fotosPorId = {};

        function popularGradeFinal(fotos) {
            const grade = document.getElementById('grade-fotos');
            grade.innerHTML = '';
            numeroVisualPorFotoId = {};
            fotosPorId = {};
            (fotos || []).forEach((foto, i) => {
                numeroVisualPorFotoId[foto.id] = i + 1;
                fotosPorId[foto.id] = foto;
                grade.appendChild(criarThumbnailFinal(foto, i + 1));
            });
            atualizarBadgesCapa();
        }

        // ---- Foto de capa: "Capa selecionada" (ativa) e "Sugestão da IA" são
        // conceitos separados — podem ser a mesma foto (os dois selos aparecem
        // juntos) ou fotos diferentes, se o corretor escolheu outra manualmente.
        function atualizarBadgesCapa() {
            document.querySelectorAll('#grade-fotos .thumb').forEach(thumb => {
                const id = Number(thumb.dataset.fotoId);
                thumb.classList.toggle('capa-ativa', fotoCapaId !== null && id === Number(fotoCapaId));
                thumb.classList.toggle('capa-sugerida', fotoCapaSugeridaId !== null && id === Number(fotoCapaSugeridaId));
            });

            const partesLegenda = [];
            if (fotoCapaSugeridaId !== null) {
                partesLegenda.push(`Sugestão da IA: ${fotoCapaSugeridaMotivo || 'foto ' + fotoCapaSugeridaId}.`);
            }
            if (fotoCapaId !== null) {
                partesLegenda.push(fotoCapaId === fotoCapaSugeridaId
                    ? 'A sugestão da IA está definida como capa selecionada.'
                    : 'Capa selecionada manualmente pelo corretor.');
            }

            document.getElementById('legenda-capa').textContent = partesLegenda.join(' ');
        }

        // Escolha manual da capa ATIVA — nunca altera a sugestão da IA, que
        // continua registrada e visível separadamente. Chamada a partir das
        // miniaturas em screen-revisao-final, então o erro aparece no banner
        // dessa tela (banner-erro-final), não em aviso-fotos (outra tela).
        async function selecionarFotoCapa(fotoId) {
            const bannerFinal = document.getElementById('banner-erro-final');
            bannerFinal.classList.remove('active');

            if (!imovelStagingId) return;

            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/foto-capa`, {
                    method: 'PUT',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ foto_id: fotoId }),
                });

                const dados = await resposta.json().catch(() => ({}));

                if (!resposta.ok) {
                    throw new Error(dados.message || 'Não foi possível definir a foto de capa.');
                }

                fotoCapaId = dados.foto_capa_id;
                fotoCapaSugeridaId = dados.foto_capa_sugerida_id;
                fotoCapaSugeridaMotivo = dados.foto_capa_motivo;
                atualizarBadgesCapa();
            } catch (e) {
                bannerFinal.textContent = e.message || 'Não foi possível definir a foto de capa. Tente novamente.';
                bannerFinal.classList.add('active');
            }
        }

        // ---- Edição de fotos com Gemini (remoção de itens temporários) ----
        // Fluxo: sugestão (por foto, vinda da análise) -> seleção EXPLÍCITA
        // do corretor -> geração assíncrona (job + polling) -> comparação
        // original/editada -> aprovar ou rejeitar. Nunca sobrescreve o
        // arquivo original — "aprovar" só troca qual versão fica ATIVA;
        // "voltar ao original" desliga a versão ativa sem apagar histórico.
        let fotoEmEdicaoId = null;
        let edicaoEmAndamentoId = null;
        let pollingEdicaoTimer = null;

        function pararPollingEdicao() {
            if (pollingEdicaoTimer) {
                clearInterval(pollingEdicaoTimer);
                pollingEdicaoTimer = null;
            }
        }

        let seletorMarcacao = null;
        let marcacoes = [];
        let gerandoEdicao = false;
        let cotaEdicao = null;

        function textoRegiao(r) {
            const pct = v => Math.round(v * 100);
            return `${pct(r.x)}–${pct(r.x + r.largura)}% da largura, ${pct(r.y)}–${pct(r.y + r.altura)}% da altura`;
        }

        function renderizarMarcacoes() {
            document.getElementById('lista-marcacoes').innerHTML = marcacoes.map((m, i) => `
                <li><span>${escaparHtml(m.rotulo)}${m.descricao ? ': ' + escaparHtml(m.descricao) : ''} — ${textoRegiao(m.regiao)}</span>
                <button type="button" class="secundario" data-remover-marcacao="${i}">Remover</button></li>`).join('');
            document.querySelectorAll('[data-remover-marcacao]').forEach(btn => btn.addEventListener('click', () => {
                marcacoes.splice(Number(btn.dataset.removerMarcacao), 1);
                renderizarMarcacoes();
            }));
        }

        function renderizarCustoEdicao() {
            const aviso = document.getElementById('aviso-custo-edicao');
            if (!cotaEdicao) { aviso.textContent = ''; return; }
            aviso.textContent = `Cada geração é uma chamada paga ao Gemini (${cotaEdicao.custo_estimado}). `
                + `Restam ${cotaEdicao.restantes_foto} nesta foto, ${cotaEdicao.restantes_imovel} neste imóvel e ${cotaEdicao.restantes_mes} no mês. `
                + 'O resultado só substitui a foto depois que você aprovar; o original é preservado.';
        }

        function mostrarResultadoEdicao(edicao) {
            const imgEditada = document.getElementById('img-edicao-editada');
            imgEditada.src = edicao.url;
            imgEditada.style.display = 'block';
            document.getElementById('btn-gerar-edicao').style.display = 'none';
            document.getElementById('btn-aprovar-edicao').style.display = 'inline-block';
            document.getElementById('btn-rejeitar-edicao').style.display = 'inline-block';
            document.getElementById('status-edicao-foto').textContent = 'Edição gerada. Compare e aprove ou rejeite.';
            imgEditada.closest('.comparacao-edicao')?.scrollIntoView({ block: 'start', behavior: 'smooth' });
        }

        async function abrirPainelEdicao(foto) {
            fotoEmEdicaoId = foto.id;
            edicaoEmAndamentoId = null;
            gerandoEdicao = false;
            marcacoes = [];
            cotaEdicao = null;
            pararPollingEdicao();

            document.getElementById('img-edicao-original').src = foto.url;
            const imgEditada = document.getElementById('img-edicao-editada');
            imgEditada.style.display = 'none';
            imgEditada.src = '';

            // Sugestões da análise: o captador só escolhe entre elas.
            const selecao = document.getElementById('selecao-itens-edicao');
            const sugestoes = foto.itens_removiveis_sugeridos || [];
            document.getElementById('campo-sugestoes-edicao').hidden = sugestoes.length === 0;
            selecao.innerHTML = sugestoes.map(item => `
                <label>
                    <input type="checkbox" class="item-sugerido"
                        data-categoria="${escaparHtml(item.categoria)}"
                        data-descricao="${escaparHtml(item.descricao)}">
                    ${escaparHtml(item.descricao)}
                </label>
            `).join('');

            // Marcação na versão ativa (é dela que a remoção parte).
            const area = document.getElementById('area-marcacao');
            const imgMarcacao = document.getElementById('img-marcacao');
            if (seletorMarcacao) { seletorMarcacao.destruir(); seletorMarcacao = null; }
            imgMarcacao.onload = () => {
                if (seletorMarcacao) seletorMarcacao.destruir();
                seletorMarcacao = AsapFotos.criarSeletorArea(area, imgMarcacao, {
                    modo: 'marcacao', baseLargura: imgMarcacao.naturalWidth, baseAltura: imgMarcacao.naturalHeight,
                });
                area.classList.add('marcacao');
            };
            imgMarcacao.src = foto.url;
            document.getElementById('descricao-marcacao').value = '';
            document.getElementById('foto-autorizada').checked = false;
            renderizarMarcacoes();

            const status = document.getElementById('status-edicao-foto');
            status.textContent = foto.edicao_ativa_id
                ? 'Esta foto já tem uma versão ativa. Uma nova remoção parte dela e só vale depois de aprovada.'
                : '';

            const btnGerar = document.getElementById('btn-gerar-edicao');
            btnGerar.style.display = 'inline-block';
            btnGerar.disabled = true;
            btnGerar.textContent = 'Gerar remoção (cobrada)';
            document.getElementById('btn-aprovar-edicao').style.display = 'none';
            document.getElementById('btn-rejeitar-edicao').style.display = 'none';
            document.getElementById('btn-voltar-original-edicao').style.display = foto.edicao_ativa_id ? 'inline-block' : 'none';
            document.getElementById('overlay-edicao-foto').classList.add('active');

            try {
                const resposta = await fetch(urlFoto(foto.id, '/itens-removiveis'), { headers: { 'Accept': 'application/json' } });
                const dados = await resposta.json();
                if (!resposta.ok) throw new Error();
                cotaEdicao = dados.cota;
                document.getElementById('categoria-marcacao').innerHTML = Object.entries(dados.categorias_manuais || {})
                    .map(([valor, rotulo]) => `<option value="${valor}">${escaparHtml(rotulo)}</option>`).join('');
                renderizarCustoEdicao();

                // Tentativa já em curso ou aguardando decisão: retoma, sem cobrar de novo.
                const pendente = dados.edicao_pendente;
                if (pendente) {
                    edicaoEmAndamentoId = pendente.id;
                    if (pendente.status === 'gerada') {
                        mostrarResultadoEdicao(pendente);
                    } else {
                        btnGerar.textContent = 'Processando...';
                        status.textContent = 'Já existe uma remoção em andamento para esta foto. Aguarde o resultado.';
                        iniciarPollingEdicao();
                        return;
                    }
                }
                btnGerar.disabled = false;
            } catch (e) {
                status.textContent = 'Não foi possível consultar o custo da edição. Feche e abra de novo.';
            }
        }

        function fecharPainelEdicao() {
            pararPollingEdicao();
            if (seletorMarcacao) { seletorMarcacao.destruir(); seletorMarcacao = null; }
            document.getElementById('overlay-edicao-foto').classList.remove('active');
        }

        document.getElementById('btn-fechar-edicao').addEventListener('click', fecharPainelEdicao);

        document.getElementById('btn-adicionar-marcacao').addEventListener('click', () => {
            const regiao = seletorMarcacao?.obterFracao();
            const status = document.getElementById('status-edicao-foto');
            if (!regiao) {
                status.textContent = 'Arraste sobre a foto para marcar o item antes de adicionar.';
                return;
            }
            const select = document.getElementById('categoria-marcacao');
            marcacoes.push({
                categoria: select.value,
                rotulo: select.options[select.selectedIndex]?.text || select.value,
                descricao: document.getElementById('descricao-marcacao').value.trim(),
                regiao,
            });
            document.getElementById('descricao-marcacao').value = '';
            seletorMarcacao.limpar();
            status.textContent = '';
            renderizarMarcacoes();
        });

        function itensSelecionadosNoPainel() {
            const sugeridos = Array.from(document.querySelectorAll('.item-sugerido:checked')).map(el => ({
                categoria: el.dataset.categoria,
                descricao: el.dataset.descricao,
            }));
            const manuais = marcacoes.map(m => ({ categoria: m.categoria, descricao: m.descricao, origem: 'manual', regiao: m.regiao }));
            return [...sugeridos, ...manuais];
        }

        function iniciarPollingEdicao() {
            pararPollingEdicao();
            pollingEdicaoTimer = setInterval(async () => {
                try {
                    const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos/${fotoEmEdicaoId}/edicoes/${edicaoEmAndamentoId}`, {
                        headers: { 'Accept': 'application/json' },
                    });
                    const dados = await resposta.json().catch(() => ({}));
                    if (!resposta.ok) return;
                    if (dados.status === 'processando' || dados.status === 'pendente') return;

                    pararPollingEdicao();
                    const status = document.getElementById('status-edicao-foto');
                    const btnGerar = document.getElementById('btn-gerar-edicao');

                    gerandoEdicao = false;
                    if (dados.status === 'gerada') {
                        mostrarResultadoEdicao(dados);
                    } else if (dados.status === 'erro') {
                        status.textContent = dados.mensagem_erro || 'Falha ao gerar a edição. Tente novamente.';
                        btnGerar.disabled = false;
                        btnGerar.textContent = 'Gerar remoção (cobrada)';
                    }
                } catch (e) {
                    // Falha transitória de rede — tenta de novo no próximo tick.
                }
            }, 3000);
        }

        document.getElementById('btn-gerar-edicao').addEventListener('click', async () => {
            // Clique repetido nunca dispara outra chamada paga: a trava local
            // vale até a resposta; o servidor também devolve a tentativa em curso.
            if (gerandoEdicao) return;
            const itens = itensSelecionadosNoPainel();
            const status = document.getElementById('status-edicao-foto');

            if (itens.length === 0) {
                status.textContent = 'Marque na foto ou selecione ao menos um item para remover.';
                return;
            }
            const temManual = itens.some(item => item.origem === 'manual');
            const autorizada = document.getElementById('foto-autorizada').checked;
            if (temManual && !autorizada) {
                status.textContent = 'Confirme que a foto é própria ou autorizada antes de gerar.';
                return;
            }

            const btn = document.getElementById('btn-gerar-edicao');
            gerandoEdicao = true;
            btn.disabled = true;
            btn.textContent = 'Processando...';
            status.textContent = 'Gerando a remoção — isso pode levar até um minuto.';

            try {
                const resposta = await fetch(urlFoto(fotoEmEdicaoId, '/edicoes'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({ itens, foto_autorizada: autorizada }),
                });

                const dados = await resposta.json().catch(() => ({}));

                if (!resposta.ok) {
                    const erros = dados.errors ? Object.values(dados.errors).flat().join(' ') : '';
                    throw new Error(erros || dados.message || 'Não foi possível iniciar a edição.');
                }

                edicaoEmAndamentoId = dados.id;
                if (cotaEdicao && resposta.status === 202) {
                    cotaEdicao = { ...cotaEdicao,
                        restantes_foto: Math.max(0, cotaEdicao.restantes_foto - 1),
                        restantes_imovel: Math.max(0, cotaEdicao.restantes_imovel - 1),
                        restantes_mes: Math.max(0, cotaEdicao.restantes_mes - 1) };
                    renderizarCustoEdicao();
                }
                if (dados.status === 'gerada') {
                    gerandoEdicao = false;
                    mostrarResultadoEdicao(dados);
                } else {
                    iniciarPollingEdicao();
                }
            } catch (e) {
                gerandoEdicao = false;
                status.textContent = e.message || 'Não foi possível iniciar a edição. Tente novamente.';
                btn.disabled = false;
                btn.textContent = 'Gerar remoção (cobrada)';
            }
        });

        // Reflete no grid qual é a versão ativa da foto sem precisar
        // reanalisar tudo de novo — urlEditada null = voltou pro original.
        function aplicarEdicaoAtivaNoThumb(fotoId, urlEditada) {
            const thumb = document.querySelector(`#grade-fotos .thumb[data-foto-id="${fotoId}"]`);
            if (!thumb) return;

            const img = thumb.querySelector('img');
            if (urlEditada) {
                img.src = urlEditada;
                thumb.classList.add('editada-ativa');
            } else {
                img.src = thumb.dataset.urlOriginal || img.src;
                thumb.classList.remove('editada-ativa');
            }
        }

        document.getElementById('btn-aprovar-edicao').addEventListener('click', async () => {
            const status = document.getElementById('status-edicao-foto');
            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos/${fotoEmEdicaoId}/edicoes/${edicaoEmAndamentoId}/aprovar`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });
                const dados = await resposta.json().catch(() => ({}));
                if (!resposta.ok) throw new Error(dados.message || 'Não foi possível aprovar a edição.');

                aplicarEdicaoAtivaNoThumb(fotoEmEdicaoId, dados.url);
                if (fotosPorId[fotoEmEdicaoId]) Object.assign(fotosPorId[fotoEmEdicaoId], { edicao_ativa_id: dados.id, url: dados.url });
                const thumbUpload = document.querySelector(`#grade-fotos-upload .thumb[data-foto-id="${fotoEmEdicaoId}"]`);
                if (thumbUpload) { thumbUpload.querySelector('img').src = dados.url; thumbUpload.dataset.recortada = '0'; thumbUpload.querySelector('.btn-reajustar').hidden = true; }
                status.textContent = 'Edição aprovada — agora é a versão ativa desta foto.';
                document.getElementById('btn-aprovar-edicao').style.display = 'none';
                document.getElementById('btn-rejeitar-edicao').style.display = 'none';
                document.getElementById('btn-voltar-original-edicao').style.display = 'inline-block';

                // Conteúdo visual ativo mudou — análise e sugestão automática
                // de capa ficaram desatualizadas (o backend já invalidou
                // fotos_analisadas_em); o corretor precisa reanalisar antes
                // de concluir o cadastro.
                const bannerAlertas = document.getElementById('banner-alerta-fotos');
                bannerAlertas.textContent = 'Uma foto foi editada. Volte à etapa de fotos e reanalise antes de concluir o cadastro.';
                bannerAlertas.classList.add('active');
            } catch (e) {
                status.textContent = e.message || 'Não foi possível aprovar a edição. Tente novamente.';
            }
        });

        document.getElementById('btn-rejeitar-edicao').addEventListener('click', async () => {
            const status = document.getElementById('status-edicao-foto');
            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos/${fotoEmEdicaoId}/edicoes/${edicaoEmAndamentoId}/rejeitar`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });
                if (!resposta.ok) {
                    const dados = await resposta.json().catch(() => ({}));
                    throw new Error(dados.message || 'Não foi possível rejeitar a edição.');
                }

                status.textContent = 'Edição rejeitada. A versão ativa da foto não mudou.';
                document.getElementById('btn-aprovar-edicao').style.display = 'none';
                document.getElementById('btn-rejeitar-edicao').style.display = 'none';
                document.getElementById('btn-gerar-edicao').style.display = 'inline-block';
                document.getElementById('btn-gerar-edicao').disabled = false;
                document.getElementById('btn-gerar-edicao').textContent = 'Gerar remoção (cobrada)';
                document.getElementById('img-edicao-editada').style.display = 'none';
            } catch (e) {
                status.textContent = e.message || 'Não foi possível rejeitar a edição. Tente novamente.';
            }
        });

        document.getElementById('btn-voltar-original-edicao').addEventListener('click', async () => {
            const status = document.getElementById('status-edicao-foto');
            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos/${fotoEmEdicaoId}/edicao-ativa`, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json' },
                });
                if (!resposta.ok && resposta.status !== 204) throw new Error('Não foi possível voltar ao original.');

                aplicarEdicaoAtivaNoThumb(fotoEmEdicaoId, null);
                if (fotosPorId[fotoEmEdicaoId]) Object.assign(fotosPorId[fotoEmEdicaoId], { edicao_ativa_id: null, url: fotosPorId[fotoEmEdicaoId].url_original });
                const thumbOriginal = document.querySelector(`#grade-fotos-upload .thumb[data-foto-id="${fotoEmEdicaoId}"]`);
                if (thumbOriginal) { thumbOriginal.querySelector('img').src = fotosPorId[fotoEmEdicaoId]?.url_original || thumbOriginal.querySelector('img').src; thumbOriginal.dataset.recortada = '0'; thumbOriginal.querySelector('.btn-reajustar').hidden = true; }
                status.textContent = 'Foto voltou a exibir a versão original.';
                document.getElementById('btn-voltar-original-edicao').style.display = 'none';
                document.getElementById('img-edicao-editada').style.display = 'none';
            } catch (e) {
                status.textContent = e.message || 'Não foi possível voltar ao original. Tente novamente.';
            }
        });

        async function removerFoto(fotoId, elementoThumb) {
            const avisoFotos = document.getElementById('aviso-fotos');
            avisoFotos.textContent = '';

            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos/${fotoId}`, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json' },
                });

                if (!resposta.ok) throw new Error('remover_foto_falhou');

                const dados = await resposta.json();
                totalFotos = dados.total_fotos;
                elementoThumb.remove();
                if (dados.revisao) aplicarRevisaoFotos(dados.revisao);

                // O backend já limpa foto_capa_id e/ou foto_capa_sugerida_id
                // (FKs nullOnDelete) se a foto removida era a ativa e/ou a
                // sugerida — espelha isso no estado do front, cada uma por si.
                if (fotoCapaId !== null && Number(fotoId) === Number(fotoCapaId)) {
                    fotoCapaId = null;
                }
                if (fotoCapaSugeridaId !== null && Number(fotoId) === Number(fotoCapaSugeridaId)) {
                    fotoCapaSugeridaId = null;
                    fotoCapaSugeridaMotivo = null;
                }

                atualizarContadorFotos();
                atualizarBadgesCapa();
                document.getElementById('status-fotos').textContent = `Foto removida. Total: ${totalFotos}/${minimoFotos}.`;
            } catch (e) {
                avisoFotos.textContent = 'Não foi possível remover a foto. Tente novamente.';
            }
        }

        // ---- Upload de fotos ----
        // Corta um array em lotes de tamanho fixo (o último lote pode ser menor).
        function dividirEmLotes(itens, tamanho) {
            const lotes = [];
            for (let i = 0; i < itens.length; i += tamanho) {
                lotes.push(itens.slice(i, i + tamanho));
            }
            return lotes;
        }

        // O texto nativo do <input type="file"> (ex.: "5 arquivos selecionados")
        // volta para "Escolher arquivos" assim que resetamos evento.target.value
        // após o upload — por isso NUNCA usamos esse texto como feedback. A fonte
        // única de verdade é totalFotos/#contador-fotos (vindo do servidor); o
        // #status-fotos abaixo é só uma mensagem transitória sobre o progresso.
        document.getElementById('input-fotos').addEventListener('change', async (evento) => {
            const arquivos = [...evento.target.files];
            const avisoFotos = document.getElementById('aviso-fotos');
            const statusFotos = document.getElementById('status-fotos');
            avisoFotos.textContent = '';

            if (!arquivos.length) return;

            const quantidadeSelecionada = arquivos.length;

            if (!document.getElementById('tipo_imovel').value) {
                avisoFotos.textContent = 'Selecione o tipo de imóvel antes de enviar fotos.';
                evento.target.value = '';
                return;
            }

            try {
                await garantirRascunhoCriado();
            } catch (e) {
                avisoFotos.textContent = 'Não foi possível salvar o rascunho do cadastro. Tente novamente.';
                evento.target.value = '';
                return;
            }

            // O PHP do servidor tem max_file_uploads=20 (não mexemos no
            // php.ini) — selecionar 25 fotos de uma vez faz o PHP descartar a
            // requisição e devolver HTML em vez de JSON. Dividimos em lotes de
            // no máximo MAX_FOTOS_POR_LOTE_UPLOAD e enviamos um de cada vez,
            // em SEQUÊNCIA (nunca em paralelo) pro MESMO endpoint de sempre —
            // isso preserva a ordem das fotos, já que o backend numera "ordem"
            // com base na maior ordem já salva no momento de cada request.
            const lotes = dividirEmLotes(arquivos, MAX_FOTOS_POR_LOTE_UPLOAD);

            evento.target.disabled = true;

            let enviadas = 0;

            for (let i = 0; i < lotes.length; i++) {
                const lote = lotes[i];
                const rotuloLote = lotes.length > 1 ? ` (lote ${i + 1}/${lotes.length})` : '';
                statusFotos.textContent = `Enviando ${enviadas + lote.length}/${quantidadeSelecionada} foto(s)...${rotuloLote}`;

                const formData = new FormData();
                lote.forEach(arquivo => formData.append('fotos[]', arquivo));

                // Camada de rede: só cobre falha de conexão/timeout ou corpo
                // que não é JSON — nunca deixa uma exceção crua chegar até o
                // usuário. Em qualquer falha, interrompe os PRÓXIMOS lotes,
                // mas preserva grade/contador do que já foi enviado com sucesso.
                let resposta;
                let dados;
                try {
                    resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/fotos`, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json' },
                        body: formData,
                    });
                    dados = await resposta.json();
                } catch (e) {
                    console.error('Falha de rede ou resposta não-JSON no upload de fotos:', e);
                    statusFotos.textContent = '';
                    avisoFotos.textContent = enviadas > 0
                        ? `Não foi possível conectar ao servidor${rotuloLote}. ${enviadas} de ${quantidadeSelecionada} foto(s) já enviada(s) foram preservadas — selecione o restante e tente de novo.`
                        : 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.';
                    evento.target.value = '';
                    evento.target.disabled = false;
                    return;
                }

                // Erro de validação/servidor (4xx/5xx): a mensagem do Laravel
                // já é segura para exibir (nunca é um stack trace de JS).
                if (!resposta.ok) {
                    statusFotos.textContent = '';
                    const mensagem = dados.message || 'Falha ao enviar fotos. Tente novamente.';
                    avisoFotos.textContent = enviadas > 0
                        ? `${mensagem}${rotuloLote} ${enviadas} de ${quantidadeSelecionada} foto(s) já enviada(s) foram preservadas — selecione o restante e tente de novo.`
                        : mensagem;
                    evento.target.value = '';
                    evento.target.disabled = false;
                    return;
                }

                // Contrato esperado de ImovelStagingFotoController::store():
                // { fotos: [{id, caminho, ordem, url}], total_fotos: number }.
                // Nunca assumimos isso com optional chaining/array vazio — se o
                // formato vier diferente do esperado é um erro real (ex.: resposta
                // 2xx sem corpo válido por algum proxy/limite de upload no meio do
                // caminho), não um caso de "0 fotos" a esconder silenciosamente.
                if (!Array.isArray(dados.fotos) || typeof dados.total_fotos !== 'number') {
                    console.error('Resposta do upload de fotos em formato inesperado:', dados);
                    statusFotos.textContent = '';
                    avisoFotos.textContent = enviadas > 0
                        ? `O servidor respondeu em um formato inesperado${rotuloLote}. ${enviadas} de ${quantidadeSelecionada} foto(s) já enviada(s) foram preservadas — tente enviar o restante novamente.`
                        : 'O servidor respondeu em um formato inesperado. Tente novamente; se persistir, avise o suporte.';
                    evento.target.value = '';
                    evento.target.disabled = false;
                    return;
                }

                dados.fotos.forEach(adicionarThumbnail);
                totalFotos = dados.total_fotos;
                enviadas += lote.length;
                atualizarContadorFotos();
                if (dados.revisao) aplicarRevisaoFotos(dados.revisao);
            }

            statusFotos.textContent = `${quantidadeSelecionada} foto(s) enviada(s) com sucesso. Total: ${totalFotos}/${minimoFotos}.`;
            evento.target.value = '';
            evento.target.disabled = false;
        });

        // ---- 1. Revisão (dados objetivos) -> 2. Fotos ----
        // Toda troca de etapa de um rascunho já criado persiste antes o que
        // está na tela — se o salvamento falhar, o corretor fica onde está
        // (com a mensagem) em vez de perder a edição silenciosamente.
        async function salvarAntesDeTrocarEtapa(bannerEl) {
            if (!imovelStagingId) return true;
            bannerEl.classList.remove('active');
            try {
                await salvarRascunho();
                return true;
            } catch (e) {
                let mensagem = 'Não foi possível salvar as alterações. Tente novamente.';
                if (e.resposta && e.resposta.status === 422) {
                    const dadosErro = await e.resposta.json().catch(() => ({}));
                    Object.entries(dadosErro.errors || {}).forEach(([campo, mensagens]) => {
                        const el = document.getElementById('erro-' + campo);
                        if (el) el.textContent = mensagens.join(' ');
                    });
                    mensagem = dadosErro.message || 'Corrija os campos destacados antes de mudar de etapa.';
                }
                bannerEl.textContent = mensagem;
                bannerEl.classList.add('active');
                return false;
            }
        }

        document.getElementById('btn-revisao-voltar').addEventListener('click', async () => {
            if (await salvarAntesDeTrocarEtapa(document.getElementById('banner-erro-revisao'))) {
                mostrarTela('screen-captura');
            }
        });

        document.getElementById('btn-revisao-continuar').addEventListener('click', async () => {
            const btn = document.getElementById('btn-revisao-continuar');
            const bannerRevisao = document.getElementById('banner-erro-revisao');
            limparErros();
            bannerRevisao.classList.remove('active');
            btn.disabled = true;
            btn.textContent = 'Salvando...';

            try {
                await salvarRascunho();

                // Endereço confirmado alimenta a busca de entorno e ano de
                // construção (mesmos serviços já existentes, reutilizados no
                // backend) — nunca trava a continuação do cadastro se falhar,
                // é um enriquecimento em segundo plano.
                try {
                    await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/enriquecer-localizacao`, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json' },
                    });
                } catch (erroEnriquecimento) {
                    console.error('Falha ao enriquecer localização/ano de construção:', erroEnriquecimento);
                }

                mostrarTela('screen-fotos');
                carregarRevisaoFotos();
            } catch (e) {
                if (e.resposta && e.resposta.status === 422) {
                    const dados = await e.resposta.json();
                    Object.entries(dados.errors || {}).forEach(([campo, mensagens]) => {
                        const el = document.getElementById('erro-' + campo);
                        if (el) el.textContent = mensagens.join(' ');
                    });
                    bannerRevisao.textContent = dados.message || 'Corrija os campos destacados antes de continuar.';
                } else {
                    bannerRevisao.textContent = 'Não foi possível salvar os dados. Tente novamente.';
                }
                bannerRevisao.classList.add('active');
            } finally {
                btn.disabled = false;
                btn.textContent = 'Continuar';
            }
        });

        // ---- 3. Analisar fotos -> 4. Revisão final ----
        document.getElementById('btn-fotos-voltar').addEventListener('click', async () => {
            if (await salvarAntesDeTrocarEtapa(document.getElementById('banner-erro-analise'))) {
                mostrarTela('screen-revisao');
            }
        });

        // Aplica o resultado de analisar-fotos() na revisão final: fotos+capa,
        // alertas, e diferenciais complementados pela IA. Só populamos isso
        // DEPOIS da resposta chegar — nunca antes, pra não sugerir que a IA já
        // opinou sobre algo que ainda não analisou.
        // Rola até a miniatura da foto e a destaca temporariamente — nunca
        // expõe o id interno, só usa "foto-thumb-{id}" como âncora de DOM.
        function destacarFotoTemporariamente(fotoId) {
            const thumb = document.getElementById(`foto-thumb-${fotoId}`);
            if (!thumb) return;

            thumb.scrollIntoView({ behavior: 'smooth', block: 'center' });
            thumb.classList.add('destaque-temporario');
            setTimeout(() => thumb.classList.remove('destaque-temporario'), 2000);
        }

        // Cada alerta mostra: miniatura (quando vinculado a uma foto),
        // "Foto N" (numeração VISUAL, nunca o id interno) e a mensagem sem
        // nenhum identificador embutido — o backend já garante isso, mas o
        // texto nunca é montado aqui concatenando id nenhum. Alertas gerais
        // (sem foto_id) continuam permitidos, só sem miniatura/número.
        // Observações brutas da análise fotográfica: só no bloco interno
        // recolhido (textContent — nunca HTML), nunca em campo do anúncio.
        function renderizarAnaliseFotograficaInterna(observacoes) {
            const bloco = document.getElementById('analise-fotografica-interna');
            const lista = document.getElementById('lista-analise-fotografica-interna');
            const itens = Array.isArray(observacoes) ? observacoes.filter(o => typeof o === 'string' && o.trim() !== '') : [];
            lista.innerHTML = '';
            itens.forEach(texto => {
                const li = document.createElement('li');
                li.textContent = texto;
                lista.appendChild(li);
            });
            bloco.open = false;
            bloco.hidden = itens.length === 0;
        }

        function renderizarAlertasFotos(alertas) {
            const lista = document.getElementById('lista-alertas-fotos');
            lista.innerHTML = '';

            alertas.forEach(alerta => {
                const fotoId = alerta.foto_id ?? null;
                const numero = fotoId !== null ? numeroVisualPorFotoId[fotoId] : null;
                const foto = fotoId !== null ? fotosPorId[fotoId] : null;

                const item = document.createElement('div');
                item.className = 'alerta-item' + (foto ? ' clicavel' : '');

                item.innerHTML = `
                    ${foto ? `<img src="${foto.url}" alt="Miniatura da foto ${numero}">` : ''}
                    <div class="alerta-texto">
                        ${numero !== null ? `<span class="alerta-foto-numero">Foto ${numero}:</span>` : ''}
                        ${alerta.mensagem}
                    </div>
                `;

                if (foto) {
                    item.addEventListener('click', () => destacarFotoTemporariamente(fotoId));
                }

                lista.appendChild(item);
            });
        }

        function aplicarResultadoAnalise(dados) {
            popularGradeFinal(dados.fotos || []);

            fotoCapaId = dados.foto_capa_id ?? null;
            fotoCapaSugeridaId = dados.foto_capa_sugerida_id ?? null;
            fotoCapaSugeridaMotivo = dados.foto_capa_motivo ?? null;
            atualizarBadgesCapa();

            renderizarAlertasFotos(dados.alertas_fotos_normalizados || []);
            renderizarAnaliseFotograficaInterna(dados.observacoes_visuais);

            // diferenciais_uniao é calculado no backend a cada resposta —
            // união (sem duplicatas) entre o que veio da fala/digitação
            // (diferenciais) e o que a análise de fotos detectou agora mesmo
            // (diferenciais_fotos, sempre a mais recente, nunca acumulada de
            // análises antigas). É isso, não "diferenciais" puro, que a
            // revisão final precisa exibir.
            definirDiferenciais(dados.diferenciais_uniao);
            renderizarEntornoStatus(dados.entorno_status);
            atualizarDestaqueVazios();
        }

        // ---- Entorno: categoria sem dado nunca vira texto público ----
        // Só aviso interno + "Pesquisar novamente" (reutiliza o endpoint de
        // enriquecimento com ?forcar=1). A descrição já gerada/editada não é
        // tocada pela pesquisa: para incluir os dados novos, o corretor usa
        // "Gerar descrição novamente" (a atual só é trocada no sucesso).
        function renderizarResultadosEntorno(entornoStatus) {
            const painel = document.getElementById('entorno-resultados');
            const lista = document.getElementById('entorno-resultados-lista');
            if (!painel || !lista) return;
            const resultados = AsapEntorno.resultadosEntorno(entornoStatus);
            lista.innerHTML = '';
            resultados.forEach(categoria => {
                const bloco = document.createElement('div');
                bloco.className = 'entorno-resultados-categoria';
                bloco.dataset.categoria = categoria.chave;
                const titulo = document.createElement('strong');
                titulo.textContent = categoria.rotulo;
                const itens = document.createElement('ul');
                categoria.itens.forEach(texto => {
                    const li = document.createElement('li');
                    li.textContent = texto; // dado externo: nunca innerHTML
                    itens.appendChild(li);
                });
                bloco.append(titulo, itens);
                lista.appendChild(bloco);
            });
            painel.hidden = resultados.length === 0;
        }

        function renderizarEntornoStatus(entornoStatus, mensagemExtra) {
            const caixa = document.getElementById('entorno-status');
            if (!caixa) return;
            // Falha na pesquisa (status null) não apaga resultados já exibidos.
            if (entornoStatus) renderizarResultadosEntorno(entornoStatus);
            const resumo = AsapEntorno.resumirEntorno(entornoStatus);
            const texto = [resumo.mensagem, mensagemExtra || ''].filter(Boolean).join(' ');
            document.getElementById('entorno-status-texto').textContent = texto;
            document.getElementById('btn-pesquisar-entorno').hidden = !resumo.podePesquisar;
            caixa.classList.toggle('ativo', resumo.exibir || Boolean(mensagemExtra));
        }

        async function pesquisarEntornoNovamente() {
            if (!imovelStagingId) return;
            const botao = document.getElementById('btn-pesquisar-entorno');
            botao.disabled = true;
            botao.textContent = 'Pesquisando...';
            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/enriquecer-localizacao?forcar=1`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });
                const dados = await resposta.json().catch(() => ({}));
                if (!resposta.ok) {
                    renderizarEntornoStatus(null, dados.message || 'Não foi possível pesquisar o entorno agora. Tente novamente.');
                    return;
                }
                const descricaoPreenchida = document.getElementById('descricao_gerada').value.trim() !== '';
                const aposPesquisa = AsapEntorno.aposPesquisaBemSucedida(dados.entorno_status, descricaoPreenchida);
                renderizarEntornoStatus(dados.entorno_status, aposPesquisa.mensagem);
                if (aposPesquisa.oferecerRegeneracao) {
                    document.getElementById('btn-gerar-descricao-novamente').focus();
                }
            } catch (e) {
                renderizarEntornoStatus(null, 'Não foi possível pesquisar o entorno agora. Tente novamente.');
            } finally {
                botao.disabled = false;
                botao.textContent = 'Pesquisar novamente';
            }
        }
        document.getElementById('btn-pesquisar-entorno').addEventListener('click', pesquisarEntornoNovamente);

        // ---- Geração assíncrona da descrição (título é síncrono/imediato) ----
        // A decisão (preencher? parar? mostrar erro?) é pura e testada em
        // tests/js — AsapRascunho.decidirDescricao. O polling é um ciclo
        // único e cancelável (AsapRascunho.criarPolling): respostas de um
        // ciclo cancelado são descartadas e uma falha ao aplicar na tela
        // nunca mata o ciclo em silêncio.
        const pollingDescricao = AsapRascunho.criarPolling({
            intervaloMs: 3000,
            // Consulta pendurada é abandonada (e abortada) — nunca prende a
            // tela em "Gerando descrição...".
            tempoLimiteMs: 15000,
            consultar: async () => {
                if (!imovelStagingId) return null;
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/status-descricao`, {
                    headers: { 'Accept': 'application/json' },
                    cache: 'no-store',
                    signal: (typeof AbortSignal !== 'undefined' && AbortSignal.timeout) ? AbortSignal.timeout(15000) : undefined,
                });
                if (!resposta.ok) return null; // falha transitória: tenta no próximo ciclo
                return await resposta.json();
            },
            aoReceber: (dados) => aplicarStatusDescricao(dados),
        });

        function pararPollingDescricao() {
            pollingDescricao.parar();
        }

        // Aba em segundo plano tem timers estrangulados pelo navegador —
        // ao voltar, consulta na hora em vez de esperar o próximo ciclo.
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') pollingDescricao.verificarAgora();
        });

        function renderizarStatusDescricao(exibir, erro, aoTentarNovamente = tentarNovamenteDescricao) {
            const statusEl = document.getElementById('status-descricao');
            if (!statusEl) return;

            if (exibir === 'gerando') {
                statusEl.innerHTML = '<span class="status-descricao-texto">Gerando descrição...</span>';
                return;
            }

            if (exibir === 'erro') {
                statusEl.innerHTML = `
                    <span class="status-descricao-texto status-descricao-erro"></span>
                    <button type="button" class="btn-tentar-novamente" id="btn-tentar-novamente-descricao">Tentar novamente</button>
                `;
                statusEl.querySelector('.status-descricao-erro').textContent = erro || 'Não foi possível gerar a descrição.';
                document.getElementById('btn-tentar-novamente-descricao').addEventListener('click', aoTentarNovamente);
                return;
            }

            statusEl.innerHTML = '';
        }

        // Aplica na TELA uma resposta (POST de geração, GET de polling ou
        // GET completo da restauração). Nunca sobrescreve texto já
        // presente no campo. Devolve true se ainda há geração em andamento.
        // Lista "Revise os pontos abaixo" (texto seguro: textContent).
        function renderizarRevisaoDescricao(dados) {
            const bloco = document.getElementById('revisao-descricao');
            if (!bloco) return;
            const revisao = AsapRascunho.decidirRevisaoDescricao(dados);
            bloco.hidden = !revisao.visivel;
            bloco.querySelector('.revisao-descricao-titulo').textContent = revisao.mensagem;
            const lista = bloco.querySelector('.revisao-descricao-pontos');
            lista.replaceChildren(...revisao.pontos.map((ponto) => {
                const item = document.createElement('li');
                item.textContent = ponto;
                return item;
            }));
        }

        function aplicarStatusDescricao(dados) {
            renderizarRevisaoDescricao(dados);
            const campoTitulo = document.getElementById('titulo_site');
            const campoDescricao = document.getElementById('descricao_gerada');

            const decisao = AsapRascunho.decidirDescricao({
                titulo: campoTitulo.value,
                descricao: campoDescricao.value,
            }, dados);

            // Status primeiro: uma falha ao mexer nos demais campos nunca
            // pode deixar "Gerando descrição..." na tela depois de um erro.
            renderizarStatusDescricao(decisao.exibir, decisao.erro);

            if (decisao.titulo !== null) campoTitulo.value = decisao.titulo;
            if (decisao.descricao !== null) campoDescricao.value = decisao.descricao;

            atualizarDestaqueVazios();

            return decisao.continuarPolling;
        }

        // Para chamadas FORA do ciclo de polling: aplica e liga/desliga o polling.
        function processarStatusDescricao(dados) {
            if (aplicarStatusDescricao(dados)) {
                pollingDescricao.iniciar();
            } else {
                pollingDescricao.parar();
            }
        }

        async function tentarNovamenteDescricao() {
            if (!imovelStagingId) return;
            renderizarStatusDescricao('gerando', null);
            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/gerar-titulo-descricao`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });
                if (resposta.ok) {
                    processarStatusDescricao(await resposta.json());
                } else {
                    renderizarStatusDescricao('erro', 'Não foi possível iniciar a geração da descrição.');
                }
            } catch (erroTentativa) {
                console.error('Falha ao tentar gerar a descrição novamente:', erroTentativa);
                renderizarStatusDescricao('erro', 'Não foi possível conectar ao servidor.');
            }
        }

        // ---- "Gerar descrição novamente" ----
        // Fluxo REAL de geração (mesmo endpoint, job, fatos consolidados e
        // validação), com ?regenerar=1: o corretor não apaga nada. A
        // descrição atual fica na tela (somente leitura) e no banco até a
        // nova ser concluída; em falha, continua intacta e o motivo real
        // aparece com "Tentar novamente".
        const BOTAO_REGENERAR_TEXTO = 'Gerar descrição novamente';
        let regenerandoDescricao = false;

        function definirRegenerando(ativo) {
            regenerandoDescricao = ativo;
            const botao = document.getElementById('btn-gerar-descricao-novamente');
            botao.disabled = ativo;
            botao.textContent = ativo ? 'Gerando descrição...' : BOTAO_REGENERAR_TEXTO;
            // Sem edição concorrente: o texto exibido é o que será trocado.
            document.getElementById('titulo_site').readOnly = ativo;
            document.getElementById('descricao_gerada').readOnly = ativo;
        }

        // Aplica uma resposta do backend durante a regeneração. Devolve true
        // enquanto a geração estiver em andamento.
        function aplicarRegeneracao(dados) {
            const decisao = AsapRascunho.decidirRegeneracao(dados);
            if (decisao.exibir !== 'erro') renderizarRevisaoDescricao(dados);

            if (decisao.exibir === 'erro') {
                renderizarStatusDescricao('erro', decisao.erro, regenerarDescricao);
            } else {
                renderizarStatusDescricao(decisao.exibir, null);
            }

            if (decisao.titulo !== null) document.getElementById('titulo_site').value = decisao.titulo;
            if (decisao.descricao !== null) document.getElementById('descricao_gerada').value = decisao.descricao;
            if (decisao.titulo !== null || decisao.descricao !== null) {
                // O texto na tela é o que está salvo no backend.
                camposTextoEditados.titulo_site = false;
                camposTextoEditados.descricao_gerada = false;
            }

            if (!decisao.continuarPolling) definirRegenerando(false);
            atualizarDestaqueVazios();

            return decisao.continuarPolling;
        }

        const pollingRegeneracao = AsapRascunho.criarPolling({
            intervaloMs: 3000,
            tempoLimiteMs: 15000,
            consultar: async () => {
                if (!imovelStagingId) return null;
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/status-descricao`, {
                    headers: { 'Accept': 'application/json' },
                    cache: 'no-store',
                    signal: (typeof AbortSignal !== 'undefined' && AbortSignal.timeout) ? AbortSignal.timeout(15000) : undefined,
                });
                if (!resposta.ok) return null;
                return await resposta.json();
            },
            aoReceber: (dados) => aplicarRegeneracao(dados),
        });

        async function regenerarDescricao() {
            if (!imovelStagingId || regenerandoDescricao) return;
            const bannerFinal = document.getElementById('banner-erro-final');
            definirRegenerando(true);
            renderizarStatusDescricao('gerando', null);
            pollingDescricao.parar();

            // Fatos atualizados: o que está na tela é salvo antes de gerar
            // (inclusive uma edição manual da descrição, que vira a base a
            // ser substituída).
            if (!(await salvarAntesDeTrocarEtapa(bannerFinal))) {
                definirRegenerando(false);
                renderizarStatusDescricao('erro', 'As alterações não foram salvas; a descrição não foi gerada.', regenerarDescricao);
                return;
            }

            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/gerar-titulo-descricao?regenerar=1`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });
                const dados = await resposta.json().catch(() => ({}));
                if (!resposta.ok) {
                    definirRegenerando(false);
                    renderizarStatusDescricao('erro', dados.message || `Não foi possível iniciar a geração (HTTP ${resposta.status}).`, regenerarDescricao);
                    return;
                }
                if (aplicarRegeneracao(dados)) pollingRegeneracao.iniciar();
            } catch (erro) {
                console.error('Falha ao gerar a descrição novamente:', erro);
                definirRegenerando(false);
                renderizarStatusDescricao('erro', 'Não foi possível conectar ao servidor.', regenerarDescricao);
            }
        }

        document.getElementById('btn-gerar-descricao-novamente').addEventListener('click', regenerarDescricao);

        document.getElementById('btn-analisar-fotos').addEventListener('click', async () => {
            const btn = document.getElementById('btn-analisar-fotos');
            const bannerAnalise = document.getElementById('banner-erro-analise');
            bannerAnalise.classList.remove('active');

            if (!imovelStagingId) {
                bannerAnalise.textContent = 'Cadastro não foi salvo corretamente. Volte e tente novamente.';
                bannerAnalise.classList.add('active');
                return;
            }

            btn.disabled = true;
            // Indicador claro de processamento — pode levar alguns segundos
            // (a análise roda em vários lotes de fotos).
            btn.textContent = 'Analisando fotos...';

            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/analisar-fotos`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });

                const dados = await resposta.json().catch(() => ({}));

                if (!resposta.ok) {
                    // Erro da IA mantém o corretor na etapa das fotos, com mensagem amigável.
                    bannerAnalise.textContent = dados.message || 'Não foi possível analisar as fotos. Tente novamente.';
                    bannerAnalise.classList.add('active');
                    return;
                }

                aplicarResultadoAnalise(dados);
                mostrarTela('screen-revisao-final');

                // Endpoint dedicado (não roda dentro de analisar-fotos) —
                // só preenche título/descrição se estiverem vazios; nunca
                // trava o fluxo se falhar (o corretor preenche manualmente).
                try {
                    const respostaTexto = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/gerar-titulo-descricao`, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json' },
                    });
                    if (respostaTexto.ok) {
                        processarStatusDescricao(await respostaTexto.json());
                    }
                } catch (erroTexto) {
                    console.error('Falha ao gerar título/descrição automaticamente:', erroTexto);
                }
            } catch (e) {
                console.error('Erro ao analisar fotos:', e);
                bannerAnalise.textContent = 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.';
                bannerAnalise.classList.add('active');
            } finally {
                btn.disabled = totalFotos < minimoFotos;
                btn.textContent = 'Analisar fotos';
            }
        });

        // ---- 5. Revisão final -> Revisar fotos -> Relatório final ----
        // O polling da descrição NÃO para ao voltar: se o job concluir
        // enquanto o corretor está em outra etapa, o texto já está no campo
        // quando ele retornar à revisão final.
        document.getElementById('btn-revisao-final-voltar').addEventListener('click', async () => {
            if (await salvarAntesDeTrocarEtapa(document.getElementById('banner-erro-final'))) {
                mostrarTela('screen-fotos');
            }
        });

        // Erros de validação do salvamento viram mensagens nos campos.
        async function salvarParaAvancar() {
            try {
                await salvarRascunho();
            } catch (e) {
                if (e.resposta && e.resposta.status === 422) {
                    const dadosErro = await e.resposta.json();
                    Object.entries(dadosErro.errors || {}).forEach(([campo, mensagens]) => {
                        const el = document.getElementById('erro-' + campo);
                        if (el) el.textContent = mensagens.join(' ');
                    });
                    throw new Error(dadosErro.message || 'Corrija os campos destacados antes de continuar.');
                }
                throw new Error('Não foi possível salvar os dados. Tente novamente.');
            }
        }

        // Revisão final -> Revisar fotos (antes de gerar o relatório).
        document.getElementById('btn-ir-revisar-fotos').addEventListener('click', async () => {
            const btn = document.getElementById('btn-ir-revisar-fotos');
            const bannerFinal = document.getElementById('banner-erro-final');
            limparErros();
            bannerFinal.classList.remove('active');

            // Descrição vazia nunca conclui (o backend também recusa).
            if (regenerandoDescricao) {
                bannerFinal.textContent = 'Aguarde a geração da descrição terminar antes de continuar.';
                bannerFinal.classList.add('active');
                return;
            }
            if (!AsapRascunho.podeConcluir(document.getElementById('descricao_gerada').value)) {
                document.getElementById('erro-descricao_gerada').textContent = 'A descrição é obrigatória para concluir o cadastro.';
                bannerFinal.textContent = 'A descrição está vazia. Gere ou escreva a descrição antes de continuar.';
                bannerFinal.classList.add('active');
                return;
            }

            btn.disabled = true;
            try {
                await salvarParaAvancar();
                mostrarTela('screen-revisar-fotos');
                carregarRevisarFotos();
            } catch (e) {
                bannerFinal.textContent = e.message || 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.';
                bannerFinal.classList.add('active');
            } finally {
                btn.disabled = false;
            }
        });

        document.getElementById('btn-revisar-fotos-voltar').addEventListener('click', () => {
            mostrarTela('screen-revisao-final');
        });

        // ---- Revisar fotos: versão final de cada foto (mesma do download/ZIP) ----
        let dadosRevisarFotos = null;

        async function buscarDadosEntrega() {
            const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/pacote-prontos`, { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
            if (!resposta.ok) throw new Error('pacote_prontos_falhou');
            return resposta.json();
        }

        async function carregarRevisarFotos() {
            const status = document.getElementById('status-revisar-fotos');
            status.textContent = 'Carregando fotos...';
            try {
                dadosRevisarFotos = await buscarDadosEntrega();
                renderizarRevisarFotos(dadosRevisarFotos.fotos);
                status.textContent = '';
            } catch (e) {
                status.textContent = 'Não foi possível carregar as fotos. Tente novamente.';
            }
        }

        function textoVersao(versao) {
            return versao === 'recorte' ? 'recortada' : (versao === 'remocao' ? 'editada' : 'original');
        }

        function renderizarRevisarFotos(fotos) {
            const resumo = AsapFotos.resumoContagem({
                total: fotos.total, minimo: fotos.minimo, prontas: fotos.prontas, faltam: fotos.faltam,
                foraDoPadrao: (fotos.pendentes || []).length,
            });
            const resumoEl = document.getElementById('resumo-revisar-fotos');
            resumoEl.textContent = resumo.detalhe;
            resumoEl.classList.toggle('resumo-ok', resumo.ok);
            resumoEl.classList.toggle('resumo-baixo', !resumo.ok);
            document.getElementById('lista-ajuste-revisar-fotos').innerHTML = (fotos.pendentes || [])
                .map(p => `<p>Foto ${p.numero}: ${escaparHtml(p.motivo)}</p>`).join('');

            const todas = [
                ...fotos.itens.map(item => ({ ...item, numero: item.numero_revisao, pronta: true })),
                ...(fotos.pendentes || []).map(p => ({ id: p.id, numero: p.numero, url: p.url, versao: p.versao, pronta: false, motivo: p.motivo })),
            ].sort((a, b) => a.numero - b.numero);

            const grade = document.getElementById('grade-revisar-fotos');
            grade.innerHTML = todas.map(f => `
                <div class="thumb${f.capa ? ' capa-ativa' : ''}${f.pronta ? '' : ' precisa-ajuste'}" data-foto-id="${f.id}" data-numero="${f.numero}">
                    <img src="${escaparHtml(f.url)}" alt="Foto ${f.numero} — versão final" loading="lazy">
                    <span class="numero-foto">Foto ${f.numero}</span>
                    <div class="selos-capa"><span class="selo-capa">Capa</span></div>
                    <div class="info-foto">${f.pronta
                        ? `${escaparHtml(f.arquivo)} · ${f.largura} × ${f.altura} px · ${textoVersao(f.versao)}${f.ajustada ? ' · ampliada' : ''}`
                        : `Precisa de ajuste: ${escaparHtml(f.motivo)}`}</div>
                    <div class="acoes-revisar">
                        <button type="button" class="secundario" data-acao="ver">Ver</button>
                        ${f.capa || !f.pronta ? '' : '<button type="button" class="secundario" data-acao="capa">Definir capa</button>'}
                        ${f.versao === 'recorte'
                            ? '<button type="button" class="secundario" data-acao="reajustar">Reajustar recorte</button><button type="button" class="secundario" data-acao="desfazer">Desfazer recorte</button>'
                            : '<button type="button" class="secundario" data-acao="recortar">Recortar</button>'}
                    </div>
                </div>`).join('');

            grade.querySelectorAll('.thumb').forEach(thumb => {
                const foto = todas.find(f => String(f.id) === thumb.dataset.fotoId);
                thumb.querySelectorAll('[data-acao]').forEach(botao => botao.addEventListener('click', () => acaoRevisarFoto(botao.dataset.acao, foto, botao)));
            });
        }

        async function acaoRevisarFoto(acao, foto, botao) {
            const status = document.getElementById('status-revisar-fotos');
            if (acao === 'ver') {
                document.getElementById('titulo-previa-foto').textContent = `Foto ${foto.numero}`;
                document.getElementById('img-previa-foto').src = foto.url;
                document.getElementById('texto-previa-foto').textContent = foto.pronta
                    ? `Versão final: ${foto.arquivo}, ${foto.largura} × ${foto.altura} px (${textoVersao(foto.versao)}). É o mesmo arquivo do download e do ZIP.`
                    : `Precisa de ajuste: ${foto.motivo}`;
                document.getElementById('overlay-previa-foto').classList.add('active');
                return;
            }
            if (acao === 'recortar') { await cortarFoto(foto.id, null, botao, status); return; }
            if (acao === 'reajustar') { await reabrirRecorte(foto.id); return; }

            botao.disabled = true;
            try {
                if (acao === 'desfazer') {
                    const resposta = await fetch(urlFoto(foto.id, '/recorte'), { method: 'DELETE', headers: { 'Accept': 'application/json' } });
                    const dados = await resposta.json().catch(() => ({}));
                    if (!resposta.ok) throw new Error(dados.message || 'Não foi possível desfazer o recorte.');
                    aplicarRecorteNaTela({ foto: dados.foto, recortada: false, recorte: null, revisao: dados.revisao });
                    status.textContent = `Recorte da foto ${foto.numero} desfeito.`;
                } else if (acao === 'capa') {
                    const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/foto-capa`, {
                        method: 'PUT',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify({ foto_id: foto.id }),
                    });
                    const dados = await resposta.json().catch(() => ({}));
                    if (!resposta.ok) throw new Error(dados.message || 'Não foi possível definir a capa.');
                    fotoCapaId = dados.foto_capa_id;
                    atualizarBadgesCapa();
                    status.textContent = `Foto ${foto.numero} definida como capa.`;
                }
                await carregarRevisarFotos();
            } catch (e) {
                status.textContent = e.message;
            } finally {
                botao.disabled = false;
            }
        }

        document.getElementById('btn-fechar-previa').addEventListener('click', () => {
            document.getElementById('overlay-previa-foto').classList.remove('active');
        });

        // Revisar fotos -> Gerar relatório final (mesmas validações de antes no servidor).
        document.getElementById('btn-concluir').addEventListener('click', async () => {
            const btn = document.getElementById('btn-concluir');
            const banner = document.getElementById('banner-erro-revisar-fotos');
            limparErros();
            banner.classList.remove('active');

            if (regenerandoDescricao) {
                banner.textContent = 'Aguarde a geração da descrição terminar antes de gerar o relatório.';
                banner.classList.add('active');
                return;
            }
            if (!AsapRascunho.podeConcluir(document.getElementById('descricao_gerada').value)) {
                banner.textContent = 'A descrição está vazia. Volte à etapa anterior e gere ou escreva a descrição.';
                banner.classList.add('active');
                return;
            }

            btn.disabled = true;
            btn.textContent = 'Gerando relatório...';

            try {
                await salvarParaAvancar();

                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${imovelStagingId}/finalizar`, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                });
                const dados = await resposta.json().catch(() => ({}));

                if (resposta.status === 200 || resposta.status === 201) {
                    pararPollingDescricao();
                    pollingRegeneracao.parar();
                    // Concluído: F5 nesta tela (URL ?staging=N) ainda mostra
                    // o relatório, mas abrir /asap de novo começa um cadastro novo.
                    AsapRascunho.esquecerRascunhoAtivo(armazenamentoLocal, imovelStagingId);
                    mostrarTela('screen-sucesso');
                    carregarPacoteProntos();
                    return;
                }

                throw new Error(dados.message || ('Erro inesperado ao gerar o relatório (status ' + resposta.status + ').'));
            } catch (e) {
                banner.textContent = e.message || 'Não foi possível conectar ao servidor. Verifique sua conexão e tente novamente.';
                banner.classList.add('active');
            } finally {
                btn.disabled = false;
                btn.textContent = 'Gerar relatório final';
            }
        });

        // ---- Relatório final (sem integração real com o Prontos) ----
        // Renderiza a MESMA estrutura que gera o cadastro-prontos.txt do ZIP
        // (RelatorioProntosService): etapas → blocos → linhas → campos.
        let textoCompletoPacoteProntos = '';

        async function carregarPacoteProntos() {
            const status = document.getElementById('status-pacote-prontos');
            status.textContent = 'Carregando o relatório...';

            try {
                const dados = await buscarDadosEntrega();
                textoCompletoPacoteProntos = dados.texto_completo || '';
                renderizarRelatorio(dados);
                const link = document.getElementById('link-gerenciar-links');
                link.hidden = !dados.url_gerenciar_links;
                if (dados.url_gerenciar_links) link.href = dados.url_gerenciar_links;
                status.textContent = '';
            } catch (e) {
                status.textContent = 'Não foi possível carregar o relatório. Tente recarregar a página.';
            }
        }

        function htmlCampo(campo) {
            const preencher = campo.acao && campo.acao.startsWith('Preencher no Prontos');
            const classes = ['relatorio-campo', `tipo-${campo.tipo}`];
            if (campo.tipo === 'area_texto' || (campo.valor && campo.valor.length > 120)) classes.push('area-texto');
            if (preencher) classes.push('preencher');
            const rotuloCopiar = campo.tipo === 'link' ? 'Copiar link' : 'Copiar valor';
            return `<div class="${classes.join(' ')}" data-rotulo="${escaparHtml(campo.rotulo)}">
                <span class="relatorio-rotulo">${escaparHtml(campo.rotulo)}</span>
                ${campo.valor !== null ? `<span class="relatorio-valor">${campo.tipo === 'link'
                    ? `<a href="${escaparHtml(campo.valor)}" target="_blank" rel="noopener noreferrer">${escaparHtml(campo.valor)}</a>`
                    : escaparHtml(campo.valor)}</span>` : ''}
                ${campo.acao ? `<span class="relatorio-acao">${escaparHtml(campo.acao)}</span>` : ''}
                ${campo.copiar !== null ? `<button type="button" class="secundario btn-copiar-valor" data-copiar="${escaparHtml(campo.copiar)}">${rotuloCopiar}</button>` : ''}
            </div>`;
        }

        // Cada foto pronta vira um cartão com a imagem e os campos da sua linha
        // do relatório (Foto NN → Fale sobre essa foto → Categoria), na mesma
        // ordem do cadastro-prontos.txt e com os mesmos arquivos do ZIP.
        function htmlGaleriaEntrega(fotos, linhasFotos) {
            const porRotulo = Object.fromEntries(linhasFotos.map(l => [l[0].rotulo, l]));
            return `<div class="galeria-entrega" id="galeria-entrega">${fotos.itens.map(item => {
                const linha = porRotulo['Foto ' + String(item.numero_entrega).padStart(2, '0')] || [];
                return `<figure class="${item.capa ? 'capa' : ''}" data-foto-id="${item.id}" data-arquivo="${escaparHtml(item.arquivo)}">
                    <img src="${escaparHtml(item.url)}" alt="Foto ${item.numero_entrega}${item.capa ? ' (capa)' : ''}" loading="lazy">
                    ${linha.map(htmlCampo).join('')}
                    <a href="${escaparHtml(item.url_download)}" download>Baixar ${escaparHtml(item.arquivo)}</a>
                </figure>`;
            }).join('')}</div>`;
        }

        function renderizarRelatorio(dados) {
            const etapas = (dados.relatorio && dados.relatorio.etapas) || [];
            document.getElementById('indice-etapas').innerHTML = etapas
                .map(e => `<a href="#etapa-prontos-${e.numero}">${e.numero}. ${escaparHtml(e.titulo)}</a>`).join('');

            document.getElementById('relatorio-prontos').innerHTML = etapas.map(etapa => `
                <section class="relatorio-etapa" id="etapa-prontos-${etapa.numero}">
                    <h3>${etapa.numero}. ${escaparHtml(etapa.titulo)}</h3>
                    ${etapa.aviso ? `<p class="relatorio-aviso-etapa">${escaparHtml(etapa.aviso)}</p>` : ''}
                    ${etapa.blocos.map(bloco => {
                        // Fotos: o resumo e as pendências como linhas; as prontas como
                        // galeria, cada cartão com os campos da sua linha.
                        const ehFoto = l => bloco.titulo === 'Fotos' && /^Foto \d{2}$/.test(l[0].rotulo);
                        const linhasFotos = bloco.linhas.filter(ehFoto);
                        const linhas = bloco.linhas.filter(l => !ehFoto(l));
                        return `<div class="relatorio-bloco" data-bloco="${escaparHtml(bloco.titulo)}">
                            <h4>${escaparHtml(bloco.titulo)}</h4>
                            ${linhas.map((linha, i) => `<div class="relatorio-linha">${linha.map(htmlCampo).join('')}</div>${bloco.titulo === 'Fotos' && i === 0 ? htmlGaleriaEntrega(dados.fotos, linhasFotos) : ''}`).join('')}
                        </div>`;
                    }).join('')}
                </section>`).join('');

            document.querySelectorAll('#relatorio-prontos .btn-copiar-valor').forEach(botao => {
                botao.addEventListener('click', () => copiarTexto(botao.dataset.copiar, document.getElementById('status-pacote-prontos'),
                    `${botao.closest('.relatorio-campo').dataset.rotulo}: copiado.`));
            });
        }

        async function copiarTexto(texto, elementoStatus, mensagemSucesso) {
            try {
                await navigator.clipboard.writeText(texto);
                if (elementoStatus) {
                    elementoStatus.textContent = mensagemSucesso;
                    setTimeout(() => { elementoStatus.textContent = ''; }, 3000);
                }
            } catch (e) {
                if (elementoStatus) {
                    elementoStatus.textContent = 'Não foi possível copiar automaticamente — selecione e copie manualmente.';
                }
            }
        }

        document.getElementById('btn-copiar-tudo').addEventListener('click', () => {
            copiarTexto(textoCompletoPacoteProntos, document.getElementById('status-pacote-prontos'), 'Todos os dados foram copiados.');
        });

        document.getElementById('btn-baixar-zip').addEventListener('click', () => {
            // Gerado na hora: sempre com as alterações salvas.
            window.location.href = `${URL_IMOVEIS_STAGING}/${imovelStagingId}/pacote-prontos.zip`;
        });

        document.getElementById('btn-atualizar-relatorio').addEventListener('click', carregarPacoteProntos);

        // Voltar à revisão: o que for salvo lá entra no relatório e no ZIP ao gerar de novo.
        document.getElementById('btn-voltar-revisar-fotos').addEventListener('click', () => {
            mostrarTela('screen-revisar-fotos');
            carregarRevisarFotos();
        });

        // ---- Novo cadastro ----
        // Limpa a TELA e o vínculo local com o rascunho — nunca apaga nada
        // no backend (o rascunho continua salvo e reabrível por ?staging=N).
        function reiniciarTela() {
            pararPollingDescricao();
            cancelarAutosave();
            houveAlteracaoNaoSalva = false;
            camposTextoEditados.titulo_site = false;
            camposTextoEditados.descricao_gerada = false;
            esquecerRascunhoAtivo({ limparUrl: true });
            renderizarStatusDescricao('nada', null);
            renderizarEntornoStatus(null);
            document.getElementById('lista-alertas-fotos').innerHTML = '';
            document.getElementById('banner-restauracao').classList.remove('active');
            mostrarStatusSalvamento({ tipo: 'info', texto: '' });
            textoLivre.value = '';
            document.getElementById('endereco-completo').value = '';
            document.getElementById('erro-endereco-completo').textContent = '';
            document.querySelectorAll('#screen-revisao input, #screen-revisao textarea, #screen-revisao-final textarea').forEach(el => el.value = '');
            document.querySelectorAll('#screen-revisao select').forEach(el => el.value = '');
            document.querySelectorAll('.toggle-grupo').forEach(grupo => AsapRascunho.aplicarEscolhaUnica(grupo, ''));
            condicaoMobiliaHumana = '';
            document.getElementById('aviso-condicao_mobilia').textContent = '';
            document.querySelectorAll('#chips-diferenciais .chip').forEach(c => c.classList.remove('selecionado'));
            renderizarAnaliseFotograficaInterna([]);
            aplicarIptuIsento(false);
            document.getElementById('sem_numero').checked = false;
            document.getElementById('aviso-extracao-falhou').classList.remove('active');
            document.getElementById('aviso-ficha-importada').classList.remove('active');
            document.getElementById('erro-importar-ficha').textContent = '';
            mostrarDadosFicha(null);
            document.getElementById('banner-erro-revisao').classList.remove('active');
            document.getElementById('banner-erro-analise').classList.remove('active');
            document.getElementById('banner-erro-final').classList.remove('active');
            document.getElementById('banner-alerta-fotos').classList.remove('active');
            document.getElementById('aviso-fotos').textContent = '';
            document.getElementById('status-fotos').textContent = '';
            document.getElementById('grade-fotos-upload').innerHTML = '';
            document.getElementById('grade-fotos').innerHTML = '';
            document.getElementById('legenda-capa').textContent = '';
            textoCompletoPacoteProntos = '';
            dadosRevisarFotos = null;
            document.getElementById('banner-erro-revisar-fotos').classList.remove('active');
            document.getElementById('status-pacote-prontos').textContent = '';
            imovelStagingId = null;
            totalFotos = 0;
            fotoCapaId = null;
            fotoCapaSugeridaId = null;
            fotoCapaSugeridaMotivo = null;
            revisaoFotos = null;
            document.getElementById('lista-fora-do-padrao').innerHTML = '';
            document.getElementById('lista-duplicidades').innerHTML = '';
            document.getElementById('painel-duplicidades').hidden = true;
            document.getElementById('relatorio-prontos').innerHTML = '';
            document.getElementById('indice-etapas').innerHTML = '';
            document.getElementById('grade-revisar-fotos').innerHTML = '';
            atualizarOpcoesSubtipo('');
            atualizarDestaqueVazios();
            mostrarTela('screen-captura');
        }

        document.getElementById('btn-novo-cadastro').addEventListener('click', reiniciarTela);

        document.getElementById('btn-descartar-rascunho').addEventListener('click', async () => {
            const id = imovelStagingId;
            if (!id) {
                reiniciarTela();
                return;
            }
            const link = AsapRascunho.urlComStaging(window.location.href, id);
            if (!window.confirm(`Iniciar um novo cadastro? O rascunho #${id} continua salvo e pode ser reaberto por ${link}`)) {
                return;
            }
            if (houveAlteracaoNaoSalva) {
                await salvarRascunho().catch(() => {});
            }
            reiniciarTela();
        });

        // ---- Restauração do rascunho após F5 / link ?staging=N ----
        // SOMENTE LEITURA: um único GET /api/imoveis-staging/{id}. Nunca
        // chama analisar-fotos, gerar-titulo-descricao nem cria staging —
        // se a descrição ainda estiver sendo gerada por um job existente,
        // apenas retoma o polling do status.
        // [inicio-restauracao]
        function montarEnderecoCompleto(dados) {
            const partes = [
                [dados.logradouro, dados.sem_numero ? 's/n' : dados.numero].filter(Boolean).join(', '),
                dados.complemento,
                dados.bairro,
                [dados.cidade, dados.estado].filter(Boolean).join(' - '),
                dados.cep ? 'CEP ' + dados.cep : null,
            ];
            return partes.filter(p => p && String(p).trim() !== '').join(', ');
        }

        function aplicarStagingCompleto(dados, etapaLembrada) {
            restaurandoRascunho = true;
            try {
                imovelStagingId = dados.id;
                registrarRascunhoAtivo(imovelStagingId);

                preencherRevisaoComDados(dados);
                document.getElementById('endereco-completo').value = dados.endereco_informado || montarEnderecoCompleto(dados);

                // Fotos (ordem do backend) na etapa de upload.
                const fotos = Array.isArray(dados.fotos) ? dados.fotos : [];
                document.getElementById('grade-fotos-upload').innerHTML = '';
                fotos.forEach(adicionarThumbnail);
                totalFotos = typeof dados.total_fotos === 'number' ? dados.total_fotos : fotos.length;
                if (typeof dados.minimo_fotos === 'number') minimoFotos = dados.minimo_fotos;
                revisaoFotos = null;
                atualizarContadorFotos();
                carregarRevisaoFotos();

                fotoCapaId = dados.foto_capa_id ?? null;
                fotoCapaSugeridaId = dados.foto_capa_sugerida_id ?? null;
                fotoCapaSugeridaMotivo = dados.foto_capa_motivo ?? null;

                if (dados.fotos_analisadas_em) {
                    // Mesma rotina usada logo após a análise: grade final,
                    // capa, alertas e diferenciais (união fala + fotos).
                    aplicarResultadoAnalise(dados);
                } else {
                    definirDiferenciais(dados.diferenciais);
                    document.getElementById('grade-fotos').innerHTML = '';
                    document.getElementById('lista-alertas-fotos').innerHTML = '';
                    renderizarAnaliseFotograficaInterna([]);
                    renderizarEntornoStatus(dados.entorno_status);
                }

                // Título/descrição: o backend é a fonte de verdade na
                // restauração (a tela acabou de ser recarregada, vazia).
                document.getElementById('titulo_site').value = dados.titulo_site ?? '';
                document.getElementById('descricao_gerada').value = dados.descricao_gerada ?? '';
                camposTextoEditados.titulo_site = false;
                camposTextoEditados.descricao_gerada = false;
                houveAlteracaoNaoSalva = false;

                const plano = AsapRascunho.planoRestauracao(dados, etapaLembrada);
                const regeneracaoEmAndamento = String(dados.descricao_gerada ?? '').trim() !== ''
                    && AsapRascunho.STATUS_EM_ANDAMENTO.includes(dados.descricao_geracao_status);
                if (regeneracaoEmAndamento) {
                    // F5 durante "Gerar descrição novamente": o texto anterior
                    // continua na tela e o acompanhamento é retomado.
                    pollingDescricao.parar();
                    definirRegenerando(true);
                    aplicarRegeneracao(dados);
                    pollingRegeneracao.iniciar(true);
                } else {
                    aplicarStatusDescricao(dados);
                    if (plano.retomarPolling) {
                        pollingDescricao.iniciar(true);
                    } else {
                        pollingDescricao.parar();
                    }
                }

                atualizarDestaqueVazios();
                mostrarTela(plano.etapa);

                if (plano.etapa === 'screen-sucesso') {
                    AsapRascunho.esquecerRascunhoAtivo(armazenamentoLocal, imovelStagingId);
                    carregarPacoteProntos();
                } else if (plano.etapa === 'screen-revisar-fotos') {
                    carregarRevisarFotos();
                }
            } finally {
                restaurandoRascunho = false;
            }
        }

        async function restaurarRascunho() {
            const { id, origem } = AsapRascunho.resolverIdRascunho(window.location.search, armazenamentoLocal);
            if (!id) return;

            const banner = document.getElementById('banner-restauracao');
            document.getElementById('rascunho-ativo-id').textContent = id;
            mostrarStatusSalvamento({ tipo: 'info', texto: 'carregando...' });
            document.getElementById('rascunho-ativo').hidden = false;

            try {
                const resposta = await fetch(`${URL_IMOVEIS_STAGING}/${id}`, {
                    headers: { 'Accept': 'application/json' },
                    cache: 'no-store',
                });

                if (resposta.status === 404) {
                    AsapRascunho.esquecerRascunhoAtivo(armazenamentoLocal, id);
                    esquecerRascunhoAtivo({ limparUrl: true });
                    banner.textContent = `O cadastro #${id} não foi encontrado. Comece um novo cadastro.`;
                    banner.classList.add('active');
                    return;
                }

                if (!resposta.ok) throw new Error('restauracao_falhou');

                const dados = await resposta.json();
                aplicarStagingCompleto(dados, AsapRascunho.lerEtapa(armazenamentoLocal, id));
                mostrarStatusSalvamento({ tipo: 'info', texto: origem === 'url' ? 'reaberto pelo link' : 'restaurado' });
            } catch (e) {
                console.error('Falha ao restaurar o rascunho salvo:', e);
                // Mantém o vínculo (URL/localStorage) para um novo F5 tentar
                // de novo; sem imovelStagingId, nada é salvo por cima.
                mostrarStatusSalvamento({ tipo: 'info', texto: '' });
                banner.textContent = `Não foi possível carregar o cadastro #${id} salvo. Verifique a conexão e recarregue a página (F5) — nada foi perdido.`;
                banner.classList.add('active');
            }
        }
        // [fim-restauracao]

        // Estado inicial: sem fotos ainda, então "Analisar fotos" começa desabilitado.
        atualizarContadorFotos();
        restaurarRascunho();
    </script>
</body>
</html>
