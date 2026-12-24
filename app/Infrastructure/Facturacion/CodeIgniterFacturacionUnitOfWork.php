<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\FacturacionUnitOfWork;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Throwable;

final class CodeIgniterFacturacionUnitOfWork implements FacturacionUnitOfWork
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function transactional(callable $operation): mixed
    {
        if ($this->database->transDepth === 0) {
            $this->database->resetTransStatus();
        }

        $this->database->transBegin();

        try {
            $result = $operation();

            if (! $this->database->transStatus()) {
                throw new RuntimeException('La transacción de facturación no pudo completarse.');
            }

            $this->database->transCommit();

            return $result;
        } catch (Throwable $exception) {
            $this->database->transRollback();

            throw $exception;
        }
    }
}
