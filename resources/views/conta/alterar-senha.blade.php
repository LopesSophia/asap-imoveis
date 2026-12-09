@extends('auth.layout')

@section('titulo', 'ASAP — Alterar senha')

@section('conteudo')
<div class="caixa" style="max-width:440px">
    <div class="topo" style="margin-bottom:6px">
        <h1 style="margin:0">{{ $obrigatoria ? 'Escolha sua senha pessoal' : 'Alterar senha' }}</h1>
        @include('partials.minha-conta')
    </div>
    <p class="suave" style="margin-top:0">{{ $usuario->name }} · {{ $usuario->email }}</p>

    @if (session('aviso'))
        <div class="aviso" style="margin-bottom:12px">{{ session('aviso') }}</div>
    @endif

    @if ($obrigatoria)
        <div class="aviso" style="margin-bottom:12px" id="aviso-senha-temporaria">
            Você entrou com uma senha temporária (inicial ou redefinida pelo administrador).
            Para continuar, escolha uma senha pessoal. A temporária deixa de valer.
        </div>
    @endif

    @if ($errors->any())
        <div class="erro">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('minha-conta.senha.update') }}">
        @csrf
        {{-- Ajuda os gerenciadores de senha a associar a senha nova à conta. --}}
        <input type="email" name="email_conta" value="{{ $usuario->email }}" autocomplete="username" hidden readonly>

        @include('partials.campo-senha', [
            'id' => 'senha_atual', 'name' => 'senha_atual', 'autofocus' => true,
            'rotulo' => $obrigatoria ? 'Senha temporária (a que você usou para entrar)' : 'Senha atual',
            'autocomplete' => 'current-password',
        ])

        @include('partials.campo-senha', [
            'id' => 'password', 'name' => 'password', 'rotulo' => 'Nova senha',
            'autocomplete' => 'new-password', 'minimo' => $minimo,
            'ajuda' => "Pelo menos {$minimo} caracteres, com letras e números.",
        ])

        @include('partials.campo-senha', [
            'id' => 'password_confirmation', 'name' => 'password_confirmation', 'rotulo' => 'Confirme a nova senha',
            'autocomplete' => 'new-password', 'minimo' => $minimo,
        ])

        <button type="submit" class="bloco">{{ $obrigatoria ? 'Salvar senha pessoal' : 'Alterar senha' }}</button>
    </form>

    @unless ($obrigatoria)
        <p style="margin-top:14px"><a href="{{ $usuario->ehAdministrador() ? route('admin.acessos.index') : url('/asap') }}">Voltar</a></p>
    @endunless
    <p class="suave" style="margin-top:10px">Ao trocar a senha, as outras sessões abertas desta conta são encerradas. A liberação deste navegador continua valendo.</p>
</div>
@endsection
