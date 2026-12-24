<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use InvalidArgumentException;

/**
 * Datos mínimos para presentar un evento en el resumen diario del encargado.
 * El sujeto identifica la entidad (equipo, empleado u OT), la categoría el
 * tipo de vencimiento o servicio y el detalle un texto corto ya redactado por
 * la fuente de eventos. La urgencia sólo ordena dentro del mismo grupo.
 */
final readonly class NotificationBrief
{
    public function __construct(
        private string $subject,
        private ?string $category,
        private string $detail,
        private int $urgency = 0,
    ) {
        if (trim($subject) === '') {
            throw new InvalidArgumentException('El asunto del aviso es obligatorio.');
        }
    }

    public function subject(): string { return $this->subject; }
    public function category(): ?string { return $this->category; }
    public function detail(): string { return $this->detail; }
    public function urgency(): int { return $this->urgency; }
}
