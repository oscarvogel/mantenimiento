<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Confirmation;

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\AuditScope;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Chatbot\Audit\SensitiveDataSanitizer;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Chatbot\Port\ConversationRepository;
use App\Application\Chatbot\Port\MessageRepository;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\Message;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

final class ConfirmationService
{
    /** @param array<string, ConfirmableCapability> $capabilities Lista explícita. Vacía en producción durante P0. */
    public function __construct(
        private readonly ConfirmationStore $store,
        private readonly ConversationRepository $conversations,
        private readonly AuditTrail $audit,
        private readonly array $capabilities = [],
        private readonly int $ttlSeconds = 600,
        private readonly ?ChatClock $clock = null,
        private readonly ?MessageRepository $messages = null,
    ) {
        if ($ttlSeconds <= 0 || $ttlSeconds > 86400) {
            throw new InvalidArgumentException('Vigencia de confirmación fuera de rango.');
        }
    }

    /** Solo el orquestador del servidor prepara propuestas. */
    public function propose(ActorContext $actor, int $conversationId, int $branchId, string $name, array $arguments): array
    {
        $companyId = $this->company($actor);
        $capability = $this->authorize($actor, $branchId, $name);
        $json = $this->canonical($arguments);

        return $this->store->transaction(function () use ($actor, $companyId, $conversationId, $branchId, $name, $capability, $json) {
            $this->requireOwner($actor, $conversationId);
            $preview = $capability->preview($actor, $branchId, json_decode($json, true, 16, JSON_THROW_ON_ERROR));
            $now = $this->now();
            $expires = $now->modify("+{$this->ttlSeconds} seconds");
            $row = [
                'confirmation_id' => bin2hex(random_bytes(32)),
                'empresa_id' => $companyId,
                'actor_id' => $actor->userId(),
                'sucursal_id' => $branchId,
                'conversacion_id' => $conversationId,
                'capacidad' => $name,
                'version' => $capability->version(),
                'permiso' => $capability->permission(),
                'argumentos' => $json,
                'hash_argumentos' => hash('sha256', $json),
                'estado_entidad' => hash('sha256', $this->canonical($preview)),
                'estado' => 'PENDIENTE',
                'idempotency_key' => bin2hex(random_bytes(32)),
                'resultado' => null,
                'created_at' => $now->format('Y-m-d H:i:s'),
                'expires_at' => $expires->format('Y-m-d H:i:s'),
            ];
            $this->store->insert($row);
            $this->record($row, AuditAction::AGENTE_PROPUESTA);

            return [
                'confirmation_id' => $row['confirmation_id'],
                'status' => $row['estado'],
                'preview' => $preview,
                'expires_at' => $expires->format(DATE_ATOM),
            ];
        });
    }

    /** Corregir invalida la propuesta original. Los nuevos argumentos requieren otra vista previa. */
    public function decide(ActorContext $actor, string $confirmationId, string $action = 'confirm'): array
    {
        $companyId = $this->company($actor);
        if (! preg_match('/^[a-f0-9]{64}$/D', $confirmationId) || ! in_array($action, ['confirm', 'cancel', 'correct'], true)) {
            throw ConfirmationError::invalid();
        }

        $decision = $this->store->transaction(function () use ($actor, $companyId, $confirmationId, $action) {
            $row = $this->store->lock($confirmationId, $companyId, $actor->userId());
            if ($row === null || $row['confirmation_id'] !== $confirmationId
                || (int) $row['empresa_id'] !== $companyId || (int) $row['actor_id'] !== $actor->userId()) {
                throw ConfirmationError::unavailable();
            }
            $this->requireOwner($actor, (int) $row['conversacion_id']);
            $branchId = (int) $row['sucursal_id'];
            $capability = $this->authorize($actor, $branchId, $row['capacidad']);
            if ($row['version'] !== $capability->version() || $row['permiso'] !== $capability->permission()
                || ! hash_equals($row['hash_argumentos'], hash('sha256', $row['argumentos']))) {
                throw ConfirmationError::stale();
            }

            if ($row['estado'] === 'EJECUTADA' && $action === 'confirm') {
                return $this->response($row);
            }
            if ($row['estado'] !== 'PENDIENTE') {
                throw ConfirmationError::stale();
            }
            if ($row['expires_at'] <= $this->now()->format('Y-m-d H:i:s')) {
                $row['estado'] = 'VENCIDA';
                $this->store->save($row);
                $this->record($row, AuditAction::AGENTE_VENCIMIENTO, 'PENDIENTE');
                // Informar el vencimiento una vez confirmada su persistencia.
                return null;
            }
            if ($action !== 'confirm') {
                $row['estado'] = 'CANCELADA';
                $this->store->save($row);
                $this->record($row, AuditAction::AGENTE_CANCELACION, 'PENDIENTE', $action);
                return $this->response($row);
            }

            $arguments = json_decode($row['argumentos'], true, 16, JSON_THROW_ON_ERROR);
            $preview = $capability->preview($actor, $branchId, $arguments);
            if (! hash_equals($row['estado_entidad'], hash('sha256', $this->canonical($preview)))) {
                throw ConfirmationError::stale();
            }
            $this->record($row, AuditAction::AGENTE_CONFIRMACION, 'PENDIENTE');
            $this->record($row, AuditAction::AGENTE_EJECUCION);
            $result = $capability->execute($actor, $branchId, $arguments, $row['idempotency_key']);
            $row['resultado'] = $this->canonical($result);
            $row['estado'] = 'EJECUTADA';
            $this->store->save($row);
            $this->appendResultMessage($row, $result);
            $this->record($row, AuditAction::AGENTE_RESULTADO, 'PENDIENTE');
            return $this->response($row);
        });

        return $decision ?? throw ConfirmationError::stale();
    }

    /**
     * Deja constancia en la conversación del resultado confirmado para que el
     * usuario lo vea al recargar y el modelo conozca el efecto en el próximo
     * turno. Ocurre dentro de la transacción y solo en la primera ejecución.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $result
     */
    private function appendResultMessage(array $row, array $result): void
    {
        if ($this->messages === null) {
            return;
        }
        $summary = $result['summary'] ?? null;
        if (! is_string($summary) || trim($summary) === '') {
            return;
        }
        $this->messages->append(Message::assistant((int) $row['conversacion_id'], $summary));
    }

    private function response(array $row): array
    {
        return [
            'confirmation_id' => $row['confirmation_id'],
            'status' => $row['estado'],
            'result' => $row['estado'] === 'EJECUTADA' ? json_decode($row['resultado'], true, 16, JSON_THROW_ON_ERROR) : null,
        ];
    }

    private function company(ActorContext $actor): int
    {
        if ($actor->isSuperAdmin() || ! $actor->hasPermission('chatbot.usar') || $actor->companyId() === null) {
            throw ConfirmationError::denied();
        }
        return $actor->companyId();
    }

    private function requireOwner(ActorContext $actor, int $conversationId): void
    {
        if ($this->conversations->findOwned($conversationId, $actor->userId(), $this->company($actor)) === null) {
            throw ConfirmationError::unavailable();
        }
    }

    private function authorize(ActorContext $actor, int $branchId, string $name): ConfirmableCapability
    {
        $capability = $this->capabilities[$name] ?? null;
        if (! $capability instanceof ConfirmableCapability || $branchId <= 0
            || ! $actor->canAccessBranch($this->company($actor), $branchId)
            || ! $actor->hasPermission($capability->permission())) {
            throw ConfirmationError::denied();
        }
        return $capability;
    }

    private function record(array $row, AuditAction $action, ?string $before = null, ?string $reason = null): void
    {
        $this->audit->record(new AuditEntry(
            scope: AuditScope::SUCURSAL,
            companyId: (int) $row['empresa_id'],
            branchId: (int) $row['sucursal_id'],
            action: $action,
            entity: 'agente_confirmacion',
            entityId: hash('sha256', $row['confirmation_id']),
            actorUserId: (int) $row['actor_id'],
            actorCompanyId: (int) $row['empresa_id'],
            before: $before === null ? null : ['estado' => $before],
            after: [
                'origen' => 'AGENTE',
                'conversacion_id' => (int) $row['conversacion_id'],
                'capacidad' => $row['capacidad'],
                'version' => $row['version'],
                'estado' => $row['estado'],
                'hash_argumentos' => $row['hash_argumentos'],
                'hash_resultado' => $row['resultado'] === null ? null : hash('sha256', $row['resultado']),
            ],
            reason: $reason,
        ));
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock?->now() ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'));
    }

    private function canonical(array $data): string
    {
        $sorted = $this->sortKeys($data, 1);
        if ((new SensitiveDataSanitizer())->sanitize($sorted) !== $sorted) {
            throw ConfirmationError::invalid();
        }
        try {
            $json = json_encode($sorted, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 16);
        } catch (JsonException) {
            throw ConfirmationError::invalid();
        }
        if (strlen($json) > 32768) {
            throw ConfirmationError::invalid();
        }
        return $json;
    }

    private function sortKeys(array $data, int $depth): array
    {
        if ($depth > 12) {
            throw ConfirmationError::invalid();
        }
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortKeys($value, $depth + 1);
            } elseif ($value !== null && ! is_scalar($value)) {
                throw ConfirmationError::invalid();
            }
        }
        return $data;
    }
}
