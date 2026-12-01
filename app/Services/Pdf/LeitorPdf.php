<?php

namespace App\Services\Pdf;

/**
 * Ponto único de leitura de PDF da importação de fichas: smalot/pdfparser
 * é o leitor PRINCIPAL; o leitor interno (LeitorTextoPdf, PHP puro) só
 * entra quando a biblioteca falha ou não encontra texto num PDF que tem
 * texto. Os dois entregam o mesmo formato (linhas → células com x).
 * Nenhum dos dois usa rede, IA, OCR ou programa externo.
 */
class LeitorPdf
{
    public function __construct(
        private readonly LeitorPdfSmalot $principal,
        private readonly LeitorTextoPdf $reserva,
    ) {}

    /**
     * @return array<int, array<int, array{x: float, texto: string}>>
     *
     * @throws LeituraPdfException
     */
    public function linhas(string $conteudo): array
    {
        try {
            $linhas = $this->principal->linhas($conteudo);
            if ($linhas !== []) {
                return $linhas;
            }
        } catch (LeituraPdfException) {
            // segue para o leitor interno
        }

        return $this->reserva->linhas($conteudo);
    }
}
