<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\ClienteFiscal;
use App\Application\Facturacion\Port\ClienteFiscalReader;

final class InMemoryClienteFiscalReader implements ClienteFiscalReader
{
    /** @var array<string, ClienteFiscal> */
    private array $clientes = [];

    public function registrar(int $companyId, ClienteFiscal $cliente): void
    {
        $this->clientes[$companyId . ':' . $cliente->id] = $cliente;
    }

    public function find(int $companyId, int $clienteId): ?ClienteFiscal
    {
        return $this->clientes[$companyId . ':' . $clienteId] ?? null;
    }
}
