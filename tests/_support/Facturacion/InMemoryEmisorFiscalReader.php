<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\EmisorFiscal;
use App\Application\Facturacion\Port\EmisorFiscalReader;

final class InMemoryEmisorFiscalReader implements EmisorFiscalReader
{
    /** @var array<int, EmisorFiscal> */
    private array $emisores = [];

    public function registrar(int $companyId, EmisorFiscal $emisor): void
    {
        $this->emisores[$companyId] = $emisor;
    }

    public function find(int $companyId): ?EmisorFiscal
    {
        return $this->emisores[$companyId] ?? null;
    }
}
