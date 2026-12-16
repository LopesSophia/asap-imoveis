<?php

namespace App\Services;

use App\Exceptions\PortalSsoException;
use App\Models\DispositivoCorretor;
use App\Models\User;
use App\Models\VinculoPortal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cria ou vincula a conta de corretor de quem foi autorizado no cadastro do
 * Portal. Só age quando não há dúvida; o resto volta como pendência com o
 * motivo, para o administrador resolver:
 *
 *  - e-mail igual + nome compatível → vincula a conta existente;
 *  - e-mail livre e nenhuma conta parecida sem vínculo → cria a conta;
 *  - qualquer outro caso → pendente.
 *
 * Nunca cria, altera ou vincula administrador, nem reativa conta.
 */
class ProvisionamentoPortalService
{
    public const CRIAR = 'criar';

    public const VINCULAR = 'vincular';

    public const VINCULADO = 'vinculado';

    public const PENDENTE = 'pendente';

    public function __construct(private readonly PortalSsoService $portal) {}

    /**
     * O que aconteceria com esta pessoa agora (não grava nada).
     *
     * @param  array{id: int, usuario: string, nome: string, email: ?string}  $pessoa
     * @return array{acao: string, motivo: ?string, conta: ?array, navegador: ?string}
     */
    public function avaliar(array $pessoa): array
    {
        $vinculo = VinculoPortal::with('user')->where('portal_user_id', $pessoa['id'])->first();
        if ($vinculo) {
            $conta = $vinculo->user;

            return $conta->ativo && ! $conta->ehAdministrador()
                ? $this->resultado(self::VINCULADO, null, $conta, $this->navegador($conta, $vinculo))
                : $this->resultado(self::PENDENTE, 'conta_indisponivel', $conta);
        }

        $email = mb_strtolower(trim((string) $pessoa['email']));
        $doEmail = $email === '' ? collect() : User::query()->whereRaw('lower(email) = ?', [$email])->get();

        if ($doEmail->count() > 1) {
            return $this->resultado(self::PENDENTE, 'email_repetido', $doEmail->first());
        }

        if ($conta = $doEmail->first()) {
            $motivo = match (true) {
                $conta->ehAdministrador() => 'conta_administrador',
                ! $conta->ativo => 'conta_inativa',
                VinculoPortal::where('user_id', $conta->id)->exists() => 'conta_de_outro_usuario',
                ! self::nomesCompativeis($pessoa['nome'], $conta->name) => 'nome_diferente',
                default => null,
            };

            return $motivo
                ? $this->resultado(self::PENDENTE, $motivo, $conta)
                : $this->resultado(self::VINCULAR, null, $conta, $this->navegador($conta, null));
        }

        // Conta de nome parecido, ainda sem vínculo: pode ser a mesma pessoa com outro e-mail.
        $parecida = $this->contasSemVinculo()->first(fn (User $u) => self::nomesCompativeis($pessoa['nome'], $u->name));

        return match (true) {
            $email === '' => $this->resultado(self::PENDENTE, 'sem_email', $parecida),
            $parecida !== null => $this->resultado(self::PENDENTE, 'conta_parecida', $parecida),
            default => $this->resultado(self::CRIAR, null, null, 'primeiro_liberado'),
        };
    }

    /**
     * Executa a ação avaliada. Com $esperado (prévia), só age se a situação
     * ainda for exatamente a que o administrador conferiu.
     *
     * @param  array{acao: string, conta_id: ?int}|null  $esperado
     */
    public function liberar(array $pessoa, ?array $esperado, string $autorizadoPor, ?string $ip): array
    {
        try {
            return DB::transaction(function () use ($pessoa, $esperado, $autorizadoPor, $ip) {
                $r = $this->avaliar($pessoa);

                if ($r['acao'] === self::VINCULADO || $r['acao'] === self::PENDENTE) {
                    return $r;
                }
                if ($esperado && [$esperado['acao'], $esperado['conta_id']] !== [$r['acao'], $r['conta']['id'] ?? null]) {
                    return $this->resultado(self::PENDENTE, 'previa_desatualizada', null);
                }

                // Conta nova: a senha aleatória é descartada; a entrada é pelo Portal.
                $conta = $r['acao'] === self::CRIAR
                    ? User::create([
                        'name' => $pessoa['nome'],
                        'email' => mb_strtolower(trim($pessoa['email'])),
                        'password' => Str::random(64),
                        'perfil' => User::PERFIL_CORRETOR,
                        'ativo' => true,
                    ])
                    : User::findOrFail($r['conta']['id']);

                $this->portal->vincular($conta, $pessoa, null, $ip, $autorizadoPor, $r['acao'] === self::CRIAR);

                return $this->avaliar($pessoa);
            });
        } catch (UniqueConstraintViolationException|PortalSsoException) {
            // Outra requisição chegou primeiro: vale o que ficou gravado.
            $r = $this->avaliar($pessoa);

            return $r['acao'] === self::VINCULADO ? $r : $this->resultado(self::PENDENTE, 'previa_desatualizada', null);
        }
    }

    /** Todas as palavras do nome mais curto aparecem no mais longo (sem acento, caixa ou "de/da/dos"). */
    public static function nomesCompativeis(string $a, string $b): bool
    {
        $palavras = fn (string $n) => array_values(array_unique(array_diff(
            preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($n)), -1, PREG_SPLIT_NO_EMPTY),
            ['de', 'da', 'do', 'das', 'dos', 'e'],
        )));
        [$a, $b] = [$palavras($a), $palavras($b)];
        [$curto, $longo] = count($a) <= count($b) ? [$a, $b] : [$b, $a];

        return $curto !== [] && array_diff($curto, $longo) === [];
    }

    /** @return Collection<int, User> */
    private function contasSemVinculo(): Collection
    {
        return User::query()->whereNotIn('id', VinculoPortal::query()->select('user_id'))->orderBy('id')->get();
    }

    private function navegador(User $conta, ?VinculoPortal $vinculo): string
    {
        return match (true) {
            DispositivoCorretor::where('user_id', $conta->id)->where('status', DispositivoCorretor::STATUS_ATIVO)->exists() => 'aprovado',
            $vinculo ? $vinculo->primeiroNavegadorLiberado() : $this->portal->podeLiberarPrimeiroNavegador($conta) => 'primeiro_liberado',
            default => 'precisa_aprovacao',
        };
    }

    private function resultado(string $acao, ?string $motivo, ?User $conta, ?string $navegador = null): array
    {
        return [
            'acao' => $acao,
            'motivo' => $motivo,
            'conta' => $conta ? ['id' => $conta->id, 'nome' => $conta->name, 'email' => $conta->email] : null,
            'navegador' => $navegador,
        ];
    }
}
