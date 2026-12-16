<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Models\VinculoPortal;
use App\Services\SenhaUsuarioService;
use App\Support\SenhaInicial;
use Illuminate\Http\RedirectResponse;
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

    /** Lista de contas com a ação "Redefinir senha". */
    public function index(): View
    {
        $usuarios = User::query()->orderBy('name')->get();
        $navegadores = DispositivoCorretor::query()
            ->where('status', DispositivoCorretor::STATUS_ATIVO)
            ->pluck('user_id')->flip();

        return view('admin.usuarios', [
            'usuarios' => $usuarios,
            'navegadorAprovado' => $navegadores,
            'vinculosPortal' => VinculoPortal::query()->get()->keyBy('user_id'),
            'perfis' => self::PERFIS,
        ]);
    }

    public function editarSenha(Request $request, User $usuario): View|RedirectResponse
    {
        if ($usuario->is($request->user())) {
            return redirect()->route('minha-conta.senha.edit')->with('aviso', 'Para a sua própria conta, use Minha conta → Alterar senha.');
        }

        return view('admin.usuario-senha', [
            'usuario' => $usuario,
            'perfilRotulo' => self::PERFIS[$usuario->perfil] ?? $usuario->perfil,
            'minimo' => SenhaUsuarioService::TAMANHO_MINIMO,
        ]);
    }

    /**
     * Redefine a senha de OUTRA conta como temporária (gerada ou digitada),
     * encerra as sessões dela e mostra a senha uma única vez, na própria
     * resposta (sem redirect/flash). Perfil, conta ativa e navegador
     * aprovado não mudam.
     */
    public function redefinirSenha(Request $request, User $usuario, SenhaUsuarioService $senhas): Response|RedirectResponse
    {
        if ($usuario->is($request->user())) {
            return redirect()->route('minha-conta.senha.edit')->with('aviso', 'Para a sua própria conta, use Minha conta → Alterar senha.');
        }

        $dados = $request->validate([
            'modo' => ['required', Rule::in(['automatica', 'manual'])],
            'password' => ['exclude_unless:modo,manual', ...SenhaUsuarioService::regras(), 'confirmed'],
        ], [
            'modo.required' => 'Escolha como a senha temporária será criada.',
            'modo.in' => 'Escolha como a senha temporária será criada.',
            'password.required' => 'Digite a senha temporária.',
            'password.confirmed' => 'A confirmação não é igual à senha digitada.',
            'password.min' => 'A senha temporária precisa ter pelo menos :min caracteres.',
            'password.letters' => 'A senha temporária precisa ter pelo menos uma letra.',
            'password.numbers' => 'A senha temporária precisa ter pelo menos um número.',
        ]);

        $senha = $senhas->redefinirTemporaria($usuario, $dados['modo'] === 'manual' ? $dados['password'] : null, $request->user(), $request->ip());

        Log::info('senha.redefinida', ['user_id' => $usuario->id, 'modo' => $dados['modo'], 'admin_id' => $request->user()->id, 'ip' => $request->ip()]);

        return response()
            ->view('admin.usuario-senha-redefinida', [
                'usuario' => $usuario->fresh(),
                'perfilRotulo' => self::PERFIS[$usuario->perfil] ?? $usuario->perfil,
                'senha' => $senha,
                'urlLogin' => route('login'),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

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
        // Senha inicial: no primeiro acesso a pessoa escolhe a senha pessoal.
        $user->forceFill(['senha_temporaria' => true])->save();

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
