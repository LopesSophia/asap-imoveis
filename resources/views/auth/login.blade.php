@extends('auth.layout')

@section('titulo', 'ASAP — Entrar')

@section('conteudo')
<div class="caixa">
    <h1>ASAP — Entrar</h1>

    @if (session('aviso'))
        <div class="aviso" style="margin-bottom:12px">{{ session('aviso') }}</div>
    @endif

    @if ($errors->any())
        <div class="erro">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('login.store') }}">
        @csrf
        <label for="email">E-mail</label>
        <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">

        <label for="password">Senha</label>
        <input id="password" type="password" name="password" required autocomplete="current-password">

        <button type="submit" class="bloco">Entrar</button>
    </form>
</div>
@endsection
