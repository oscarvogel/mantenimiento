<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Port;

use App\Application\Identity\ActorContext;

interface EntityLookup
{
    /** @return list<array{id:int,label:string,exact:bool}> Candidatos visibles en el alcance del actor. */
    public function search(ActorContext $actor, string $type, string $query, int $limit): array;
}
