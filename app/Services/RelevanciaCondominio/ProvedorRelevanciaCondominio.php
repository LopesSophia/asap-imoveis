<?php

namespace App\Services\RelevanciaCondominio;

/**
 * Fonte de evidências sobre um edifício/condomínio. A REGRA de relevância
 * fica em RelevanciaCondominioService — um provedor só coleta evidências
 * verificáveis e nunca decide sozinho.
 */
interface ProvedorRelevanciaCondominio
{
    public function nome(): string;

    /** Chave/configuração presente e provedor habilitado. */
    public function disponivel(): bool;

    public function pesquisar(ConsultaCondominio $consulta): ResultadoProvedor;
}
