<?php

declare(strict_types=1);

namespace App\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use App\Domain\Neumaticos\Neumatic;
use App\Domain\Neumaticos\NeumaticPerformance;
use DateTimeImmutable;
use DomainException;

/**
 * Extracción de un neumático colocado y su lectura del equipo.
 *
 * La extracción y la lectura no se separan: sin la lectura no hay rendimiento
 * ni se puede sostener la última medición del equipo. Lo comparten la
 * extracción normal y el envío a gomería, que además cambia el estado y abre
 * la orden.
 */
final class NeumaticDetachment
{
    public function __construct(private readonly NeumaticReadingRecorder $readings)
    {
    }

    /**
     * @param string $reference Plantilla con el número del neumático y la posición.
     */
    public function detach(
        Neumatic $neumatic,
        ActorContext $actor,
        int $kilometers,
        DateTimeImmutable $at,
        string $reference,
    ): NeumaticPerformance {
        $mounting = $neumatic->currentMounting()
            ?? throw new DomainException('El neumático no está colocado en ningún equipo.');

        $performance = $neumatic->remove($at, $kilometers);
        $this->readings->record(
            $actor,
            $mounting->equipmentId,
            $at,
            $kilometers,
            mb_substr(sprintf($reference, $neumatic->number()->value, $mounting->position->label()), 0, 100),
        );

        return $performance;
    }
}
