@extends('auth.layout')

@section('titulo', 'ASAP — Usuários')

@section('conteudo')
<div class="largo">
    <div class="topo">
        <h1>Usuários</h1>
        <div>
            <a href="{{ url('/asap') }}">Ir para o ASAP</a>
            <span style="margin-left:10px">@include('partials.minha-conta')</span>
        </div>
    </div>

    @include('admin._barra')

    @if (session('sucesso'))
        <div class="ok">{{ session('sucesso') }}</div>
    @endif

    <p class="suave">Redefinir senha cria uma senha temporária, mostrada uma única vez, e encerra as sessões abertas da conta. No próximo acesso a pessoa escolhe a senha pessoal. Perfil, situação da conta e navegador aprovado não mudam.</p>

    <table id="tabela-usuarios">
        <thead>
            <tr>
                <th>Nome</th>
                <th>E-mail</th>
                <th>Perfil</th>
                <th>Conta</th>
                <th>Navegador</th>
                <th>Portal</th>
                <th>Senha</th>
                <th>Ações</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($usuarios as $usuario)
                <tr data-usuario-id="{{ $usuario->id }}">
                    <td>{{ $usuario->name }}</td>
                    <td>{{ $usuario->email }}</td>
                    <td>{{ $perfis[$usuario->perfil] ?? $usuario->perfil }}</td>
                    <td>
                        @if ($usuario->ativo)
                            <span class="selo verde">Ativa</span>
                        @else
                            <span class="selo cinza">Desativada</span>
                        @endif
                    </td>
                    <td>
                        @if ($usuario->ehAdministrador())
                            <span class="suave">não se aplica</span>
                        @elseif ($navegadorAprovado->has($usuario->id))
                            <span class="selo verde">Aprovado</span>
                        @else
                            <span class="selo cinza">Sem navegador</span>
                        @endif
                    </td>
                    <td>
                        @if ($usuario->ehAdministrador())
                            <span class="suave">não se aplica</span>
                        @else
                            {{ $vinculosPortal->get($usuario->id)?->portal_usuario }}
                            <a href="{{ route('admin.usuarios.portal.edit', $usuario) }}" data-acao="vinculo-portal">{{ $vinculosPortal->has($usuario->id) ? 'Alterar' : 'Vincular' }}</a>
                        @endif
                    </td>
                    <td>
                        @if ($usuario->senha_temporaria)
                            <span class="selo laranja">Temporária</span>
                        @else
                            <span class="selo">Pessoal</span>
                        @endif
                    </td>
                    <td class="acoes">
                        @if ($usuario->is(auth()->user()))
                            <a href="{{ route('minha-conta.senha.edit') }}">Alterar minha senha</a>
                        @else
                            <a href="{{ route('admin.usuarios.senha.edit', $usuario) }}" class="botao" data-acao="redefinir-senha">Redefinir senha</a>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endsection
