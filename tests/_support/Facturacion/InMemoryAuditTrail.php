<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Audit\AuditEntry;
use App\Application\Audit\Port\AuditTrail;
use RuntimeException;

final class InMemoryAuditTrail implements AuditTrail
{
    /** @var list<AuditEntry> */
    public array $entries = [];

    public bool $falla = false;

    public function record(AuditEntry $entry): void
    {
        if ($this->falla) {
            throw new RuntimeException('No se pudo registrar la auditoría.');
        }

        $this->entries[] = $entry;
    }
}
