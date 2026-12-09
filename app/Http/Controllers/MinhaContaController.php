<?php

namespace App\Http\Controllers;

use App\Services\SenhaUsuarioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * "Minha conta → Alterar senha": o usuário logado troca a PRÓPRIA senha
 * (não há parâmetro de conta na rota). Também é a tela obrigatória do
 * primeiro acesso com senha inicial ou redefinida pelo administrador.
 */
class MinhaContaController extends Controller
{
    public function __construct(private readonly SenhaUsuarioService $senhas) {}

    public function editarSenha(Request $request): View
    {
        return view('conta.alterar-senha', [
            'usuario' => $request->user(),
            'obrigatoria' => (bool) $request->user()->senha_temporaria,
            'minimo' => SenhaUsuarioService::TAMANHO_MINIMO,
        ]);
    }

    public function atualizarSenha(Request $request): RedirectResponse
    {
        $user = $request->user();

        $dados = $request->validate([
            'senha_atual' => ['required', 'string', 'max:255'],
            'password' => [...SenhaUsuarioService::regras(), 'confirmed'],
        ], [
            'senha_atual.required' => 'Informe a senha atual.',
            'password.required' => 'Informe a nova senha.',
            'password.confirmed' => 'A confirmação não é igual à nova senha.',
            'password.min' => 'A nova senha precisa ter pelo menos :min caracteres.',
            'password.letters' => 'A nova senha precisa ter pelo menos uma letra.',
            'password.numbers' => 'A nova senha precisa ter pelo menos um número.',
        ]);

        if (! Hash::check($dados['senha_atual'], $user->password)) {
            throw ValidationException::withMessages(['senha_atual' => 'A senha atual está incorreta.']);
        }

        if (Hash::check($dados['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'A nova senha precisa ser diferente da atual.']);
        }

        $eraTemporaria = (bool) $user->senha_temporaria;
        $this->senhas->alterarPropria($user, $dados['password'], $request);

        Log::info('senha.alterada', ['user_id' => $user->id, 'era_temporaria' => $eraTemporaria, 'ip' => $request->ip()]);

        $destino = $user->ehAdministrador() ? route('admin.acessos.index') : url('/asap');

        return redirect()->to($destino)->with('sucesso', $eraTemporaria
            ? 'Senha pessoal definida. Use-a nos próximos acessos.'
            : 'Senha alterada. Outras sessões abertas desta conta foram encerradas.');
    }
}
