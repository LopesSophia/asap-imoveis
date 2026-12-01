<?php

namespace App\Services\RelevanciaCondominio;

use App\Support\ChaveGoogleMaps;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Google Places (Text Search): identidade pelo endereço, nota média e
 * quantidade de avaliações públicas. Só vira evidência o lugar cujo nome
 * corresponde ao do cadastro E cujo endereço confere.
 */
class GooglePlacesCondominioProvider implements ProvedorRelevanciaCondominio
{
    private const ENDPOINT = 'https://places.googleapis.com/v1/places:searchText';

    private const FIELD_MASK = 'places.displayName,places.formattedAddress,places.rating,places.userRatingCount,places.googleMapsUri';

    public function nome(): string
    {
        return 'google_places';
    }

    public function disponivel(): bool
    {
        return (bool) config('condominio_relevancia.provedores.google_places.habilitado')
            && ! empty(config('services.google_maps.key'));
    }

    public function pesquisar(ConsultaCondominio $consulta): ResultadoProvedor
    {
        if (! $this->disponivel()) {
            return ResultadoProvedor::naoExecutado($this->nome(), 'GOOGLE_MAPS_API_KEY não configurada ou provedor desabilitado.');
        }

        try {
            $resposta = Http::timeout((int) config('condominio_relevancia.provedores.google_places.timeout', 20))
                ->withHeaders([
                    'X-Goog-Api-Key' => config('services.google_maps.key'),
                    'X-Goog-FieldMask' => self::FIELD_MASK,
                ])
                ->post(self::ENDPOINT, [
                    'textQuery' => $consulta->textoDeBusca(),
                    'languageCode' => 'pt-BR',
                    'regionCode' => 'BR',
                    'maxResultCount' => 5,
                ]);
        } catch (Throwable $e) {
            Log::warning('GooglePlacesCondominioProvider: falha de conexão.', ChaveGoogleMaps::contexto($e));

            return ResultadoProvedor::naoExecutado($this->nome(), 'Falha de conexão com o Google Places.');
        }

        if ($resposta->failed()) {
            return ResultadoProvedor::naoExecutado($this->nome(), 'Google Places respondeu HTTP '.$resposta->status().'.');
        }

        $evidencias = [];
        $descartadas = 0;
        foreach ((array) $resposta->json('places', []) as $lugar) {
            $nome = (string) ($lugar['displayName']['text'] ?? '');
            $endereco = (string) ($lugar['formattedAddress'] ?? '');
            if (! $consulta->nomeCorresponde($nome) || ! $consulta->enderecoConfere($endereco)) {
                $descartadas++;

                continue;
            }
            $url = (string) ($lugar['googleMapsUri'] ?? '');
            $evidencias[] = [
                'url' => $url,
                'dominio' => $url !== '' ? ResultadoProvedor::dominioDe($url) : 'google.com',
                'tipo' => 'avaliacoes',
                'descricao' => trim($nome.' — '.$endereco),
                'endereco_confere' => true,
                'avaliacoes' => isset($lugar['userRatingCount']) ? (int) $lugar['userRatingCount'] : null,
                'nota' => isset($lugar['rating']) ? (float) $lugar['rating'] : null,
                'volume_buscas' => null,
            ];
        }

        return new ResultadoProvedor($this->nome(), true, $evidencias, null, $descartadas);
    }
}
