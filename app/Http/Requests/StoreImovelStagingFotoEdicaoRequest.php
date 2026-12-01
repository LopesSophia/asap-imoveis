<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreImovelStagingFotoEdicaoRequest extends FormRequest
{
    /**
     * O que o captador pode MARCAR por conta própria (além das sugestões da
     * análise): só elementos que não fazem parte do imóvel. Nada de
     * defeitos, acabamentos, móveis ou estrutura — não há categoria para isso.
     *
     * @var array<string, string>
     */
    public const CATEGORIAS_MANUAIS = [
        'objeto_temporario' => 'Objeto temporário',
        'logomarca' => 'Logomarca',
        'marca_dagua' => "Marca d'água",
    ];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Cada item é uma das sugestões {categoria, descricao} persistidas para
     * a PRÓPRIA foto (checado em withValidator()) ou uma marcação do
     * captador ("origem": "manual") com categoria da lista fechada acima e a
     * região marcada na foto. Marcação manual exige confirmar que a foto é
     * própria ou autorizada.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'itens' => ['required', 'array', 'min:1', 'max:10'],
            'itens.*.categoria' => ['required', 'string'],
            'itens.*.descricao' => ['nullable', 'string', 'max:120'],
            'itens.*.origem' => ['nullable', 'in:sugestao,manual'],
            'itens.*.regiao' => ['nullable', 'array'],
            'itens.*.regiao.x' => ['required_with:itens.*.regiao', 'numeric', 'between:0,1'],
            'itens.*.regiao.y' => ['required_with:itens.*.regiao', 'numeric', 'between:0,1'],
            'itens.*.regiao.largura' => ['required_with:itens.*.regiao', 'numeric', 'gt:0', 'max:1'],
            'itens.*.regiao.altura' => ['required_with:itens.*.regiao', 'numeric', 'gt:0', 'max:1'],
            'foto_autorizada' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'itens.max' => 'Marque no máximo 10 itens por edição.',
        ];
    }

    /**
     * @param  Validator  $validator
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $foto = $this->route('foto');
            $sugestoes = collect($foto?->itens_removiveis_sugeridos ?? []);
            $temManual = false;

            foreach ($this->input('itens', []) as $indice => $item) {
                if (! is_array($item)) {
                    continue;
                }

                if (($item['origem'] ?? 'sugestao') === 'manual') {
                    $temManual = true;

                    if (! isset(self::CATEGORIAS_MANUAIS[$item['categoria'] ?? ''])) {
                        $validator->errors()->add("itens.{$indice}", 'Só é possível marcar objeto temporário, logomarca ou marca d\'água.');
                    }
                    if (! is_array($item['regiao'] ?? null)) {
                        $validator->errors()->add("itens.{$indice}", 'Marque na foto onde está o item a remover.');
                    }

                    continue;
                }

                $correspondeASugestao = $sugestoes->contains(
                    fn ($sugestao) => ($sugestao['categoria'] ?? null) === ($item['categoria'] ?? null)
                        && ($sugestao['descricao'] ?? null) === ($item['descricao'] ?? null)
                );

                if (! $correspondeASugestao) {
                    $validator->errors()->add(
                        "itens.{$indice}",
                        'Item não corresponde a uma sugestão válida para esta foto.'
                    );
                }
            }

            if ($temManual && ! $this->boolean('foto_autorizada')) {
                $validator->errors()->add('foto_autorizada', 'Confirme que a foto é própria ou autorizada antes de remover logomarca, marca d\'água ou objeto.');
            }
        });
    }

    /**
     * Itens normalizados para o prompt e para a auditoria: sugestão como
     * veio; marcação manual com rótulo da categoria e região arredondada.
     *
     * @return array<int, array<string, mixed>>
     */
    public function itensNormalizados(): array
    {
        return collect($this->validated('itens'))
            ->map(function (array $item) {
                if (($item['origem'] ?? 'sugestao') !== 'manual') {
                    return ['categoria' => $item['categoria'], 'descricao' => (string) ($item['descricao'] ?? '')];
                }

                $rotulo = self::CATEGORIAS_MANUAIS[$item['categoria']];
                $descricao = trim((string) ($item['descricao'] ?? ''));

                return [
                    'categoria' => $item['categoria'],
                    'descricao' => $descricao !== '' ? "{$rotulo}: {$descricao}" : $rotulo,
                    'origem' => 'manual',
                    'regiao' => array_map(fn ($v) => round((float) $v, 4), array_intersect_key(
                        $item['regiao'],
                        array_flip(['x', 'y', 'largura', 'altura'])
                    )),
                ];
            })
            ->values()
            ->all();
    }
}
