@extends('auth.layout')

@section('titulo', 'ASAP — Vídeos e tour do imóvel #'.$imovel->id)

@section('conteudo')
<div class="largo">
    <div class="topo">
        <h1>Vídeos e tour · imóvel #{{ $imovel->id }}</h1>
        <div>
            <a href="{{ url('/asap?staging='.$imovel->id) }}">Abrir o imóvel no ASAP</a>
            <span style="margin-left:10px">@include('partials.minha-conta')</span>
        </div>
    </div>

    @include('admin._barra')

    <p><a href="{{ route('admin.imoveis.index') }}">← Todos os imóveis</a></p>

    @if (session('sucesso'))
        <div class="ok">{{ session('sucesso') }}</div>
    @endif
    @if ($errors->any())
        <div class="erro">{{ $errors->first() }}</div>
    @endif

    <p class="suave">Só os links marcados em "No relatório" aparecem para o corretor, na seção escolhida (Vídeos ou Tour Virtual), na ordem desta lista e com o botão "Copiar link".</p>

    @foreach ($destinos as $destino => $rotuloDestino)
        <h2>{{ $rotuloDestino }}</h2>
        <table id="tabela-links-{{ $destino }}" class="tabela-links">
            <thead>
                <tr><th>Ordem</th><th>Título</th><th>Link</th><th>No relatório</th><th>Ações</th></tr>
            </thead>
            <tbody>
                @forelse ($links->get($destino, collect()) as $link)
                    <tr data-link-id="{{ $link->id }}">
                        <td class="acoes">
                            {{ $loop->iteration }}
                            <form method="POST" action="{{ route('admin.imoveis.links.mover', [$imovel, $link]) }}">
                                @csrf
                                <input type="hidden" name="direcao" value="cima">
                                <button type="submit" title="Subir" aria-label="Subir {{ $link->titulo }}" data-acao="subir" @disabled($loop->first)>↑</button>
                            </form>
                            <form method="POST" action="{{ route('admin.imoveis.links.mover', [$imovel, $link]) }}">
                                @csrf
                                <input type="hidden" name="direcao" value="baixo">
                                <button type="submit" title="Descer" aria-label="Descer {{ $link->titulo }}" data-acao="descer" @disabled($loop->last)>↓</button>
                            </form>
                        </td>
                        <td>{{ $link->titulo }}</td>
                        <td style="word-break:break-all"><a href="{{ $link->url }}" target="_blank" rel="noopener noreferrer">{{ $link->url }}</a></td>
                        <td>
                            <form method="POST" action="{{ route('admin.imoveis.links.selecao', [$imovel, $link]) }}">
                                @csrf
                                <input type="hidden" name="incluir_no_relatorio" value="{{ $link->incluir_no_relatorio ? 0 : 1 }}">
                                @if ($link->incluir_no_relatorio)
                                    <span class="selo verde">Sim</span>
                                    <button type="submit" data-acao="tirar">Tirar do relatório</button>
                                @else
                                    <span class="selo cinza">Não</span>
                                    <button type="submit" data-acao="incluir">Incluir no relatório</button>
                                @endif
                            </form>
                        </td>
                        <td class="acoes">
                            <details>
                                <summary>Editar</summary>
                                <form method="POST" action="{{ route('admin.imoveis.links.update', [$imovel, $link]) }}">
                                    @csrf
                                    @method('PUT')
                                    <label>Título <input type="text" name="titulo" value="{{ $link->titulo }}" maxlength="120" required></label>
                                    <label>Link <input type="url" name="url" value="{{ $link->url }}" maxlength="2048" required></label>
                                    <label>Destino
                                        <select name="destino">
                                            @foreach ($destinos as $valor => $rotulo)
                                                <option value="{{ $valor }}" @selected($valor === $link->destino)>{{ $rotulo }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <input type="hidden" name="incluir_no_relatorio" value="0">
                                    <label><input type="checkbox" name="incluir_no_relatorio" value="1" @checked($link->incluir_no_relatorio)> Entra no relatório</label>
                                    <button type="submit">Salvar</button>
                                </form>
                            </details>
                            <form method="POST" action="{{ route('admin.imoveis.links.destroy', [$imovel, $link]) }}" onsubmit="return confirm('Remover este link?')">
                                @csrf
                                @method('DELETE')
                                <button type="submit" style="background:#b91c1c">Remover</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="suave">Nenhum link em {{ $rotuloDestino }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endforeach

    <h2>Cadastrar link</h2>
    <form method="POST" action="{{ route('admin.imoveis.links.store', $imovel) }}" id="form-novo-link" style="background:#fff;border:1px solid #d1d5db;border-radius:8px;padding:16px;max-width:640px">
        @csrf
        <label for="novo-titulo">Título</label>
        <input type="text" id="novo-titulo" name="titulo" value="{{ old('titulo') }}" maxlength="120" required>
        <label for="novo-url">Link (https://...)</label>
        <input type="url" id="novo-url" name="url" value="{{ old('url') }}" maxlength="2048" required>
        <label for="novo-destino">Destino</label>
        <select id="novo-destino" name="destino">
            @foreach ($destinos as $valor => $rotulo)
                <option value="{{ $valor }}" @selected(old('destino') === $valor)>{{ $rotulo }}</option>
            @endforeach
        </select>
        <input type="hidden" name="incluir_no_relatorio" value="0">
        <label class="radio-bloco"><input type="checkbox" name="incluir_no_relatorio" value="1" checked> Entra no relatório</label>
        <button type="submit" class="bloco">Cadastrar link</button>
    </form>
</div>
@endsection
