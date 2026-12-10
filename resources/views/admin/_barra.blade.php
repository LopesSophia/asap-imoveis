@php($qtdPendentes = \App\Models\DispositivoCorretor::where('status', \App\Models\DispositivoCorretor::STATUS_PENDENTE)->count())
<div class="barra-admin">
    <a href="{{ route('admin.usuarios.create') }}" class="botao" id="btn-criar-usuario">Criar usuário</a>
    <a href="{{ route('admin.usuarios.index') }}" class="botao" id="btn-usuarios">Usuários</a>
    <a href="{{ route('admin.imoveis.index') }}" class="botao" id="btn-videos-imoveis">Vídeos e tour</a>
    <a href="{{ route('admin.acessos.index') }}" id="btn-liberar-acesso"
       class="botao{{ $qtdPendentes > 0 ? ' laranja' : '' }}"
       data-pendentes="{{ $qtdPendentes }}">Liberar acesso{{ $qtdPendentes > 0 ? ' · '.$qtdPendentes.' '.($qtdPendentes === 1 ? 'pendente' : 'pendentes') : '' }}</a>
</div>
<script>
(function () {
    // Indicador do "Liberar acesso": consulta a fila a cada 5 s enquanto a página está aberta.
    const botao = document.getElementById('btn-liberar-acesso');
    const url = @json(route('admin.acessos.pendentes'));

    function mostrar(qtd) {
        botao.dataset.pendentes = String(qtd);
        botao.classList.toggle('laranja', qtd > 0);
        botao.textContent = qtd > 0 ? `Liberar acesso · ${qtd} ${qtd === 1 ? 'pendente' : 'pendentes'}` : 'Liberar acesso';
        // No painel de aprovações: avisa quando a tabela ficou desatualizada.
        const aviso = document.getElementById('aviso-fila-mudou');
        if (aviso) {
            aviso.style.display = Number(aviso.dataset.qtdLista) !== qtd ? '' : 'none';
        }
    }

    async function atualizar() {
        try {
            const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
            if (r.ok) {
                mostrar((await r.json()).pendentes);
            } else if (r.status === 401 || r.status === 403) {
                window.location.href = @json(route('login'));
            }
        } catch (e) { /* rede instável: tenta de novo no próximo ciclo */ }
    }

    setInterval(atualizar, 5000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) atualizar(); });
})();
</script>
