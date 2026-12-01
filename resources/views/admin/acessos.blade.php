@extends('auth.layout')

@section('titulo', 'ASAP — Navegadores autorizados')

@section('conteudo')
<div class="largo">
    <div class="topo">
        <h1>Navegadores autorizados dos corretores</h1>
        <div>
            <a href="{{ url('/asap') }}">Ir para o ASAP</a>
            <form method="POST" action="{{ route('logout') }}" style="display:inline; margin-left:10px">
                @csrf
                <button type="submit" class="secundario">Sair</button>
            </form>
        </div>
    </div>

    @include('admin._barra')

    @if (session('sucesso'))
        <div class="ok">{{ session('sucesso') }}</div>
    @endif
    @if (session('erro'))
        <div class="erro">{{ session('erro') }}</div>
    @endif
    @if ($errors->any())
        <div class="erro">{{ $errors->first() }}</div>
    @endif

    <p class="suave">Cada corretor pode ter um único navegador autorizado. O IP aparece só como referência de auditoria — não é usado para liberar o acesso.</p>

    <h2 id="pendentes">Solicitações pendentes</h2>
    <div id="aviso-fila-mudou" class="aviso" style="display:none; margin-bottom:10px" data-qtd-lista="{{ $pendentes->count() }}">
        A fila de pedidos mudou. Clique em <strong>Liberar acesso</strong> para atualizar a lista.
    </div>
    @if ($pendentes->isEmpty())
        <p class="suave">Nenhuma solicitação pendente.</p>
    @else
        <table>
            <thead>
                <tr><th>Corretor</th><th>Navegador solicitado</th><th>Solicitado em / IP</th><th>Navegador autorizado hoje</th><th>Ações</th></tr>
            </thead>
            <tbody>
            @foreach ($pendentes as $p)
                @php($atual = $ativosPorUsuario->get($p->user_id))
                <tr>
                    <td>
                        {{ $p->user->name }}<br>
                        <span class="suave">{{ $p->user->email }}@unless ($p->user->ativo) — conta inativa @endunless</span>
                    </td>
                    <td><strong>{{ $p->rotulo() }}</strong><br><span class="suave">{{ mb_substr((string) $p->user_agent, 0, 70) }}</span></td>
                    <td>{{ $p->solicitado_em?->format('d/m/Y H:i') }}<br><span class="suave">IP {{ $p->ip_solicitacao ?? '—' }}</span></td>
                    <td>@if ($atual)<strong>{{ $atual->rotulo() }}</strong><br><span class="suave">último acesso {{ $atual->ultimo_acesso_em?->format('d/m/Y H:i') ?? '—' }}</span>@else<span class="suave">nenhum</span>@endif</td>
                    <td class="acoes">
                        <form method="POST" action="{{ route('admin.dispositivos.aprovar', $p) }}"
                              onsubmit="return confirm({{ \Illuminate\Support\Js::from($atual
                                  ? "Autorizar \"{$p->rotulo()}\" para {$p->user->name}? O navegador \"{$atual->rotulo()}\" será removido e perderá o acesso imediatamente."
                                  : "Autorizar \"{$p->rotulo()}\" para {$p->user->name}?") }})">
                            @csrf
                            @if ($atual)
                                <input type="hidden" name="substituir_dispositivo_id" value="{{ $atual->id }}">
                            @endif
                            <button type="submit">{{ $atual ? 'Aprovar troca' : 'Aprovar' }}</button>
                        </form>
                        <form method="POST" action="{{ route('admin.dispositivos.recusar', $p) }}">
                            @csrf
                            <button type="submit" class="secundario">Recusar</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2>Navegadores autorizados</h2>
    @if ($ativos->isEmpty())
        <p class="suave">Nenhum navegador autorizado.</p>
    @else
        <table>
            <thead>
                <tr><th>Corretor</th><th>Navegador</th><th>Autorizado em</th><th>Último acesso / IP</th><th>Ações</th></tr>
            </thead>
            <tbody>
            @foreach ($ativos as $a)
                <tr>
                    <td>{{ $a->user->name }}<br><span class="suave">{{ $a->user->email }}</span></td>
                    <td>{{ $a->rotulo() }}</td>
                    <td>{{ $a->decidido_em?->format('d/m/Y H:i') }} <span class="suave">por {{ $a->decididoPor?->name ?? '—' }}</span></td>
                    <td>{{ $a->ultimo_acesso_em?->format('d/m/Y H:i') ?? '—' }}<br><span class="suave">IP {{ $a->ultimo_ip ?? '—' }}</span></td>
                    <td class="acoes">
                        <form method="POST" action="{{ route('admin.dispositivos.revogar', $a) }}"
                              onsubmit="return confirm({{ \Illuminate\Support\Js::from("Revogar \"{$a->rotulo()}\" de {$a->user->name}? As sessões abertas nele serão encerradas.") }})">
                            @csrf
                            <button type="submit" class="perigo">Revogar</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2>Solicitações recusadas</h2>
    @if ($recusados->isEmpty())
        <p class="suave">Nenhuma.</p>
    @else
        <table>
            <thead><tr><th>Corretor</th><th>Navegador</th><th>Recusado em</th><th>IP da solicitação</th></tr></thead>
            <tbody>
            @foreach ($recusados as $r)
                <tr>
                    <td>{{ $r->user->name }}</td>
                    <td>{{ $r->rotulo() }}</td>
                    <td>{{ $r->decidido_em?->format('d/m/Y H:i') }} <span class="suave">por {{ $r->decididoPor?->name ?? '—' }}</span></td>
                    <td>{{ $r->ip_solicitacao ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2>Auditoria (trocas e revogações)</h2>
    @if ($auditoria->isEmpty())
        <p class="suave">Sem registros.</p>
    @else
        <table>
            <thead><tr><th>Quando</th><th>Evento</th><th>Corretor</th><th>Navegador removido</th><th>Navegador autorizado</th><th>Administrador / IP</th></tr></thead>
            <tbody>
            @foreach ($auditoria as $ev)
                <tr>
                    <td>{{ $ev->created_at?->format('d/m/Y H:i') }}</td>
                    <td>{{ $ev->tipo === 'dispositivo_trocado' ? 'Troca de navegador' : 'Revogação' }}</td>
                    <td>{{ $ev->user?->name ?? '—' }}</td>
                    <td>{{ $ev->dados['dispositivo_removido']['nome'] ?? '—' }}</td>
                    <td>{{ $ev->dados['dispositivo_autorizado']['nome'] ?? '—' }}</td>
                    <td>{{ $ev->admin?->name ?? '—' }}<br><span class="suave">IP {{ $ev->ip ?? '—' }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</div>
@endsection
