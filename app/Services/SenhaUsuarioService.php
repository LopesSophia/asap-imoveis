<?php

namespace App\Services;

use App\Models\AuditoriaAcesso;
use App\Models\DispositivoCorretor;
use App\Models\SessaoDispositivo;
use App\Models\User;
use App\Support\SenhaInicial;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Senhas das contas do ASAP: redefinição pelo administrador (senha
 * temporária) e troca pelo próprio usuário.
 *
 * Toda troca incrementa users.senha_versao. A sessão guarda a versão com que
 * foi aberta (CHAVE_SESSAO) e GarantirAcessoAutorizado encerra a que ficou
 * para trás — funciona com qualquer driver de sessão. Com o driver
 * "database" (produção), as sessões antigas também são apagadas na hora.
 *
 * Nunca mexe em perfil, conta ativa ou aprovação do navegador: só a senha.
 * O texto puro nunca é gravado (cast "hashed" do User) nem registrado.
 */
class SenhaUsuarioService
{
    public const CHAVE_SESSAO = 'senha_versao';

    public const TAMANHO_MINIMO = 8;

    /** Regras da senha escolhida (pessoal ou temporária manual). */
    public static function regras(): array
    {
        return ['required', 'string', 'max:255', Password::min(self::TAMANHO_MINIMO)->letters()->numbers()];
    }

    /**
     * Redefine a senha como TEMPORÁRIA (o usuário escolhe a pessoal no
     * próximo acesso) e encerra todas as sessões abertas da conta.
     * Devolve a senha em texto puro para ser exibida uma única vez.
     */
    public function redefinirTemporaria(User $user, ?string $senhaManual, ?User $admin, ?string $ip): string
    {
        $senha = $senhaManual !== null && $senhaManual !== '' ? $senhaManual : SenhaInicial::gerar();

        DB::transaction(function () use ($user, $senha, $senhaManual, $admin, $ip) {
            $this->gravar($user, $senha, temporaria: true);
            $this->encerrarSessoes($user, exceto: null);

            AuditoriaAcesso::create([
                'tipo' => AuditoriaAcesso::TIPO_SENHA_REDEFINIDA,
                'user_id' => $user->id,
                'admin_user_id' => $admin?->id,
                'ip' => $ip,
                'dados' => ['modo' => $senhaManual !== null && $senhaManual !== '' ? 'manual' : 'automatica'],
            ]);
        });

        return $senha;
    }

    /**
     * O próprio usuário troca a senha: deixa de ser temporária, as OUTRAS
     * sessões são encerradas e a atual continua (com id novo).
     */
    public function alterarPropria(User $user, string $novaSenha, Request $request): void
    {
        $sessaoAntiga = $request->session()->getId();
        $eraTemporaria = (bool) $user->senha_temporaria;

        DB::transaction(function () use ($user, $novaSenha, $sessaoAntiga, $eraTemporaria, $request) {
            $this->gravar($user, $novaSenha, temporaria: false);
            $this->encerrarSessoes($user, exceto: $sessaoAntiga);

            AuditoriaAcesso::create([
                'tipo' => AuditoriaAcesso::TIPO_SENHA_ALTERADA,
                'user_id' => $user->id,
                'admin_user_id' => null,
                'ip' => $request->ip(),
                'dados' => ['era_temporaria' => $eraTemporaria],
            ]);
        });

        // Id de sessão novo após trocar a credencial; o vínculo com o
        // navegador aprovado acompanha o id novo.
        $request->session()->regenerate();
        SessaoDispositivo::where('session_id', $sessaoAntiga)->update(['session_id' => $request->session()->getId()]);
        $this->marcarSessao($request, $user);
    }

    /** Guarda na sessão a versão da senha com que ela foi aberta. */
    public function marcarSessao(Request $request, User $user): void
    {
        $request->session()->put(self::CHAVE_SESSAO, (int) $user->senha_versao);
    }

    /** A sessão foi aberta com a senha atual da conta? */
    public function sessaoEmDia(Request $request, User $user): bool
    {
        return (int) $request->session()->get(self::CHAVE_SESSAO, 0) === (int) $user->senha_versao;
    }

    private function gravar(User $user, string $senha, bool $temporaria): void
    {
        $user->forceFill([
            'password' => $senha,
            'senha_temporaria' => $temporaria,
            'senha_versao' => (int) $user->senha_versao + 1,
            'remember_token' => Str::random(60),
        ])->save();
    }

    /** Apaga as sessões da conta (menos $exceto) e os vínculos delas com o navegador aprovado. */
    private function encerrarSessoes(User $user, ?string $exceto): void
    {
        $handler = app('session')->driver()->getHandler();
        $dispositivos = DispositivoCorretor::where('user_id', $user->id)->pluck('id');

        $vinculos = SessaoDispositivo::whereIn('dispositivo_id', $dispositivos)
            ->when($exceto !== null, fn ($q) => $q->where('session_id', '!=', $exceto))
            ->pluck('session_id');

        foreach ($vinculos as $sessionId) {
            $handler->destroy($sessionId);
        }
        SessaoDispositivo::whereIn('session_id', $vinculos)->delete();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->when($exceto !== null, fn ($q) => $q->where('id', '!=', $exceto))
                ->delete();
        }
    }
}
