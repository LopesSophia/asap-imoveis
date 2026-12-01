<?php

namespace App\Http\Requests;

use App\Support\ArmazenamentoFotos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreImovelStagingFotoRequest extends FormRequest
{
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
            'fotos' => ['required', 'array', 'min:1'],
            // Sem "image"/"mimes": dependem da extensão fileinfo, ausente no PHP
            // do app real (500). Extensão declarada + assinatura do conteúdo.
            'fotos.*' => [
                'file',
                'extensions:jpg,jpeg,png',
                'max:10240',
                function (string $atributo, mixed $arquivo, \Closure $falhar): void {
                    if (! $arquivo instanceof UploadedFile || ! ArmazenamentoFotos::ehJpgOuPng((string) $arquivo->getRealPath())) {
                        $falhar('A foto precisa ser uma imagem JPG ou PNG.');
                    }
                },
            ],
        ];
    }
}
