<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SenhaUsuarioService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Cadastro de contas do ASAP (corretor ou administrador).
 *
 *   php artisan asap:usuario criar fulano@x.com --nome="Fulano" [--admin]
 *   php artisan asap:usuario desativar fulano@x.com
 *   php artisan asap:usuario ativar fulano@x.com
 *   php artisan asap:usuario redefinir-senha fulano@x.com
 *
 * A senha é gerada aleatoriamente e exibida uma única vez (como o PIN
 * temporário do APP Vistoria), a menos que --senha seja informada.
 */
class GerenciarUsuarioAsap extends Command
{
    protected $signature = 'asap:usuario
        {acao : criar | ativar | desativar | redefinir-senha}
        {email : e-mail da conta}
        {--nome= : nome (obrigatório em criar)}
        {--admin : cria como administrador}
        {--senha= : define a senha em vez de gerar uma}';

    protected $description = 'Cadastra, ativa, desativa ou redefine a senha de uma conta do ASAP';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        if (Validator::make(['email' => $email], ['email' => 'required|email'])->fails()) {
            $this->error('E-mail inválido.');

            return self::FAILURE;
        }

        return match ($this->argument('acao')) {
            'criar' => $this->criar($email),
            'ativar' => $this->definirAtivo($email, true),
            'desativar' => $this->definirAtivo($email, false),
            'redefinir-senha' => $this->redefinirSenha($email),
            default => $this->falhar('Ação desconhecida. Use: criar, ativar, desativar ou redefinir-senha.'),
        };
    }

    private function criar(string $email): int
    {
        $nome = trim((string) $this->option('nome'));

        if ($nome === '') {
            return $this->falhar('Informe --nome.');
        }

        if (User::where('email', $email)->exists()) {
            return $this->falhar('Já existe uma conta com este e-mail.');
        }

        [$senha, $gerada] = $this->senha();

        $user = User::create([
            'name' => $nome,
            'email' => $email,
            'password' => $senha,
            'perfil' => $this->option('admin') ? User::PERFIL_ADMINISTRADOR : User::PERFIL_CORRETOR,
            'ativo' => true,
        ]);
        // Senha inicial: no primeiro acesso a pessoa escolhe a senha pessoal.
        $user->forceFill(['senha_temporaria' => true])->save();

        $this->info('Conta criada ('.($this->option('admin') ? 'administrador' : 'corretor').').');
        $this->mostrarSenha($senha, $gerada);

        return self::SUCCESS;
    }

    private function definirAtivo(string $email, bool $ativo): int
    {
        $user = User::where('email', $email)->first();

        if (! $user) {
            return $this->falhar('Conta não encontrada.');
        }

        $user->forceFill(['ativo' => $ativo])->save();
        $this->info($ativo ? 'Conta ativada.' : 'Conta desativada (sessões abertas perdem o acesso na próxima requisição).');

        return self::SUCCESS;
    }

    private function redefinirSenha(string $email): int
    {
        $user = User::where('email', $email)->first();

        if (! $user) {
            return $this->falhar('Conta não encontrada.');
        }

        [$senha, $gerada] = $this->senha();
        // Mesma regra da tela do administrador: senha temporária (a pessoa
        // escolhe a pessoal no próximo acesso) e sessões abertas encerradas.
        // Perfil, conta ativa e navegador aprovado não mudam.
        app(SenhaUsuarioService::class)->redefinirTemporaria($user, $senha, null, null);
        $this->info('Senha redefinida (temporária: a pessoa escolhe a senha pessoal no próximo acesso; sessões abertas encerradas).');
        $this->mostrarSenha($senha, $gerada);

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: bool} */
    private function senha(): array
    {
        $informada = (string) $this->option('senha');

        return $informada !== '' ? [$informada, false] : [Str::password(14, symbols: false), true];
    }

    private function mostrarSenha(string $senha, bool $gerada): void
    {
        if ($gerada) {
            $this->line("Senha temporária (exibida só agora): {$senha}");
        }
    }

    private function falhar(string $mensagem): int
    {
        $this->error($mensagem);

        return self::FAILURE;
    }
}
