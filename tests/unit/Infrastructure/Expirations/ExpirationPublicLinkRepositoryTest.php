<?php

declare(strict_types=1);

use App\Application\Expirations\ExpirationPublicLinkAccess;
use App\Infrastructure\Expirations\CodeIgniterExpirationPublicLinkRepository;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class ExpirationPublicLinkRepositoryTest extends TestCase
{
    private BaseConnection $db;

    private CodeIgniterExpirationPublicLinkRepository $repository;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del enlace público requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        // Tipos fieles a la migración 2026-12-19-100000 (AGENTS §9).
        $this->db->query(
            'CREATE TABLE vencimiento_enlaces_publicos (
                id INTEGER PRIMARY KEY,
                empresa_id INTEGER NOT NULL,
                empleado_id INTEGER NOT NULL,
                clave_entrega TEXT NOT NULL,
                token_hash TEXT NOT NULL,
                token_cifrado TEXT NULL,
                expira_at TEXT NOT NULL,
                revocado_at TEXT NULL,
                usado_at TEXT NULL,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )'
        );
        $this->repository = new CodeIgniterExpirationPublicLinkRepository(
            $this->db,
            static fn (string $plain): ?string => base64_encode($plain),
            static fn (?string $stored): ?string => $stored === null ? null : base64_decode($stored),
        );
    }

    public function testIssuanceStoresOnlyTheHashAndResolvesByHash(): void
    {
        $plain = $this->repository->issueOrReuse(
            5,
            55,
            'resumen_vencimientos:empresa:5:chofer:55:fecha:20261127',
            new DateTimeImmutable('2026-11-30 10:00:00'),
            '2026-11-27 10:00:00',
        );

        self::assertNotSame('', $plain);
        $row = $this->repository->resolveByHash(hash('sha256', $plain));
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $plain), $row['token_hash']);
        self::assertSame(5, $row['empresa_id']);
        self::assertSame(55, $row['empleado_id']);
        self::assertSame(
            ExpirationPublicLinkAccess::VALID,
            ExpirationPublicLinkAccess::classify($row, new DateTimeImmutable('2026-11-28 10:00:00')),
        );

        $stored = $this->db->table('vencimiento_enlaces_publicos')->get()->getRowArray();
        self::assertStringNotContainsString($plain, (string) $stored['token_hash']);
    }

    public function testIssueOrReuseReturnsTheSamePlainTokenForTheSameDeliveryKey(): void
    {
        $key = 'resumen_vencimientos:empresa:5:chofer:55:fecha:20261127';
        $first = $this->repository->issueOrReuse(5, 55, $key, new DateTimeImmutable('2026-11-30 10:00:00'), '2026-11-27 10:00:00');
        $second = $this->repository->issueOrReuse(5, 55, $key, new DateTimeImmutable('2026-11-30 10:00:00'), '2026-11-27 11:00:00');

        self::assertSame($first, $second);
        self::assertSame(1, $this->db->table('vencimiento_enlaces_publicos')->countAllResults());
    }

    public function testExpiredRevokedAndUsedLinksAreClassifiedAndReplaced(): void
    {
        $key = 'resumen_vencimientos:empresa:5:chofer:55:fecha:20261127';
        $plain = $this->repository->issueOrReuse(5, 55, $key, new DateTimeImmutable('2026-11-30 10:00:00'), '2026-11-27 10:00:00');
        $row = $this->repository->resolveByHash(hash('sha256', $plain));
        self::assertNotNull($row);

        self::assertSame(
            ExpirationPublicLinkAccess::EXPIRED,
            ExpirationPublicLinkAccess::classify($row, new DateTimeImmutable('2026-11-30 10:00:01')),
        );

        $this->repository->revoke((int) $row['id'], '2026-11-28 09:00:00');
        $revoked = $this->repository->resolveByHash(hash('sha256', $plain));
        self::assertSame(
            ExpirationPublicLinkAccess::REVOKED,
            ExpirationPublicLinkAccess::classify($revoked, new DateTimeImmutable('2026-11-28 10:00:00')),
        );

        $replacement = $this->repository->issueOrReuse(5, 55, $key, new DateTimeImmutable('2026-12-01 09:00:00'), '2026-11-28 09:00:00');
        self::assertNotSame($plain, $replacement);

        $replacementRow = $this->repository->resolveByHash(hash('sha256', $replacement));
        $this->repository->markUsed((int) $replacementRow['id'], '2026-11-28 12:00:00');
        $used = $this->repository->resolveByHash(hash('sha256', $replacement));
        self::assertSame(
            ExpirationPublicLinkAccess::USED,
            ExpirationPublicLinkAccess::classify($used, new DateTimeImmutable('2026-11-28 13:00:00')),
        );
    }
}
