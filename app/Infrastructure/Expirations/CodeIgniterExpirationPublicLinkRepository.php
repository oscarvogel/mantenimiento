<?php

declare(strict_types=1);

namespace App\Infrastructure\Expirations;

use App\Application\Expirations\Port\ExpirationPublicLinkRepository;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

/**
 * Enlaces públicos de vencimientos (`vencimiento_enlaces_publicos`). Solo se
 * persiste el hash SHA-256 del token; la versión cifrada permite reutilizar
 * el enlace vigente de la misma entrega sin guardar el token en claro.
 */
final class CodeIgniterExpirationPublicLinkRepository implements ExpirationPublicLinkRepository
{
    private ?bool $available = null;

    /** @var callable(string): ?string */
    private $encryptor;

    /** @var callable(?string): ?string */
    private $decryptor;

    public function __construct(
        private readonly BaseConnection $database,
        ?callable $encryptor = null,
        ?callable $decryptor = null,
    ) {
        $this->encryptor = $encryptor ?? static function (string $plain): ?string {
            try {
                return base64_encode(service('encrypter')->encrypt($plain));
            } catch (Throwable) {
                return null;
            }
        };
        $this->decryptor = $decryptor ?? static function (?string $stored): ?string {
            if ($stored === null || trim($stored) === '') {
                return null;
            }
            try {
                $decoded = base64_decode($stored, true);

                return $decoded === false ? null : service('encrypter')->decrypt($decoded);
            } catch (Throwable) {
                return null;
            }
        };
    }

    public function available(): bool
    {
        return $this->available ??= $this->database->tableExists('vencimiento_enlaces_publicos');
    }

    public function issueOrReuse(int $companyId, int $employeeId, string $deliveryKey, DateTimeImmutable $expiresAt, string $now): string
    {
        if (! $this->available()) {
            throw new RuntimeException('La tabla de enlaces públicos de vencimientos no existe.');
        }

        $existing = $this->database->table('vencimiento_enlaces_publicos')
            ->select('id, token_hash, token_cifrado')
            ->where('empresa_id', $companyId)
            ->where('empleado_id', $employeeId)
            ->where('clave_entrega', $deliveryKey)
            ->where('revocado_at', null)
            ->where('usado_at', null)
            ->where('expira_at >', $now)
            ->orderBy('id', 'DESC')
            ->get()->getRowArray();

        if ($existing !== null) {
            $plain = ($this->decryptor)($existing['token_cifrado'] ?? null);
            if (is_string($plain) && trim($plain) !== '' && hash('sha256', $plain) === (string) $existing['token_hash']) {
                return $plain;
            }
            // Sin el texto plano no se puede reutilizar: se revoca el vigente
            // y se emite uno nuevo, para que nunca queden dos enlaces vivos.
            $this->revoke((int) $existing['id'], $now);
        }

        $plain = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $encrypted = ($this->encryptor)($plain);

        $this->database->table('vencimiento_enlaces_publicos')->insert([
            'empresa_id' => $companyId,
            'empleado_id' => $employeeId,
            'clave_entrega' => $deliveryKey,
            'token_hash' => hash('sha256', $plain),
            'token_cifrado' => is_string($encrypted) && trim($encrypted) !== '' ? $encrypted : null,
            'expira_at' => $expiresAt->format('Y-m-d H:i:s'),
            'revocado_at' => null,
            'usado_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $plain;
    }

    public function resolveByHash(string $tokenHash): ?array
    {
        if (! $this->available()) {
            return null;
        }

        $row = $this->database->table('vencimiento_enlaces_publicos')
            ->select('id, empresa_id, empleado_id, clave_entrega, token_hash, expira_at, revocado_at, usado_at')
            ->where('token_hash', $tokenHash)
            ->get()->getRowArray();
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'empresa_id' => (int) $row['empresa_id'],
            'empleado_id' => (int) $row['empleado_id'],
            'clave_entrega' => (string) $row['clave_entrega'],
            'token_hash' => (string) $row['token_hash'],
            'expira_at' => (string) $row['expira_at'],
            'revocado_at' => $row['revocado_at'] === null ? null : (string) $row['revocado_at'],
            'usado_at' => $row['usado_at'] === null ? null : (string) $row['usado_at'],
        ];
    }

    public function revoke(int $linkId, string $now): void
    {
        if ($linkId <= 0 || ! $this->available()) {
            return;
        }
        $this->database->table('vencimiento_enlaces_publicos')
            ->where('id', $linkId)
            ->where('revocado_at', null)
            ->update(['revocado_at' => $now, 'updated_at' => $now]);
    }

    public function markUsed(int $linkId, string $now): void
    {
        if ($linkId <= 0 || ! $this->available()) {
            return;
        }
        $this->database->table('vencimiento_enlaces_publicos')
            ->where('id', $linkId)
            ->where('usado_at', null)
            ->update(['usado_at' => $now, 'updated_at' => $now]);
    }
}
