<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SenhaInicial;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Cadastro de contas pelo administrador (rotas sob acesso.autorizado + admin).
 *
 * Perfis: "Captador" (gravado como corretor: mesmas permissões e liberação
 * do navegador no primeiro acesso) e "Administrador".
 *
 * A senha inicial aparece UMA vez, na própria resposta do cadastro: não há
 * redirect nem flash de sessão, então o texto puro não passa pela tabela
 * de sessões. O banco guarda só o hash (cast "hashed" do User).
 */
class UsuarioController extends Controller
{
    public const PERFIS = [
        User::PERFIL_CORRETOR => 'Captador',
        User::PERFIL_ADMINISTRADOR => 'Administrador',
    ];

    public function create(): View
    {
        return view('admin.usuario-novo', ['perfis' => self::PERFIS]);
    }

    public function store(Request $request): Response
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $dados = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'perfil' => ['required', Rule::in(array_keys(self::PERFIS))],
        ], [
            'name.required' => 'Informe o nome.',
            'email.required' => 'Informe o e-mail.',
            'email.email' => 'Informe um e-mail válido.',
            'perfil.in' => 'Escolha Captador ou Administrador.',
        ]);

        if (User::query()->whereRaw('lower(email) = ?', [$dados['email']])->exists()) {
            throw ValidationException::withMessages([
                'email' => "Já existe uma conta com o e-mail {$dados['email']}. Use outro e-mail ou procure a conta existente.",
            ]);
        }

        $senha = SenhaInicial::gerar();

        $user = User::create([
            'name' => trim($dados['name']),
            'email' => $dados['email'],
            'password' => $senha,
            'perfil' => $dados['perfil'],
            'ativo' => true,
        ]);

        Log::info('usuario.criado', ['user_id' => $user->id, 'perfil' => $user->perfil, 'admin_id' => $request->user()->id, 'ip' => $request->ip()]);

        return response()
            ->view('admin.usuario-criado', [
                'usuario' => $user,
                'perfilRotulo' => self::PERFIS[$user->perfil],
                'senha' => $senha,
                'urlLogin' => route('login'),
            ])
            ->header('Cache-Control', 'no-store, private');
    }
}
