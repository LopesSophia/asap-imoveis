@extends('auth.layout')

@section('titulo', 'ASAP — Criar usuário')

@section('conteudo')
<div class="largo">
    <div class="topo">
        <h1>Criar usuário</h1>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="secundario">Sair</button>
        </form>
    </div>

    @include('admin._barra')

    <div style="max-width:460px; background:#fff; border:1px solid #d1d5db; border-radius:10px; padding:24px">
        @if ($errors->any())
            <div class="erro">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('admin.usuarios.store') }}" autocomplete="off">
            @csrf
            <label for="name">Nome</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" required maxlength="255" autofocus>

            <label for="email">E-mail</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="255">
            <span class="suave">O e-mail será o login da pessoa.</span>

            <label>Perfil</label>
            <div class="opcoes">
                @foreach ($perfis as $valor => $rotulo)
                    <label>
                        <input type="radio" name="perfil" value="{{ $valor }}" @checked(old('perfil', \App\Models\User::PERFIL_CORRETOR) === $valor)>
                        {{ $rotulo }}
                        <span class="suave">{{ $valor === \App\Models\User::PERFIL_CORRETOR ? '— cadastra imóveis; precisa liberar o navegador no primeiro acesso' : '— aprova acessos e cria usuários' }}</span>
                    </label>
                @endforeach
            </div>

            <button type="submit" class="bloco">Criar conta</button>
        </form>
        <p class="suave" style="margin-top:14px">Uma senha inicial aleatória é gerada e mostrada uma única vez na tela seguinte.</p>
    </div>
</div>
@endsection
