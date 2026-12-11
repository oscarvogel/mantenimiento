<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;

/**
 * Autocomplete de clientes para la emisión.
 *
 * Con menos de dos caracteres no se consulta: evita listar todo el padrón y
 * mantiene el endpoint barato. Devuelve como máximo 20 clientes de la empresa
 * del actor e indica si tienen los datos fiscales mínimos para facturar.
 */
final class BuscarClientesFacturacion
{
    private const MINIMO = 2;
    private const MAXIMO = 20;

    public function __construct(private readonly ComprobanteReadModel $readModel)
    {
    }

    /** @return list<array<string,mixed>> */
    public function execute(ActorContext $actor, ?string $term): array
    {
        $companyId = FacturacionAccess::emit($actor);
        $term = trim((string) $term);

        if (mb_strlen($term) < self::MINIMO) {
            return [];
        }

        return $this->readModel->searchClientes($companyId, mb_substr($term, 0, 120), self::MAXIMO);
    }
}
