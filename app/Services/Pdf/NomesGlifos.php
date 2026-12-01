<?php

namespace App\Services\Pdf;

/**
 * Nomes de glifos usados em /Differences de fontes simples. Cobre o
 * português (acentos, cedilha) e a pontuação comum; "uniXXXX" e
 * "uXXXX" são decodificados diretamente.
 */
final class NomesGlifos
{
    private const MAPA = [
        'space' => ' ', 'exclam' => '!', 'quotedbl' => '"', 'numbersign' => '#', 'dollar' => '$', 'percent' => '%',
        'ampersand' => '&', 'quotesingle' => "'", 'quoteright' => '’', 'quoteleft' => '‘', 'parenleft' => '(', 'parenright' => ')',
        'asterisk' => '*', 'plus' => '+', 'comma' => ',', 'hyphen' => '-', 'minus' => '-', 'period' => '.', 'slash' => '/',
        'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7',
        'eight' => '8', 'nine' => '9', 'colon' => ':', 'semicolon' => ';', 'less' => '<', 'equal' => '=', 'greater' => '>',
        'question' => '?', 'at' => '@', 'bracketleft' => '[', 'backslash' => '\\', 'bracketright' => ']', 'underscore' => '_',
        'braceleft' => '{', 'bar' => '|', 'braceright' => '}', 'endash' => '–', 'emdash' => '—', 'bullet' => '•',
        'quotedblleft' => '“', 'quotedblright' => '”', 'ellipsis' => '…', 'degree' => '°', 'ordmasculine' => 'º',
        'ordfeminine' => 'ª', 'twosuperior' => '²', 'threesuperior' => '³', 'nbspace' => ' ', 'section' => '§',
        'Aacute' => 'Á', 'Agrave' => 'À', 'Acircumflex' => 'Â', 'Atilde' => 'Ã', 'Adieresis' => 'Ä', 'Ccedilla' => 'Ç',
        'Eacute' => 'É', 'Egrave' => 'È', 'Ecircumflex' => 'Ê', 'Iacute' => 'Í', 'Ocircumflex' => 'Ô', 'Oacute' => 'Ó',
        'Otilde' => 'Õ', 'Uacute' => 'Ú', 'Udieresis' => 'Ü', 'aacute' => 'á', 'agrave' => 'à', 'acircumflex' => 'â',
        'atilde' => 'ã', 'adieresis' => 'ä', 'ccedilla' => 'ç', 'eacute' => 'é', 'egrave' => 'è', 'ecircumflex' => 'ê',
        'iacute' => 'í', 'ocircumflex' => 'ô', 'oacute' => 'ó', 'otilde' => 'õ', 'uacute' => 'ú', 'udieresis' => 'ü',
    ];

    public static function paraUnicode(string $nome): ?string
    {
        if (isset(self::MAPA[$nome])) {
            return self::MAPA[$nome];
        }
        if (strlen($nome) === 1 && ctype_alpha($nome)) {
            return $nome;
        }
        if (preg_match('/^uni([0-9A-Fa-f]{4})$/', $nome, $m) === 1 || preg_match('/^u([0-9A-Fa-f]{4,6})$/', $nome, $m) === 1) {
            return mb_chr((int) hexdec($m[1]), 'UTF-8') ?: null;
        }

        return null;
    }
}
