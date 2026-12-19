<?php

declare(strict_types=1);

namespace App\Application\Expirations\Port;

use DateTimeImmutable;

/**
 * Enlaces públicos efímeros (72 h) que el chofer recibe por WhatsApp para
 * subir la foto del comprobante de un vencimiento, sin iniciar sesión.
 * El token plano solo viaja en el mensaje; en persistencia queda el hash.
 */
interface ExpirationPublicLinkRepository
{
    public function available(): bool;

    /**
     * Emite el enlace para una entrega del digest. Si ya hay uno vigente para
     * la misma clave de entrega, lo reutiliza y devuelve el mismo token.
     */
    public function issueOrReuse(int $companyId, int $employeeId, string $deliveryKey, DateTimeImmutable $expiresAt, string $now): string;

    /**
     * Busca un enlace por el hash SHA-256 del token, sin filtrar estado: el
     * llamador distingue inexistente (404) de expirado/revocado/usado (410).
     *
     * @return array{id:int,empresa_id:int,empleado_id:int,clave_entrega:string,token_hash:string,expira_at:string,revocado_at:?string,usado_at:?string}|null
     */
    public function resolveByHash(string $tokenHash): ?array;

    public function revoke(int $linkId, string $now): void;

    public function markUsed(int $linkId, string $now): void;
}
