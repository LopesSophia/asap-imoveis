<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ImportarFichaTecnicaRequest extends FormRequest
{
    /** Limite do arquivo, em KB (fichas técnicas têm poucas páginas). */
    public const TAMANHO_MAXIMO_KB = 10240;

    public const MENSAGEM_NAO_PDF = 'Envie a ficha técnica em formato PDF.';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Sem "mimes"/"mimetypes": essas regras adivinham o tipo pelo conteúdo
     * com a extensão php_fileinfo, que não está carregada em todo PHP do
     * Laragon (sem ela a validação lança erro 500 antes de ler o PDF).
     * Aqui vale a extensão do nome do arquivo; a assinatura "%PDF-" do
     * conteúdo é conferida no controller — as duas juntas, sem fileinfo.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ficha' => ['required', 'file', 'extensions:pdf', 'max:'.self::TAMANHO_MAXIMO_KB],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ficha.required' => 'Selecione a ficha técnica em PDF.',
            'ficha.file' => self::MENSAGEM_NAO_PDF,
            'ficha.uploaded' => self::MENSAGEM_NAO_PDF,
            'ficha.extensions' => self::MENSAGEM_NAO_PDF,
            'ficha.max' => 'A ficha técnica deve ter no máximo 10 MB.',
        ];
    }
}
