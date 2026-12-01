<?php

namespace App\Services\Pdf;

/**
 * Tokenizador/leitor da sintaxe de objetos do PDF, usado tanto para os
 * objetos do arquivo quanto para os fluxos de conteúdo das páginas.
 *
 * Representação: números → int/float; nomes → "/Nome"; strings →
 * StringPdf; arrays → lista; dicionários → array associativo (chaves sem
 * a barra); referências "n g R" → ['__ref' => n]; true/false/null →
 * bool/null; operadores de conteúdo → OperadorPdf.
 */
class ParserObjetoPdf
{
    private const ESPACOS = " \t\r\n\f\0";

    private const DELIMITADORES = '()<>[]{}/%';

    private int $tamanho;

    public function __construct(private readonly string $dados, private int $pos)
    {
        $this->tamanho = strlen($dados);
    }

    public function posicao(): int
    {
        return $this->pos;
    }

    /** Lê um objeto completo (resolvendo "n g R" em referência). */
    public function ler(): mixed
    {
        $token = $this->proximoToken(true);

        return $token instanceof OperadorPdf ? null : $token;
    }

    /** Próximo token; em modo objeto, "n g R" vira referência. */
    public function proximoToken(bool $modoObjeto = false): mixed
    {
        $this->pularEspacos();
        if ($this->pos >= $this->tamanho) {
            return null;
        }

        $c = $this->dados[$this->pos];

        if ($c === '/') {
            return $this->lerNome();
        }
        if ($c === '(') {
            return $this->lerStringLiteral();
        }
        if ($c === '<') {
            if (($this->dados[$this->pos + 1] ?? '') === '<') {
                return $this->lerDicionario($modoObjeto);
            }

            return $this->lerStringHex();
        }
        if ($c === '[') {
            return $this->lerArray($modoObjeto);
        }
        if ($c === ']' || $c === '>' || $c === ')' || $c === '{' || $c === '}') {
            $this->pos++;

            return new OperadorPdf($c);
        }
        if (strpbrk($c, '+-.0123456789') !== false) {
            $numero = $this->lerNumero();
            if ($modoObjeto && is_int($numero)) {
                $volta = $this->pos;
                if (preg_match('/\G\s+(\d+)\s+R(?![A-Za-z])/', $this->dados, $m, 0, $this->pos) === 1) {
                    $this->pos += strlen($m[0]);

                    return ['__ref' => $numero];
                }
                $this->pos = $volta;
            }

            return $numero;
        }

        $palavra = $this->lerPalavra();

        return match ($palavra) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => new OperadorPdf($palavra),
        };
    }

    /** Pula o miolo binário de uma imagem embutida (BI … ID … EI). */
    public function pularImagemEmbutida(): void
    {
        $id = strpos($this->dados, 'ID', $this->pos);
        if ($id === false) {
            $this->pos = $this->tamanho;

            return;
        }
        if (preg_match('/\sEI(?=[\s]|$)/', $this->dados, $m, PREG_OFFSET_CAPTURE, $id + 3) === 1) {
            $this->pos = $m[0][1] + strlen($m[0][0]);
        } else {
            $this->pos = $this->tamanho;
        }
    }

    private function pularEspacos(): void
    {
        while ($this->pos < $this->tamanho) {
            $c = $this->dados[$this->pos];
            if (str_contains(self::ESPACOS, $c)) {
                $this->pos++;
            } elseif ($c === '%') {
                while ($this->pos < $this->tamanho && $this->dados[$this->pos] !== "\n" && $this->dados[$this->pos] !== "\r") {
                    $this->pos++;
                }
            } else {
                break;
            }
        }
    }

    private function lerPalavra(): string
    {
        $inicio = $this->pos;
        while ($this->pos < $this->tamanho) {
            $c = $this->dados[$this->pos];
            if (str_contains(self::ESPACOS, $c) || str_contains(self::DELIMITADORES, $c)) {
                break;
            }
            $this->pos++;
        }
        if ($this->pos === $inicio) {
            $this->pos++;
        }

        return substr($this->dados, $inicio, $this->pos - $inicio);
    }

    private function lerNome(): string
    {
        $this->pos++;
        $nome = $this->lerPalavraNome();

        return '/'.preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn ($m) => chr(hexdec($m[1])), $nome);
    }

    private function lerPalavraNome(): string
    {
        $inicio = $this->pos;
        while ($this->pos < $this->tamanho) {
            $c = $this->dados[$this->pos];
            if (str_contains(self::ESPACOS, $c) || str_contains(self::DELIMITADORES, $c)) {
                break;
            }
            $this->pos++;
        }

        return substr($this->dados, $inicio, $this->pos - $inicio);
    }

    private function lerNumero(): int|float
    {
        preg_match('/\G[+-]?(?:\d+\.?\d*|\.\d+)/', $this->dados, $m, 0, $this->pos);
        $texto = $m[0] ?? $this->dados[$this->pos];
        $this->pos += max(1, strlen($texto));

        return str_contains($texto, '.') ? (float) $texto : (int) $texto;
    }

    private function lerStringLiteral(): StringPdf
    {
        $this->pos++;
        $nivel = 1;
        $saida = '';
        while ($this->pos < $this->tamanho) {
            $c = $this->dados[$this->pos++];
            if ($c === '\\') {
                $p = $this->dados[$this->pos++] ?? '';
                switch ($p) {
                    case 'n': $saida .= "\n";
                        break;
                    case 'r': $saida .= "\r";
                        break;
                    case 't': $saida .= "\t";
                        break;
                    case 'b': $saida .= "\x08";
                        break;
                    case 'f': $saida .= "\f";
                        break;
                    case "\r":
                        if (($this->dados[$this->pos] ?? '') === "\n") {
                            $this->pos++;
                        }
                        break;
                    case "\n":
                        break;
                    default:
                        if ($p !== '' && ctype_digit($p) && $p < '8') {
                            $octal = $p;
                            while (strlen($octal) < 3 && ($this->dados[$this->pos] ?? '') !== '' && strpbrk($this->dados[$this->pos], '01234567') !== false) {
                                $octal .= $this->dados[$this->pos++];
                            }
                            $saida .= chr(octdec($octal) & 0xFF);
                        } else {
                            $saida .= $p;
                        }
                }

                continue;
            }
            if ($c === '(') {
                $nivel++;
            } elseif ($c === ')') {
                if (--$nivel === 0) {
                    break;
                }
            }
            $saida .= $c;
        }

        return new StringPdf($saida);
    }

    private function lerStringHex(): StringPdf
    {
        $this->pos++;
        $fim = strpos($this->dados, '>', $this->pos);
        $fim = $fim === false ? $this->tamanho : $fim;
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($this->dados, $this->pos, $fim - $this->pos)) ?? '';
        $this->pos = $fim + 1;
        if (strlen($hex) % 2 === 1) {
            $hex .= '0';
        }

        return new StringPdf((string) hex2bin($hex));
    }

    /** @return array<int, mixed> */
    private function lerArray(bool $modoObjeto): array
    {
        $this->pos++;
        $itens = [];
        while (true) {
            $this->pularEspacos();
            if ($this->pos >= $this->tamanho) {
                break;
            }
            if ($this->dados[$this->pos] === ']') {
                $this->pos++;
                break;
            }
            $token = $this->proximoToken($modoObjeto);
            if ($token instanceof OperadorPdf) {
                continue;
            }
            $itens[] = $token;
        }

        return $itens;
    }

    /** @return array<string, mixed> */
    private function lerDicionario(bool $modoObjeto): array
    {
        $this->pos += 2;
        $dict = [];
        while (true) {
            $this->pularEspacos();
            if ($this->pos >= $this->tamanho) {
                break;
            }
            if (substr($this->dados, $this->pos, 2) === '>>') {
                $this->pos += 2;
                break;
            }
            $chave = $this->proximoToken($modoObjeto);
            if (! is_string($chave) || ! str_starts_with($chave, '/')) {
                continue;
            }
            $this->pularEspacos();
            if (substr($this->dados, $this->pos, 2) === '>>') {
                $dict[substr($chave, 1)] = null;

                continue;
            }
            $valor = $this->proximoToken($modoObjeto);
            $dict[substr($chave, 1)] = $valor instanceof OperadorPdf ? null : $valor;
        }

        return $dict;
    }
}
