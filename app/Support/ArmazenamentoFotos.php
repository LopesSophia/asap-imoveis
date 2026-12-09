<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Onde ficam os arquivos de foto (originais e edições).
 *
 *  - Disco PRIVADO ("local", storage/app/private): todo arquivo novo. Não é
 *    servido pelo servidor web; só sai pelas rotas autenticadas
 *    (corretor dono do rascunho ou admin) ou pela rota pública de anúncio
 *    publicado.
 *  - Disco PÚBLICO ("public", /storage/...): só arquivos legados. O comando
 *    asap:fotos:proteger-rascunhos move para o privado os de rascunhos não
 *    publicados; os de anúncios publicados continuam onde estão, com os
 *    mesmos links /storage.
 *
 * O caminho relativo (coluna "caminho"/"caminho_arquivo_editado") é o mesmo
 * nos dois discos; a leitura procura primeiro no privado.
 */
class ArmazenamentoFotos
{
    public const DISCO_PRIVADO = 'local';

    public const DISCO_PUBLICO = 'public';

    public static function salvarUpload(UploadedFile $arquivo, string $diretorio): string|false
    {
        // Nome explícito: store() adivinha a extensão via fileinfo (ausente no
        // PHP do app real). A extensão já foi validada (jpg/jpeg/png).
        $extensao = strtolower($arquivo->getClientOriginalExtension()) ?: 'jpg';

        return $arquivo->storeAs($diretorio, Str::random(40).'.'.$extensao, self::DISCO_PRIVADO);
    }

    /** Conteúdo é JPEG ou PNG de verdade (pelos primeiros bytes)? */
    public static function ehJpgOuPng(string $absoluto): bool
    {
        return $absoluto !== '' && in_array(self::contentType('', $absoluto), ['image/jpeg', 'image/png'], true);
    }

    public static function gravar(string $caminho, string $conteudo): bool
    {
        return self::privado()->put($caminho, $conteudo);
    }

    public static function existe(string $caminho): bool
    {
        return self::discoDe($caminho) !== null;
    }

    public static function ler(string $caminho): ?string
    {
        return self::discoDe($caminho)?->get($caminho);
    }

    /** Caminho absoluto no servidor (null se o arquivo não existe em nenhum disco). */
    public static function caminhoAbsoluto(string $caminho): ?string
    {
        return self::discoDe($caminho)?->path($caminho);
    }

    /** Raiz absoluta do disco onde o arquivo está (para checagens de path traversal). */
    public static function raizDe(string $caminho): ?string
    {
        return self::discoDe($caminho)?->path('');
    }

    public static function apagar(string $caminho): void
    {
        self::privado()->delete($caminho);
        self::publico()->delete($caminho);
    }

    /** Arquivos (caminhos relativos) de um diretório do disco privado. */
    public static function listarPrivados(string $diretorio): array
    {
        return self::privado()->files($diretorio);
    }

    /** O arquivo ainda está no disco público (link /storage legado ativo)? */
    public static function estaNoPublico(string $caminho): bool
    {
        return ! self::privado()->exists($caminho) && self::publico()->exists($caminho);
    }

    public static function moverParaPrivado(string $caminho): bool
    {
        if (! self::publico()->exists($caminho)) {
            return false;
        }

        if (! self::privado()->exists($caminho)) {
            $origem = self::publico()->readStream($caminho);
            $ok = self::privado()->writeStream($caminho, $origem);
            if (is_resource($origem)) {
                fclose($origem);
            }
            if (! $ok || self::privado()->size($caminho) !== self::publico()->size($caminho)) {
                return false;
            }
        }

        return self::publico()->delete($caminho);
    }

    public static function contentType(string $caminho, ?string $absoluto = null): string
    {
        // Sem depender da extensão fileinfo (ausente no PHP do app real):
        // pela extensão e, sem ela, pelos primeiros bytes do arquivo.
        $porExtensao = self::contentTypePorExtensao($caminho);

        if ($porExtensao !== 'application/octet-stream' || $absoluto === null) {
            return $porExtensao;
        }

        $inicio = (string) @file_get_contents($absoluto, false, null, 0, 12);

        return match (true) {
            str_starts_with($inicio, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($inicio, "\x89PNG") => 'image/png',
            str_starts_with($inicio, 'RIFF') && substr($inicio, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($inicio, 'GIF8') => 'image/gif',
            default => 'application/octet-stream',
        };
    }

    private static function contentTypePorExtensao(string $caminho): string
    {
        return match (strtolower(pathinfo($caminho, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            'avif' => 'image/avif',
            default => 'application/octet-stream',
        };
    }

    private static function discoDe(string $caminho): ?Filesystem
    {
        if ($caminho === '' || str_contains($caminho, '..')) {
            return null;
        }

        foreach ([self::privado(), self::publico()] as $disco) {
            if ($disco->exists($caminho)) {
                return $disco;
            }
        }

        return null;
    }

    private static function privado(): Filesystem
    {
        return Storage::disk(self::DISCO_PRIVADO);
    }

    private static function publico(): Filesystem
    {
        return Storage::disk(self::DISCO_PUBLICO);
    }
}
