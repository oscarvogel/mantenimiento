<?php

declare(strict_types=1);

namespace App\Application\Expirations\Port;

use DateTimeImmutable;

/**
 * Lector compartido de los vencimientos que se le avisan a un chofer.
 *
 * Es la única definición de la selección del digest diario de WhatsApp:
 * equipos asignados al chofer como CHOFER vigente en la fecha consultada y
 * elegibles, con vencimientos activos (por hitos de aviso o ya vencidos) y
 * sin una regularización PENDIENTE en curso. La usan la cola de WhatsApp
 * y la página pública del enlace efímero; no se duplica la SQL.
 */
interface DriverExpirationDigestReader
{
    /**
     * @return list<array{expiration_id:int,equipment_id:int,equipment:string,plate:string,type_id:int,type:string,expires_at:DateTimeImmutable,days:int,warning_days:int,branch_id:?int}>
     */
    public function itemsForDriver(int $companyId, int $employeeId, DateTimeImmutable $date): array;

    /**
     * ¿El chofer sigue asignado y elegible para ese equipo en la fecha? La
     * página pública lo revalida al abrir y al enviar, porque la asignación
     * puede cambiar entre el mensaje de WhatsApp y la subida de la foto.
     */
    public function driverIsAssignedToEquipment(int $companyId, int $employeeId, int $equipmentId, DateTimeImmutable $date): bool;
}
