{{-- Menu "Minha conta" (todas as telas autenticadas): Alterar senha e Sair. --}}
@php($contaAtual = auth()->user())
<details class="minha-conta" id="menu-minha-conta">
    <summary class="{{ $classeBotao ?? 'secundario' }}">Minha conta</summary>
    <div class="minha-conta-menu" role="menu">
        <div class="minha-conta-quem">
            <strong>{{ $contaAtual?->name }}</strong>
            <span>{{ $contaAtual?->email }}</span>
        </div>
        <a href="{{ route('minha-conta.senha.edit') }}" role="menuitem" id="link-alterar-senha">Alterar senha</a>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="btn-sair" role="menuitem">Sair</button>
        </form>
    </div>
</details>
@once
<style>
    .minha-conta { position: relative; display: inline-block; }
    .minha-conta > summary { list-style: none; cursor: pointer; user-select: none; }
    .minha-conta > summary::-webkit-details-marker { display: none; }
    .minha-conta > summary::after { content: " ▾"; font-size: .8em; }
    .minha-conta > summary.secundario { display: inline-block; border-radius: 6px; padding: 8px 14px; font-size: .9rem; background: #e5e7eb; color: #1f2937; }
    .minha-conta-menu { position: absolute; right: 0; top: calc(100% + 6px); z-index: 50; min-width: 230px; background: #fff; border: 1px solid #d1d5db; border-radius: 8px; box-shadow: 0 8px 24px rgba(0,0,0,.12); padding: 6px; text-align: left; }
    .minha-conta-quem { padding: 8px 10px; border-bottom: 1px solid #e5e7eb; margin-bottom: 4px; font-size: 13px; display: flex; flex-direction: column; gap: 2px; }
    .minha-conta-quem span { color: #6b7280; word-break: break-all; }
    .minha-conta-menu a, .minha-conta-menu button { display: block; width: 100%; text-align: left; padding: 8px 10px; border-radius: 6px; font-size: 14px; color: #1f2937; text-decoration: none; background: none; border: 0; cursor: pointer; font-family: inherit; font-weight: 500; }
    .minha-conta-menu a:hover, .minha-conta-menu button:hover { background: #f3f4f6; }
    .minha-conta-menu form { margin: 0; }
</style>
<script>
    // Fecha o menu ao clicar fora dele.
    document.addEventListener('click', function (e) {
        const menu = document.getElementById('menu-minha-conta');
        if (menu && menu.open && !menu.contains(e.target)) menu.open = false;
    });
</script>
@endonce
