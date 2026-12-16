<?php

namespace App\Services;

use App\Exceptions\DispositivoCorretorException;
use App\Models\AuditoriaAcesso;
use App\Models\DispositivoCorretor;
use App\Models\SessaoDispositivo;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Navegador autorizado do corretor:
 *
 *   CORRETOR ATIVO + SENHA CORRETA + COOKIE DO NAVEGADOR APROVADO = acesso
 *
 *  - navegador novo: depois da senha, o corretor pede a liberação; o
 *    servidor grava um token aleatório num cookie persistente HttpOnly e
 *    guarda só o hash dele, com status "pendente". Pendente não tem sessão:
 *    nenhuma página, API ou foto;
 *  - enquanto o pedido estiver pendente ou for recusado, o navegador atual
 *    continua autorizado;
 *  - no máximo 1 navegador ativo por conta (índice único no banco); aprovar
 *    a troca exige confirmar qual sai, e a troca inteira (apagar o vínculo do
 *    antigo, destruir as sessões dele, auditar, ativar o novo) acontece numa
 *    única transação;
 *  - IP é só auditoria, nunca fator de autorização.
 */
class DispositivoCorretorService
{
    public const CHAVE_SESSAO = 'acesso.dispositivo_id';

    public const CHAVE_LOGIN_PENDENTE = 'acesso.login_navegador';

    public const MENSAGEM_AGUARDANDO = 'Seu acesso aguarda liberação do administrador.';

    public const MENSAGEM_RECUSADO = 'A liberação deste navegador foi recusada pelo administrador.';

    // ------------------------------------------------------------------
    // Token do navegador (corretor)
    // ------------------------------------------------------------------

    public static function novoToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Só aceita o formato gerado por novoToken() (64 hex). */
    public static function tokenValido(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[0-9a-f]{64}$/', $token) === 1;
    }

    public static function hashDoToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Persistente, HttpOnly, SameSite; Secure em produção (ou se configurado). */
    public static function cookie(string $token): Cookie
    {
        $secure = config('acesso.cookie_secure') ?? app()->isProduction();

        return cookie(
            config('acesso.cookie_navegador'),
            $token,
            (int) config('acesso.cookie_dias') * 24 * 60,
            '/',
            null,
            $secure,
            true,
            false,
            config('acesso.cookie_same_site', 'lax'),
        );
    }

    /** O registro deste navegador para a conta (qualquer status), ou null. */
    public function navegadorDe(User $user, mixed $token): ?DispositivoCorretor
    {
        if (! self::tokenValido($token)) {
            return null;
        }

        return DispositivoCorretor::query()
            ->where('user_id', $user->id)
            ->where('token_hash', self::hashDoToken($token))
            ->first();
    }

    /** Identidade conferida, navegador não aprovado: abre só a etapa de solicitar (sem sessão de usuário). */
    public function abrirPedidoDeLiberacao(Request $request, User $user, ?DispositivoCorretor $navegador): void
    {
        $request->session()->put(self::CHAVE_LOGIN_PENDENTE, [
            'user_id' => $user->id,
            'recusado' => $navegador?->status === DispositivoCorretor::STATUS_RECUSADO,
            'expira' => now()->addMinutes((int) config('acesso.login_pendente_minutos'))->getTimestamp(),
        ]);
    }

    /**
     * Pedido de liberação deste navegador. Reaproveita o token do cookie, se
     * houver (o mesmo navegador pode pertencer a mais de uma conta); senão
     * gera um novo. Devolve o registro pendente e o token para o cookie.
     *
     * @return array{0: DispositivoCorretor, 1: string}
     */
    public function solicitar(User $user, mixed $tokenAtual, ?string $nome, ?string $ip, ?string $userAgent): array
    {
        $token = self::tokenValido($tokenAtual) ? $tokenAtual : self::novoToken();
        $hash = self::hashDoToken($token);

        $navegador = DB::transaction(function () use ($user, $hash, $nome, $ip, $userAgent) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $existente = DispositivoCorretor::query()->where('user_id', $user->id)->where('token_hash', $hash)->first();

            if ($existente?->status === DispositivoCorretor::STATUS_ATIVO) {
                throw new DispositivoCorretorException('Este navegador já está autorizado.');
            }
            if ($existente?->status === DispositivoCorretor::STATUS_PENDENTE) {
                return $existente;
            }

            // Um pedido pendente por conta: o mais novo substitui o anterior.
            // Pedido recusado deste mesmo navegador dá lugar ao novo pedido.
            // O navegador ativo (se houver) não é tocado.
            DispositivoCorretor::where('user_id', $user->id)
                ->where(fn ($q) => $q->where('status', DispositivoCorretor::STATUS_PENDENTE)->orWhere('token_hash', $hash))
                ->where('status', '!=', DispositivoCorretor::STATUS_ATIVO)
                ->delete();

            $navegador = DispositivoCorretor::create([
                'user_id' => $user->id,
                'status' => DispositivoCorretor::STATUS_PENDENTE,
                'token_hash' => $hash,
                'nome' => $this->nome($nome, $userAgent),
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500),
                'ip_solicitacao' => $ip,
                'ultimo_ip' => $ip,
                'solicitado_em' => now(),
            ]);

            Log::info('navegador.solicitado', ['user_id' => $user->id, 'dispositivo_id' => $navegador->id, 'ip' => $ip]);

            return $navegador;
        });

        return [$navegador, $token];
    }

    public function registrarSessao(DispositivoCorretor $dispositivo, string $sessionId, ?string $ip): void
    {
        SessaoDispositivo::create(['dispositivo_id' => $dispositivo->id, 'session_id' => $sessionId]);
        $dispositivo->forceFill(['ultimo_acesso_em' => now(), 'ultimo_ip' => $ip])->save();
    }

    /**
     * A sessão continua válida só enquanto o navegador dela for o ativo da
     * conta E a requisição trouxer o cookie desse navegador.
     */
    public function sessaoValida(User $user, mixed $dispositivoId, mixed $token, ?string $ip): bool
    {
        if (! is_numeric($dispositivoId) || ! self::tokenValido($token)) {
            return false;
        }

        $dispositivo = DispositivoCorretor::query()
            ->whereKey((int) $dispositivoId)
            ->where('user_id', $user->id)
            ->where('status', DispositivoCorretor::STATUS_ATIVO)
            ->first();

        if (! $dispositivo || ! hash_equals($dispositivo->token_hash, self::hashDoToken($token))) {
            return false;
        }

        if (! $dispositivo->ultimo_acesso_em || $dispositivo->ultimo_acesso_em->lt(now()->subMinute()) || $dispositivo->ultimo_ip !== $ip) {
            $dispositivo->forceFill(['ultimo_acesso_em' => now(), 'ultimo_ip' => $ip])->saveQuietly();
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Decisões (administrador)
    // ------------------------------------------------------------------

    /**
     * @param  int|null  $substituirId  id do dispositivo ativo que sai (obrigatório quando existe um).
     */
    public function aprovar(DispositivoCorretor $dispositivo, User $admin, ?int $substituirId, ?string $ipAdmin): DispositivoCorretor
    {
        return DB::transaction(function () use ($dispositivo, $admin, $substituirId, $ipAdmin) {
            User::query()->whereKey($dispositivo->user_id)->lockForUpdate()->first();
            $novo = DispositivoCorretor::query()->whereKey($dispositivo->id)->lockForUpdate()->first();

            if (! $novo || $novo->status !== DispositivoCorretor::STATUS_PENDENTE) {
                throw new DispositivoCorretorException('Só é possível aprovar uma solicitação pendente.');
            }

            $antigo = DispositivoCorretor::query()
                ->where('user_id', $novo->user_id)
                ->where('status', DispositivoCorretor::STATUS_ATIVO)
                ->lockForUpdate()
                ->first();

            if ($antigo && $antigo->id !== $substituirId) {
                throw new DispositivoCorretorException(
                    "Este corretor já tem o navegador \"{$antigo->rotulo()}\" autorizado. Confirme a substituição para aprovar o novo."
                );
            }
            if (! $antigo && $substituirId !== null) {
                throw new DispositivoCorretorException('O navegador indicado para substituição não está mais autorizado.');
            }

            if ($antigo) {
                AuditoriaAcesso::create([
                    'tipo' => AuditoriaAcesso::TIPO_DISPOSITIVO_TROCADO,
                    'user_id' => $novo->user_id,
                    'admin_user_id' => $admin->id,
                    'ip' => $ipAdmin,
                    'dados' => [
                        'dispositivo_removido' => $this->retrato($antigo),
                        'dispositivo_autorizado' => $this->retrato($novo),
                    ],
                ]);

                $this->removerDispositivo($antigo);
            }

            $novo->forceFill([
                'status' => DispositivoCorretor::STATUS_ATIVO,
                'ativo_chave' => $novo->user_id,
                'decidido_em' => now(),
                'decidido_por_user_id' => $admin->id,
            ])->save();

            Log::info('dispositivo.aprovado', ['dispositivo_id' => $novo->id, 'user_id' => $novo->user_id, 'substituido' => (bool) $antigo, 'admin_id' => $admin->id]);

            return $novo;
        });
    }

    public function recusar(DispositivoCorretor $dispositivo, User $admin): DispositivoCorretor
    {
        return DB::transaction(function () use ($dispositivo, $admin) {
            $dispositivo = DispositivoCorretor::query()->whereKey($dispositivo->id)->lockForUpdate()->first();

            if (! $dispositivo || $dispositivo->status !== DispositivoCorretor::STATUS_PENDENTE) {
                throw new DispositivoCorretorException('Só é possível recusar uma solicitação pendente.');
            }

            $dispositivo->forceFill([
                'status' => DispositivoCorretor::STATUS_RECUSADO,
                'decidido_em' => now(),
                'decidido_por_user_id' => $admin->id,
            ])->save();

            Log::info('dispositivo.recusado', ['dispositivo_id' => $dispositivo->id, 'admin_id' => $admin->id]);

            return $dispositivo;
        });
    }

    /** Perda do aparelho, suspeita de compartilhamento etc.: remove o ativo sem colocar outro. */
    public function revogar(DispositivoCorretor $dispositivo, User $admin, ?string $ipAdmin): void
    {
        DB::transaction(function () use ($dispositivo, $admin, $ipAdmin) {
            $dispositivo = DispositivoCorretor::query()->whereKey($dispositivo->id)->lockForUpdate()->first();

            if (! $dispositivo || $dispositivo->status !== DispositivoCorretor::STATUS_ATIVO) {
                throw new DispositivoCorretorException('Só é possível revogar um navegador autorizado.');
            }

            AuditoriaAcesso::create([
                'tipo' => AuditoriaAcesso::TIPO_DISPOSITIVO_REVOGADO,
                'user_id' => $dispositivo->user_id,
                'admin_user_id' => $admin->id,
                'ip' => $ipAdmin,
                'dados' => ['dispositivo_removido' => $this->retrato($dispositivo)],
            ]);

            $this->removerDispositivo($dispositivo);
        });
    }

    /**
     * Remove o vínculo do navegador com o corretor: destrói as sessões
     * abertas por ele e apaga a linha (com o hash do token).
     * Chamado sempre dentro da transação de aprovar/revogar.
     */
    private function removerDispositivo(DispositivoCorretor $dispositivo): void
    {
        $handler = app('session')->driver()->getHandler();

        foreach ($dispositivo->sessoes()->pluck('session_id') as $sessionId) {
            $handler->destroy($sessionId);
        }

        $dispositivo->sessoes()->delete();
        $dispositivo->delete();
    }

    /** O que identifica o navegador no evento de auditoria (sem o hash completo). */
    private function retrato(DispositivoCorretor $d): array
    {
        return [
            'id' => $d->id,
            'nome' => $d->nome,
            'user_agent' => $d->user_agent,
            'token_hash_inicio' => substr((string) $d->token_hash, 0, 12),
            'ip_solicitacao' => $d->ip_solicitacao,
            'ultimo_ip' => $d->ultimo_ip,
            'solicitado_em' => $d->solicitado_em?->toIso8601String(),
            'aprovado_em' => $d->decidido_em?->toIso8601String(),
            'ultimo_acesso_em' => $d->ultimo_acesso_em?->toIso8601String(),
        ];
    }

    private function nome(?string $nome, ?string $userAgent): ?string
    {
        $nome = trim((string) $nome);
        if ($nome !== '') {
            return mb_substr($nome, 0, 120);
        }

        if ($userAgent === null) {
            return null;
        }

        $navegador = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'Chrome/') => 'Chrome',
            str_contains($userAgent, 'Firefox/') => 'Firefox',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => 'Navegador',
        };

        $so = match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone',
            str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Mac OS') => 'Mac',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'Navegador',
        };

        return $navegador.' no '.$so.' — '.now()->format('d/m/Y H:i');
    }
}
