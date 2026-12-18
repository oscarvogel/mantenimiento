<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Confirmation;

use DomainException;

final class ConfirmationError extends DomainException
{
    public static function unavailable(): self
    {
        return new self('No se encontró la propuesta o su conversación.', 404);
    }

    public static function denied(): self
    {
        return new self('No tenés autorización para esta operación.', 403);
    }

    public static function stale(): self
    {
        return new self('La propuesta ya no está vigente. Solicitá una nueva vista previa.', 409);
    }

    public static function invalid(): self
    {
        return new self('Los datos de la propuesta no son válidos.', 422);
    }
}
