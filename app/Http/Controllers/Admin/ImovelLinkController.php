<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ImovelStaging;
use App\Models\ImovelStagingLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Vídeos e tour virtual de cada imóvel: o administrador cadastra título e
 * link, escolhe o destino (Vídeos ou Tour Virtual), marca quais entram no
 * relatório final e define a ordem. Rotas só sob o middleware "admin":
 * corretor/captador recebe 403 mesmo chamando direto.
 */
class ImovelLinkController extends Controller
{
    public function imoveis(): View
    {
        $imoveis = ImovelStaging::query()
            ->with('corretor:id,name')
            ->withCount(['links', 'links as links_no_relatorio_count' => fn ($q) => $q->where('incluir_no_relatorio', true)])
            ->latest('id')
            ->limit(200)
            ->get(['id', 'corretor_id', 'tipo_imovel', 'bairro', 'cidade', 'logradouro', 'numero', 'status_propagacao', 'updated_at']);

        return view('admin.imoveis', ['imoveis' => $imoveis]);
    }

    public function index(ImovelStaging $imovel): View
    {
        $links = $imovel->links()->get()->groupBy('destino');

        return view('admin.imovel-links', [
            'imovel' => $imovel,
            'destinos' => ImovelStagingLink::DESTINOS,
            'links' => $links,
        ]);
    }

    public function store(Request $request, ImovelStaging $imovel): RedirectResponse
    {
        $dados = $this->validar($request);

        $imovel->links()->create([
            ...$dados,
            'incluir_no_relatorio' => $request->boolean('incluir_no_relatorio', true),
            'ordem' => (int) $imovel->links()->where('destino', $dados['destino'])->max('ordem') + 1,
            'criado_por_user_id' => $request->user()->id,
        ]);

        return redirect()->route('admin.imoveis.links.index', $imovel)->with('sucesso', 'Link cadastrado.');
    }

    public function update(Request $request, ImovelStaging $imovel, ImovelStagingLink $link): RedirectResponse
    {
        $this->garantirPertencimento($imovel, $link);
        $dados = $this->validar($request);

        if ($dados['destino'] !== $link->destino) {
            // Mudou de seção: entra no fim da nova lista.
            $dados['ordem'] = (int) $imovel->links()->where('destino', $dados['destino'])->max('ordem') + 1;
        }

        $link->update([...$dados, 'incluir_no_relatorio' => $request->boolean('incluir_no_relatorio')]);

        return redirect()->route('admin.imoveis.links.index', $imovel)->with('sucesso', 'Link atualizado.');
    }

    /** Marca/desmarca "entra no relatório". */
    public function selecao(Request $request, ImovelStaging $imovel, ImovelStagingLink $link): RedirectResponse
    {
        $this->garantirPertencimento($imovel, $link);
        $request->validate(['incluir_no_relatorio' => ['required', 'boolean']]);
        $link->update(['incluir_no_relatorio' => $request->boolean('incluir_no_relatorio')]);

        return redirect()->route('admin.imoveis.links.index', $imovel)
            ->with('sucesso', $link->incluir_no_relatorio ? 'O link entra no relatório.' : 'O link saiu do relatório.');
    }

    /** Sobe ou desce o link dentro da sua seção (Vídeos ou Tour Virtual). */
    public function mover(Request $request, ImovelStaging $imovel, ImovelStagingLink $link): RedirectResponse
    {
        $this->garantirPertencimento($imovel, $link);
        $direcao = $request->validate(['direcao' => ['required', Rule::in(['cima', 'baixo'])]])['direcao'];

        DB::transaction(function () use ($imovel, $link, $direcao) {
            $lista = $imovel->links()->where('destino', $link->destino)->lockForUpdate()->get()->values();
            $posicao = $lista->search(fn (ImovelStagingLink $l) => $l->id === $link->id);
            $alvo = $direcao === 'cima' ? $posicao - 1 : $posicao + 1;
            if ($posicao === false || $alvo < 0 || $alvo >= $lista->count()) {
                return;
            }

            $ordenada = $lista->all();
            [$ordenada[$posicao], $ordenada[$alvo]] = [$ordenada[$alvo], $ordenada[$posicao]];
            foreach ($ordenada as $i => $item) {
                $item->update(['ordem' => $i + 1]);
            }
        });

        return redirect()->route('admin.imoveis.links.index', $imovel);
    }

    public function destroy(ImovelStaging $imovel, ImovelStagingLink $link): RedirectResponse
    {
        $this->garantirPertencimento($imovel, $link);
        $link->delete();

        return redirect()->route('admin.imoveis.links.index', $imovel)->with('sucesso', 'Link removido.');
    }

    /** @return array{titulo: string, url: string, destino: string} */
    private function validar(Request $request): array
    {
        return $request->validate([
            'titulo' => ['required', 'string', 'max:120'],
            'url' => ['required', 'string', 'max:2048', 'url:http,https'],
            'destino' => ['required', Rule::in(array_keys(ImovelStagingLink::DESTINOS))],
        ], [
            'titulo.required' => 'Informe o título.',
            'url.required' => 'Informe o link.',
            'url.url' => 'Informe um link completo, começando com https://.',
            'destino.in' => 'Escolha Vídeos ou Tour Virtual.',
        ]);
    }

    private function garantirPertencimento(ImovelStaging $imovel, ImovelStagingLink $link): void
    {
        abort_if((int) $link->imovel_staging_id !== (int) $imovel->id, 404);
    }
}
