{{--
    Campo de senha com "Mostrar senha / Ocultar senha".
    Começa oculto; alternar só troca o type do input, então o que foi
    digitado continua no campo.
    Parâmetros: id, name, rotulo, autocomplete, (opcional) autofocus, ajuda, minimo.
--}}
<label for="{{ $id }}">{{ $rotulo }}</label>
<div class="campo-senha">
    <input id="{{ $id }}" type="password" name="{{ $name }}" required maxlength="255"
           autocomplete="{{ $autocomplete }}" @if (! empty($minimo)) minlength="{{ $minimo }}" @endif
           @if (! empty($autofocus)) autofocus @endif
           @if (! empty($ajuda)) aria-describedby="{{ $id }}-ajuda" @endif>
    <button type="button" class="alternar-senha" data-alvo="{{ $id }}" aria-controls="{{ $id }}" aria-pressed="false">Mostrar senha</button>
</div>
@if (! empty($ajuda))
    <span class="suave" id="{{ $id }}-ajuda">{{ $ajuda }}</span>
@endif

@once
<script>
(function () {
    // Delegação: vale para todos os campos de senha da página, inclusive os que
    // aparecem depois (ex.: opção "Definir manualmente").
    document.addEventListener('click', function (evento) {
        const botao = evento.target.closest('.alternar-senha');
        if (!botao) return;
        const campo = document.getElementById(botao.dataset.alvo);
        if (!campo) return;
        const mostrar = campo.type === 'password';
        campo.type = mostrar ? 'text' : 'password';
        botao.textContent = mostrar ? 'Ocultar senha' : 'Mostrar senha';
        botao.setAttribute('aria-pressed', mostrar ? 'true' : 'false');
        campo.focus();
        const fim = campo.value.length;
        try { campo.setSelectionRange(fim, fim); } catch (e) { /* alguns tipos não aceitam seleção */ }
    });
})();
</script>
@endonce
