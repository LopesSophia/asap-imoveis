@extends('auth.layout')

@section('titulo', 'ASAP — Vínculo com o Portal')

@section('conteudo')
<div class="caixa">
    <h1>Vínculo com o Portal</h1>
    <p><strong>{{ $usuario->name }}</strong><br><span class="suave">{{ $usuario->email }}</span></p>

    @if ($errors->any() || $erro)
        <div class="erro">{{ $errors->first() ?: $erro }}</div>
    @endif

    @if ($vinculo)
        <p>Vinculado a <strong>{{ $vinculo->portal_nome }}</strong> ({{ $vinculo->portal_usuario }}).</p>
        <p class="suave">Sem o vínculo, a pessoa entra só com e-mail e senha do ASAP. As sessões abertas pelo Portal são encerradas.</p>
        <form method="POST" action="{{ route('admin.usuarios.portal.destroy', $usuario) }}">
            @csrf
            @method('DELETE')
            <button type="submit" class="bloco">Remover vínculo</button>
        </form>
    @elseif ($encontrado)
        <p>Usuário do Portal: <strong>{{ $encontrado['nome'] }}</strong> ({{ $encontrado['usuario'] }}).</p>
        <p class="suave">Confira se é a mesma pessoa. Quem entrar no Portal com este usuário poderá abrir esta conta do ASAP no navegador aprovado. Se a conta nunca teve um navegador, o primeiro é liberado automaticamente na primeira entrada.</p>
        <form method="POST" action="{{ route('admin.usuarios.portal.store', $usuario) }}">
            @csrf
            <input type="hidden" name="usuario_portal" value="{{ $encontrado['usuario'] }}">
            <input type="hidden" name="portal_user_id" value="{{ $encontrado['id'] }}">
            <button type="submit" class="bloco">Confirmar vínculo</button>
        </form>
        <p><a href="{{ route('admin.usuarios.portal.edit', $usuario) }}">Buscar outro usuário</a></p>
    @else
        <form method="GET" action="{{ route('admin.usuarios.portal.edit', $usuario) }}">
            <label for="usuario_portal">Usuário no Portal do Corretor</label>
            <input id="usuario_portal" type="text" name="usuario_portal" value="{{ $busca }}" required maxlength="100" autocomplete="off" autofocus>
            <button type="submit" class="bloco">Buscar</button>
        </form>
    @endif

    <p><a href="{{ route('admin.usuarios.index') }}">Voltar aos usuários</a></p>
</div>
@endsection
