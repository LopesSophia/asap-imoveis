<?php

namespace App\Services;

use App\Exceptions\PortalSsoException;
use App\Models\AuditoriaAcesso;
use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Models\VinculoPortal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Login único com o Portal do Corretor: conversa entre servidores e vínculo
 * das contas. O Portal só diz quem é a pessoa; nada aqui concede acesso.
 */
class PortalSsoService
{
    /** Id do vínculo usado para abrir a sessão (só em sessões vindas do Portal). */
    public const CHAVE_SESSAO = 'portal.vinculo_id';

    /** Dados da ida ao Portal (state e verificador), de uso único. */
    public const CHAVE_IDA = 'portal.ida';

    public function __construct(private readonly DispositivoCorretorService $navegadores) {}

    public function ligado(): bool
    {
        return strlen(config('portal.segredo')) >= 32;
    }

    public static function aleatorio(): string
    {
        return self::base64url(random_bytes(32));
    }

    public function urlDeAutorizacao(string $state, string $verificador): string
    {
        return config('portal.url').'/sso/asap/autorizar?'.http_build_query([
            'state' => $state,
            'desafio' => self::base64url(hash('sha256', $verificador, true)),
        ]);
    }

    /** @return array{id: int, usuario: string, nome: string} */
    public function trocarCodigo(string $codigo, string $verificador): array
    {
        $resposta = $this->chamar(fn (PendingRequest $http) => $http->post('/api/sso/asap/trocar', [
            'codigo' => $codigo,
            'verificador' => $verificador,
        ]));

        if ($resposta->status() === 400) {
            throw new PortalSsoException('Sua sessão do Portal não foi confirmada a tempo. Abra o ASAP de novo pelo Portal.');
        }

        return $this->pessoa($resposta);
    }

    /** @return array{id: int, usuario: string, nome: string}|null */
    public function buscarUsuario(string $usuario): ?array
    {
        $resposta = $this->chamar(fn (PendingRequest $http) => $http->get('/api/sso/asap/usuario', ['usuario' => $usuario]));

        return $resposta->status() === 404 ? null : $this->pessoa($resposta);
    }

    /**
     * O vínculo é a autorização do cadastro: também libera o primeiro navegador
     * da conta, se ela nunca teve um decidido.
     *
     * @param  array{id: int, usuario: string, nome: string}  $pessoa
     * @param  User|null  $admin  administrador do ASAP, ou null quando a autorização veio do Portal ($autorizadoPor).
     */
    public function vincular(User $user, array $pessoa, ?User $admin, ?string $ip, ?string $autorizadoPor = null, bool $contaCriada = false): VinculoPortal
    {
        if ($user->ehAdministrador()) {
            throw new PortalSsoException('Contas de administrador entram só com e-mail e senha.');
        }

        try {
            return DB::transaction(function () use ($user, $pessoa, $admin, $ip, $autorizadoPor, $contaCriada) {
                $vinculo = VinculoPortal::create([
                    'user_id' => $user->id,
                    'portal_user_id' => $pessoa['id'],
                    'portal_usuario' => $pessoa['usuario'],
                    'portal_nome' => $pessoa['nome'],
                    'primeiro_navegador_ate' => $this->podeLiberarPrimeiroNavegador($user) ? now()->addDays(config('portal.primeiro_navegador_dias')) : null,
                    'vinculado_por_user_id' => $admin?->id,
                ]);
                $this->auditar(AuditoriaAcesso::TIPO_PORTAL_VINCULADO, $user, $vinculo, $admin, $ip, array_filter([
                    'autorizado_por' => $autorizadoPor,
                    'conta_criada' => $contaCriada,
                ]));

                return $vinculo;
            });
        } catch (UniqueConstraintViolationException) {
            throw new PortalSsoException('Esta conta ou este usuário do Portal já tem um vínculo. Remova o vínculo atual primeiro.');
        }
    }

    /** Conta que já teve navegador aprovado, trocado, revogado ou recusado segue a aprovação normal. */
    public function podeLiberarPrimeiroNavegador(User $user): bool
    {
        return ! DispositivoCorretor::where('user_id', $user->id)->where('status', '!=', DispositivoCorretor::STATUS_PENDENTE)->exists()
            && ! AuditoriaAcesso::where('user_id', $user->id)->whereIn('tipo', [
                AuditoriaAcesso::TIPO_DISPOSITIVO_TROCADO,
                AuditoriaAcesso::TIPO_DISPOSITIVO_REVOGADO,
                AuditoriaAcesso::TIPO_PRIMEIRO_NAVEGADOR,
            ])->exists();
    }

    /**
     * Usa a autorização do cadastro para aprovar este navegador. Uso único: a
     * linha do vínculo é consumida de forma atômica antes de aprovar.
     *
     * @return array{0: DispositivoCorretor, 1: string}|null navegador e token do cookie, ou null se precisa de aprovação
     */
    public function liberarPrimeiroNavegador(VinculoPortal $vinculo, mixed $tokenAtual, ?string $ip, ?string $userAgent): ?array
    {
        return DB::transaction(function () use ($vinculo, $tokenAtual, $ip, $userAgent) {
            $usada = VinculoPortal::whereKey($vinculo->id)->where('primeiro_navegador_ate', '>', now())->update(['primeiro_navegador_ate' => null]);
            if ($usada !== 1 || ! $this->podeLiberarPrimeiroNavegador($vinculo->user)) {
                return null;
            }

            [$navegador, $token] = $this->navegadores->solicitar($vinculo->user, $tokenAtual, null, $ip, $userAgent);
            $navegador->forceFill([
                'status' => DispositivoCorretor::STATUS_ATIVO,
                'ativo_chave' => $vinculo->user_id,
                'decidido_em' => now(),
            ])->save();
            $this->auditar(AuditoriaAcesso::TIPO_PRIMEIRO_NAVEGADOR, $vinculo->user, $vinculo, null, $ip, [
                'dispositivo_autorizado' => ['id' => $navegador->id, 'nome' => $navegador->nome],
            ]);

            return [$navegador, $token];
        });
    }

    /** As sessões abertas pelo Portal caem na requisição seguinte (GarantirAcessoAutorizado). */
    public function desvincular(User $user, User $admin, ?string $ip): void
    {
        DB::transaction(function () use ($user, $admin, $ip) {
            $vinculo = VinculoPortal::where('user_id', $user->id)->lockForUpdate()->first();
            if (! $vinculo) {
                return;
            }
            $this->auditar(AuditoriaAcesso::TIPO_PORTAL_DESVINCULADO, $user, $vinculo, $admin, $ip);
            $vinculo->delete();
        });
    }

    // ------------------------------------------------------------------

    private function chamar(callable $pedido): Response
    {
        if (! $this->ligado()) {
            throw new PortalSsoException('A entrada pelo Portal não está disponível. Use seu e-mail e senha do ASAP.');
        }

        try {
            return $pedido(Http::baseUrl(config('portal.url'))
                ->withToken(config('portal.segredo'))
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(10)
                ->acceptJson());
        } catch (ConnectionException) {
            Log::warning('portal.sso.sem_conexao');
            throw new PortalSsoException('Não foi possível falar com o Portal agora. Tente de novo ou use seu e-mail e senha do ASAP.');
        }
    }

    /** @return array{id: int, usuario: string, nome: string} */
    private function pessoa(Response $resposta): array
    {
        $d = $resposta->status() === 200 ? $resposta->json() : null;

        if (! is_array($d) || ! is_int($d['id'] ?? null) || ! is_string($d['usuario'] ?? null) || ! is_string($d['nome'] ?? null)) {
            Log::warning('portal.sso.resposta_inesperada', ['status' => $resposta->status()]);
            throw new PortalSsoException('O Portal não confirmou o acesso. Tente de novo ou use seu e-mail e senha do ASAP.');
        }

        return ['id' => $d['id'], 'usuario' => $d['usuario'], 'nome' => $d['nome']];
    }

    private function auditar(string $tipo, User $user, VinculoPortal $vinculo, ?User $admin, ?string $ip, array $extras = []): void
    {
        AuditoriaAcesso::create([
            'tipo' => $tipo,
            'user_id' => $user->id,
            'admin_user_id' => $admin?->id,
            'ip' => $ip,
            'dados' => ['portal_user_id' => $vinculo->portal_user_id, 'portal_usuario' => $vinculo->portal_usuario, ...$extras],
        ]);
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
