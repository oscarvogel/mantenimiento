<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot\Confirmation;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Chatbot\Confirmation\ConfirmableCapability;
use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\ConfirmationService;
use App\Application\Chatbot\Confirmation\ConfirmationStore;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Chatbot\Port\ConversationRepository;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\Conversation;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class ConfirmationServiceTest extends TestCase
{
    private ConfirmationService $service;
    private array $row = [];
    private array $events = [];
    private array $writes = [];
    private string $version = 'v1';
    private int $reading = 150;
    private bool $ownsConversation = true;
    private bool $auditUnavailable = false;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new DateTimeImmutable('2026-12-17 17:00:00 -03:00');
        $clock = $this->createStub(ChatClock::class);
        $clock->method('now')->willReturnCallback(fn () => $this->now);

        $conversations = $this->createStub(ConversationRepository::class);
        $conversations->method('findOwned')->willReturnCallback(fn ($id, $user, $company) =>
            $this->ownsConversation && [$id, $user, $company] === [9, 2, 3] ? Conversation::create(2, 3) : null);

        $store = $this->createStub(ConfirmationStore::class);
        $store->method('transaction')->willReturnCallback(function ($operation) {
            $snapshot = [$this->row, $this->events, $this->writes];
            try {
                return $operation();
            } catch (Throwable $e) {
                [$this->row, $this->events, $this->writes] = $snapshot;
                throw $e;
            }
        });
        foreach (['insert', 'save'] as $method) {
            $store->method($method)->willReturnCallback(function ($row): void {
                $this->row = $row;
            });
        }
        $store->method('lock')->willReturnCallback(fn () => $this->row ?: null);

        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willReturnCallback(function (AuditEntry $entry): void {
            if ($this->auditUnavailable && $entry->action === AuditAction::AGENTE_RESULTADO) {
                throw new RuntimeException('Fallo de auditoría');
            }
            $this->events[] = $entry->action;
        });

        $capability = $this->createStub(ConfirmableCapability::class);
        $capability->method('permission')->willReturn('lecturas.cargar');
        $capability->method('version')->willReturnCallback(fn () => $this->version);
        $capability->method('preview')->willReturnCallback(function ($actor, $branchId, $args) {
            if ($branchId !== 4 || $actor->companyId() !== 3 || $args['equipo'] !== 5) {
                throw ConfirmationError::unavailable();
            }
            return ['title' => 'Lectura', 'summary' => "De {$this->reading} a {$args['km']} km"];
        });
        $capability->method('execute')->willReturnCallback(function ($actor, $branchId, $args, $key) {
            $this->writes[] = [$actor->userId(), $branchId, $args, $key];
            return ['lectura' => 20];
        });

        $this->service = new ConfirmationService($store, $conversations, $audit, ['lectura' => $capability], 60, $clock);
    }

    private function actor(int $user = 2, int $company = 3, array $branches = [4], bool $authorized = true): ActorContext
    {
        return new ActorContext($user, $company, false, false, [],
            $authorized ? ['chatbot.usar', 'lecturas.cargar'] : ['chatbot.usar'], $branches);
    }

    private function propose(): string
    {
        $response = $this->service->propose($this->actor(), 9, 4, 'lectura', ['km' => 180, 'equipo' => 5]);
        self::assertSame('PENDIENTE', $response['status']);
        self::assertSame('2026-12-17T20:01:00+00:00', $response['expires_at']);
        self::assertArrayNotHasKey('idempotency_key', $response);
        return $response['confirmation_id'];
    }

    public function testConfirmsCanonicalArgumentsExactlyOnceAndReplaysPreviousResult(): void
    {
        $id = $this->propose();
        self::assertSame([], $this->writes);
        $decision = $this->service->decide($this->actor(), $id);
        self::assertSame(['lectura' => 20], $decision['result']);
        $this->reading = 180;
        $this->now = $this->now->modify('+1 day');
        self::assertSame($decision, $this->service->decide($this->actor(), $id));
        self::assertSame([[2, 4, ['equipo' => 5, 'km' => 180], $this->row['idempotency_key']]], $this->writes);
        self::assertSame([
            AuditAction::AGENTE_PROPUESTA, AuditAction::AGENTE_CONFIRMACION,
            AuditAction::AGENTE_EJECUCION, AuditAction::AGENTE_RESULTADO,
        ], $this->events);
    }

    public function testRejectsForeignOwnerScopeRevocationAndSuperAdmin(): void
    {
        $id = $this->propose();
        $this->reject($this->actor(user: 12), $id, 404);
        $this->reject($this->actor(company: 8), $id, 404);
        $this->reject($this->actor(branches: [8]), $id, 403);
        $this->reject($this->actor(authorized: false), $id, 403);
        $this->reject(new ActorContext(1, null, true, true, [], ['chatbot.usar', 'lecturas.cargar'], []), $id, 403);
        $this->ownsConversation = false;
        $this->reject($this->actor(), $id, 404);
    }

    public function testRejectsTamperedArgumentsChangedStateAndVersion(): void
    {
        $id = $this->propose();
        $this->reading++;
        $this->reject($this->actor(), $id, 409);
        $this->reading--;
        $this->version = 'v2';
        $this->reject($this->actor(), $id, 409);
        $this->version = 'v1';
        $this->row['argumentos'] = '{"equipo":5,"km":210}';
        $this->reject($this->actor(), $id, 409);
    }

    public function testNeverProposesEntityOutsideBranch(): void
    {
        $this->expectException(ConfirmationError::class);
        $this->expectExceptionCode(404);
        $this->service->propose($this->actor(), 9, 4, 'lectura', ['km' => 180, 'equipo' => 99]);
    }

    public function testExpiryAtDeadlineIsCommittedAndAudited(): void
    {
        $id = $this->propose();
        $this->now = $this->now->modify('+60 seconds');
        $this->reject($this->actor(), $id, 409);
        self::assertSame('VENCIDA', $this->row['estado']);
        self::assertSame([AuditAction::AGENTE_PROPUESTA, AuditAction::AGENTE_VENCIMIENTO], $this->events);
    }

    public function testCancellationAndCorrectionInvalidateOriginalProposal(): void
    {
        foreach (['cancel', 'correct'] as $action) {
            $id = $this->propose();
            self::assertSame('CANCELADA', $this->service->decide($this->actor(), $id, $action)['status']);
            $this->reject($this->actor(), $id, 409);
        }
    }

    public function testAuditFailureRollsBackDecisionAndBusinessWrite(): void
    {
        $id = $this->propose();
        $this->auditUnavailable = true;
        try {
            $this->service->decide($this->actor(), $id);
            self::fail('Se confirmó sin auditoría.');
        } catch (RuntimeException $e) {
            self::assertSame('Fallo de auditoría', $e->getMessage());
        }
        self::assertSame('PENDIENTE', $this->row['estado']);
        self::assertSame([AuditAction::AGENTE_PROPUESTA], $this->events);
        self::assertSame([], $this->writes);
    }

    private function reject(ActorContext $actor, string $id, int $expectedCode): void
    {
        try {
            $this->service->decide($actor, $id);
            self::fail('Se aceptó una confirmación inválida.');
        } catch (ConfirmationError $e) {
            self::assertSame($expectedCode, $e->getCode());
        }
        self::assertSame([], $this->writes);
    }
}
