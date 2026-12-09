@extends('auth.layout')

@section('titulo', 'ASAP — Senha redefinida')

@section('conteudo')
<div class="largo">
    <div class="topo">
        <h1>Senha redefinida</h1>
        @include('partials.minha-conta')
    </div>

    @include('admin._barra')

    <div style="max-width:520px; background:#fff; border:1px solid #d1d5db; border-radius:10px; padding:24px">
        <div class="ok">Senha de <strong>{{ $usuario->name }}</strong> ({{ $perfilRotulo }}) redefinida. As sessões abertas dessa conta foram encerradas.</div>

        <div class="aviso" style="margin-bottom:12px">
            Anote ou copie agora: <strong>a senha não será exibida novamente</strong>. Entregue-a diretamente à pessoa.
            No próximo acesso ela vai escolher a senha pessoal.
            @if ($usuario->perfil === \App\Models\User::PERFIL_CORRETOR)
                A liberação do navegador continua valendo.
            @endif
        </div>

        <div class="credenciais" id="credenciais">Login: {{ $usuario->email }}
Senha temporária: {{ $senha }}
Acesso: {{ $urlLogin }}</div>

        <button type="button" class="bloco" id="btn-copiar">Copiar credenciais</button>
        <div id="copiado" class="suave" style="margin-top:8px" aria-live="polite"></div>

        <p style="margin-top:18px"><a href="{{ route('admin.usuarios.index') }}">Voltar para Usuários</a></p>
    </div>
</div>

<script>
(function () {
    const texto = document.getElementById('credenciais').textContent;
    const aviso = document.getElementById('copiado');

    function copiarAntigo() {
        const area = document.createElement('textarea');
        area.value = texto;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        const ok = document.execCommand('copy');
        document.body.removeChild(area);
        return ok;
    }

    document.getElementById('btn-copiar').addEventListener('click', async () => {
        let ok = false;
        try {
            await navigator.clipboard.writeText(texto);
            ok = true;
        } catch (e) {
            ok = copiarAntigo();
        }
        aviso.textContent = ok ? 'Credenciais copiadas.' : 'Não foi possível copiar automaticamente: selecione o texto acima e copie.';
    });
})();
</script>
@endsection
