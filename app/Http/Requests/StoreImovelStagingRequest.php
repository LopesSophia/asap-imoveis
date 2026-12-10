<?php

namespace App\Http\Requests;

use App\Support\RegraFotosImovel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreImovelStagingRequest extends FormRequest
{
    public const NOME_EDIFICIO_MAXIMO = 120;

    /** Começa por letra ou número; letras, números, espaço e pontuação de nome próprio. */
    public const PADRAO_NOME_EDIFICIO = "/^[\p{L}\p{N}][\p{L}\p{N}\s.,'’&\/()ºª°-]*$/u";

    /** Valor monetário, URL, e-mail ou só números/pontuação não são nome de condomínio. */
    public const PADRAO_NOME_EDIFICIO_PROIBIDO = '/R\$|https?:|www\.|@|^[\d\s.,\/-]+$/iu';

    /**
     * Normaliza espaços do nome do edifício/condomínio antes de validar
     * (texto vazio vira null).
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('nome_edificio') && is_string($this->input('nome_edificio'))) {
            $nome = trim((string) preg_replace('/\s+/u', ' ', $this->input('nome_edificio')));
            $this->merge(['nome_edificio' => $nome === '' ? null : $nome]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'nome_edificio.min' => 'O nome do edifício/condomínio deve ter pelo menos 2 caracteres.',
            'nome_edificio.max' => 'O nome do edifício/condomínio deve ter no máximo '.self::NOME_EDIFICIO_MAXIMO.' caracteres.',
            'nome_edificio.regex' => 'O nome do edifício/condomínio contém caracteres inválidos.',
            'nome_edificio.not_regex' => 'Informe o nome do edifício/condomínio (não o valor da taxa, link ou e-mail).',
        ];
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // corretor_id NÃO vem do cliente: o servidor usa o corretor da sessão
            // (store) e nunca troca o dono de um rascunho (update). Um corretor_id
            // enviado por página antiga é simplesmente ignorado.

            'tipo_imovel' => ['required', 'in:apartamento,casa,terreno,comercial,cobertura'],
            // Refina o tipo (e o mínimo de fotos): sobrado, studio, kitnet,
            // sala/salão comercial, galpão. Precisa combinar com o tipo.
            'subtipo_imovel' => [
                'nullable', 'in:'.implode(',', RegraFotosImovel::todosSubtipos()),
                function (string $atributo, mixed $valor, \Closure $falhar): void {
                    if (! RegraFotosImovel::subtipoCombinaComTipo($this->input('tipo_imovel'), $valor)) {
                        $falhar('O subtipo não combina com o tipo de imóvel escolhido.');
                    }
                },
            ],
            'negociacao' => ['nullable', 'in:venda,locacao,venda_e_locacao'],
            'utilizacao' => ['nullable', 'in:residencial,comercial'],

            'bairro' => ['nullable', 'string'],
            'logradouro' => ['nullable', 'string'],
            'numero' => ['nullable', 'string'],
            'sem_numero' => ['nullable', 'boolean'],
            'cidade' => ['nullable', 'string'],
            'cep' => ['nullable', 'string'],
            'estado' => ['nullable', 'string', 'size:2'],
            'complemento' => ['nullable', 'string'],
            // Texto original do campo "Endereço completo do imóvel" (conferência).
            'endereco_informado' => ['nullable', 'string', 'max:500'],
            'metragem' => ['nullable', 'numeric'],
            'area_total' => ['nullable', 'numeric'],

            'quartos' => ['nullable', 'integer', 'min:0'],
            'suites' => ['nullable', 'integer', 'min:0'],
            'banheiros' => ['nullable', 'integer', 'min:0'],
            'salas' => ['nullable', 'integer', 'min:0'],
            'vagas' => ['nullable', 'integer', 'min:0'],
            'vagas_cobertura' => ['nullable', 'in:coberta,descoberta,mista'],

            'valor' => ['nullable', 'numeric'],
            'valor_locacao' => ['nullable', 'numeric', 'min:0'],
            'condominio' => ['nullable', 'numeric'],
            'iptu' => ['nullable', 'numeric'],
            'iptu_isento' => ['boolean'],

            'andar' => ['nullable', 'integer'],
            'ano_construcao' => ['nullable', 'integer'],

            'em_condominio' => ['nullable', 'boolean'],
            'reformado' => ['nullable', 'boolean'],
            'estado_conservacao' => ['nullable', 'in:novo,reformado,usado,a_reformar'],
            // Condição canônica (Mobiliado / Semimobiliado / Sem mobília);
            // "mobiliado" (booleano) só é aceito de clientes antigos.
            'condicao_mobilia' => ['nullable', 'in:mobiliado,semimobiliado,sem_mobilia'],
            'mobiliado' => ['nullable', 'boolean'],
            // Edifício/Condomínio: nome próprio digitado ou confirmado pelo
            // corretor — nunca valor monetário (taxa fica em "condominio").
            'nome_edificio' => [
                'nullable', 'string', 'min:2', 'max:'.self::NOME_EDIFICIO_MAXIMO,
                'regex:'.self::PADRAO_NOME_EDIFICIO,
                'not_regex:'.self::PADRAO_NOME_EDIFICIO_PROIBIDO,
            ],

            'data_confirmacao_proprietario' => ['nullable', 'date'],
            'condominio_situacao' => ['nullable', 'in:valor_informado,isento,sob_consulta'],
            'iptu_situacao' => ['nullable', 'in:valor_informado,isento,sob_consulta'],
            'iptu_periodicidade' => ['nullable', 'in:mensal,anual'],
            'outros_encargos' => ['nullable', 'string'],
            'disponibilidade_visita' => ['nullable', 'string'],
            'previsao_entrega' => ['nullable', 'string'],

            'chaves' => ['nullable', 'string'],

            'diferenciais' => ['nullable', 'array'],
            'diferenciais.*' => ['in:armario_embutido,cozinha_mobiliada,portaria,lavabo,churrasqueira,garagem,quintal,dependencia_empregados,servicos,cozinha_americana,piscina'],

            'titulo_site' => ['nullable', 'string'],
            'descricao_gerada' => ['nullable', 'string'],
            'observacoes_corretor' => ['nullable', 'string'],
        ];
    }

    /**
     * @param  Validator  $validator
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->boolean('iptu_isento') && $this->filled('iptu')) {
                $validator->errors()->add(
                    'iptu',
                    'Não é possível informar um valor de IPTU quando o imóvel está marcado como isento.'
                );
            }
        });
    }
}
