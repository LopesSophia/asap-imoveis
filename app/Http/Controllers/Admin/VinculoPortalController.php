<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\PortalSsoException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VinculoPortal;
use App\Services\PortalSsoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Vínculo da conta do ASAP com o usuário do Portal (rotas sob acesso.autorizado + admin). */
class VinculoPortalController extends Controller
{
    public function __construct(private readonly PortalSsoService $portal) {}

    /** Mostra o vínculo ou busca o usuário do Portal para o administrador conferir antes de vincular. */
    public function edit(Request $request, User $usuario): View
    {
        abort_if($usuario->ehAdministrador(), 404);

        $busca = trim($request->string('usuario_portal')->toString());
        $encontrado = $erro = null;

        if ($busca !== '') {
            try {
                $encontrado = $this->portal->buscarUsuario($busca);
                $erro = $encontrado ? null : 'Usuário não encontrado no Portal.';
            } catch (PortalSsoException $e) {
                $erro = $e->getMessage();
            }
        }

        return view('admin.usuario-portal', [
            'usuario' => $usuario,
            'vinculo' => VinculoPortal::where('user_id', $usuario->id)->first(),
            'busca' => $busca,
            'encontrado' => $encontrado,
            'erro' => $erro,
        ]);
    }

    public function store(Request $request, User $usuario): RedirectResponse
    {
        $dados = $request->validate([
            'usuario_portal' => ['required', 'string', 'max:100'],
            'portal_user_id' => ['required', 'integer'],
        ]);

        try {
            // Consulta de novo: vale o que o Portal diz agora, e precisa ser a pessoa conferida na tela.
            $pessoa = $this->portal->buscarUsuario($dados['usuario_portal']);
            if ($pessoa === null || $pessoa['id'] !== (int) $dados['portal_user_id']) {
                throw new PortalSsoException('O usuário do Portal mudou. Busque novamente.');
            }
            $this->portal->vincular($usuario, $pessoa, $request->user(), $request->ip());
        } catch (PortalSsoException $e) {
            return redirect()->route('admin.usuarios.portal.edit', $usuario)->withErrors(['portal' => $e->getMessage()]);
        }

        return redirect()->route('admin.usuarios.index')->with('sucesso', "{$usuario->name} agora entra pelo Portal como {$pessoa['nome']} ({$pessoa['usuario']}).");
    }

    public function destroy(Request $request, User $usuario): RedirectResponse
    {
        $this->portal->desvincular($usuario, $request->user(), $request->ip());

        return redirect()->route('admin.usuarios.index')->with('sucesso', "O vínculo de {$usuario->name} com o Portal foi removido.");
    }
}
