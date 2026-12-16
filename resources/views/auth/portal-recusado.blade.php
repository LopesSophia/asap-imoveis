@extends('auth.layout')

@section('titulo', 'ASAP — Entrada pelo Portal')

@section('conteudo')
<div class="caixa">
    <h1>ASAP</h1>
    <div class="aviso">{{ $mensagem }}</div>
    <p><a href="{{ route('portal.sso.iniciar') }}">Tentar de novo</a></p>
    <p><a href="{{ route('login') }}">Entrar com e-mail e senha do ASAP</a></p>
</div>
@endsection
