@extends('auth.layout')

@section('titulo', 'ASAP — Liberar este navegador')

@section('conteudo')
<div class="caixa">
    <h1>Liberar este navegador</h1>

    @if ($recusado)
        <div class="erro" style="margin-bottom:12px">{{ $mensagemRecusado }}</div>
    @endif

    <p>Olá, {{ $nome }}. Este navegador ainda não está liberado para a sua conta.</p>
    <p class="suave">O administrador precisa aprovar o pedido antes do primeiro acesso. Se outro navegador já estiver liberado, ele continua funcionando até a troca ser aprovada.</p>

    <form method="POST" action="{{ route('login.navegador.solicitar') }}">
        @csrf
        <label for="nome">Nome do navegador (opcional)</label>
        <input id="nome" type="text" name="nome" maxlength="120" placeholder="Ex.: Chrome do notebook" style="width:100%;padding:9px 10px;border:1px solid #d1d5db;border-radius:6px">
        <button type="submit" class="bloco">Solicitar liberação deste navegador</button>
    </form>

    <p style="margin-top:18px"><a href="{{ route('login') }}">Voltar</a></p>
</div>
@endsection
