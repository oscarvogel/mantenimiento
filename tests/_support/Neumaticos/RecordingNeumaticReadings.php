<?php

declare(strict_types=1);

namespace Tests\Support\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use DateTimeImmutable;

final class RecordingNeumaticReadings implements NeumaticReadingRecorder
{
    /** @var list<array{equipment: int, at: string, km: int, reference: string}> */
    public array $readings = [];

    public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        $this->readings[] = [
            'equipment' => $equipmentId,
            'at' => $at->format('Y-m-d H:i:s'),
            'km' => $kilometers,
            'reference' => $reference,
        ];
    }
}
