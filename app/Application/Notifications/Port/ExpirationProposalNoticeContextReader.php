<?php

declare(strict_types=1);

namespace App\Application\Notifications\Port;

/**
 * Lee todo lo necesario para armar el aviso al responsable de una propuesta
 * de regularización recién creada: datos de la propuesta y de la empresa, y
 * los usuarios con rol «Responsable de mantenimiento» de esa empresa.
 */
interface ExpirationProposalNoticeContextReader
{
    /**
     * @return array{
     *     companyId:int,
     *     companyName:string,
     *     whatsappEnabled:bool,
     *     whatsappInstanceId:?string,
     *     regularizationId:int,
     *     equipmentId:?int,
     *     equipmentLabel:string,
     *     expirationType:string,
     *     currentExpiresAt:?string,
     *     proposedExpiresAt:string,
     *     driverName:string,
     *     extraction:array<string,mixed>,
     *     recipients:list<array{userId:int,name:string,phone:?string}>
     * }|null null si la regularización no existe
     */
    public function contextForRegularization(int $regularizationId): ?array;
}
