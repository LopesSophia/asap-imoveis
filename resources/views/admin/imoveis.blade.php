@extends('auth.layout')

@section('titulo', 'ASAP — Vídeos e tour virtual')

@section('conteudo')
<div class="largo">
    <div class="topo">
        <h1>Vídeos e tour virtual</h1>
        <div>
            <a href="{{ url('/asap') }}">Ir para o ASAP</a>
            <span style="margin-left:10px">@include('partials.minha-conta')</span>
        </div>
    </div>

    @include('admin._barra')

    <p class="suave">Escolha o imóvel para cadastrar os links de vídeo e de tour virtual e marcar quais entram no relatório final do corretor.</p>

    <table id="tabela-imoveis">
        <thead>
            <tr><th>Imóvel</th><th>Endereço</th><th>Captador</th><th>Links no relatório</th><th>Ações</th></tr>
        </thead>
        <tbody>
            @forelse ($imoveis as $imovel)
                <tr data-imovel-id="{{ $imovel->id }}">
                    <td>#{{ $imovel->id }} · {{ ucfirst((string) $imovel->tipo_imovel) ?: '—' }}</td>
                    <td>{{ collect([trim($imovel->logradouro.' '.$imovel->numero), $imovel->bairro, $imovel->cidade])->filter()->implode(', ') ?: '—' }}</td>
                    <td>{{ $imovel->corretor?->name ?? '—' }}</td>
                    <td>{{ $imovel->links_no_relatorio_count }} de {{ $imovel->links_count }}</td>
                    <td class="acoes"><a class="botao" href="{{ route('admin.imoveis.links.index', $imovel) }}">Vídeos e tour</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="suave">Nenhum imóvel cadastrado ainda.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
