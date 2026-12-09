@extends('auth.layout')

@section('titulo', 'ASAP — Redefinir senha')

@section('conteudo')
<div class="largo">
    <div class="topo">
        <h1>Redefinir senha</h1>
        @include('partials.minha-conta')
    </div>

    @include('admin._barra')

    <div style="max-width:520px; background:#fff; border:1px solid #d1d5db; border-radius:10px; padding:24px">
        <p style="margin-top:0"><strong>{{ $usuario->name }}</strong> · {{ $usuario->email }} · {{ $perfilRotulo }}</p>

        <div class="aviso" style="margin-bottom:14px">
            A senha atual deixa de valer e <strong>todas as sessões abertas desta conta são encerradas</strong>.
            No próximo acesso a pessoa entra com a senha temporária e escolhe a senha pessoal.
            Perfil, situação da conta e navegador aprovado não mudam.
        </div>

        @if ($errors->any())
            <div class="erro">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('admin.usuarios.senha.update', $usuario) }}" autocomplete="off" id="form-redefinir">
            @csrf
            <label class="radio-bloco">
                <input type="radio" name="modo" value="automatica" @checked(old('modo', 'automatica') === 'automatica')>
                <span><strong>Gerar senha temporária automaticamente</strong><br><span class="suave">14 caracteres aleatórios, sem letras ou números parecidos.</span></span>
            </label>
            <label class="radio-bloco">
                <input type="radio" name="modo" value="manual" @checked(old('modo') === 'manual')>
                <span><strong>Definir senha temporária manualmente</strong><br><span class="suave">Pelo menos {{ $minimo }} caracteres, com letras e números.</span></span>
            </label>

            <div id="campos-manual" @if (old('modo') !== 'manual') hidden @endif>
                @include('partials.campo-senha', [
                    'id' => 'password', 'name' => 'password', 'rotulo' => 'Senha temporária',
                    'autocomplete' => 'new-password', 'minimo' => $minimo,
                ])
                @include('partials.campo-senha', [
                    'id' => 'password_confirmation', 'name' => 'password_confirmation', 'rotulo' => 'Confirme a senha temporária',
                    'autocomplete' => 'new-password', 'minimo' => $minimo,
                ])
            </div>

            <button type="submit" class="bloco">Redefinir senha</button>
        </form>
        <p style="margin-top:14px"><a href="{{ route('admin.usuarios.index') }}">Voltar para Usuários</a></p>
    </div>
</div>

<script>
(function () {
    // Campos da senha manual só aparecem (e só são exigidos) na opção manual.
    const form = document.getElementById('form-redefinir');
    const bloco = document.getElementById('campos-manual');

    function atualizar() {
        const manual = form.querySelector('input[name="modo"]:checked')?.value === 'manual';
        bloco.hidden = !manual;
        bloco.querySelectorAll('input').forEach(c => { c.required = manual; c.disabled = !manual; });
    }

    form.addEventListener('change', e => { if (e.target.name === 'modo') atualizar(); });
    atualizar();
})();
</script>
@endsection
