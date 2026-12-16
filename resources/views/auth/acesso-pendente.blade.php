@extends('auth.layout')

@section('titulo', 'ASAP — Acesso pendente')

@section('conteudo')
<div class="caixa">
    <h1>ASAP</h1>
    <div class="aviso">{{ $mensagem }}</div>
    <p class="suave">Depois da liberação, abra o ASAP de novo pelo Portal do Corretor ou entre com seu e-mail e senha.</p>
    <p><a href="{{ route('login') }}">Voltar ao login</a></p>
</div>
@endsection
