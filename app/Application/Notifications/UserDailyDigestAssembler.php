<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Domain\Notifications\NotifiableEvent;
use App\Domain\Notifications\NotificationSeverity;
use DateTimeImmutable;

/**
 * Arma los grupos ordenados del resumen diario de WhatsApp sin tocar la base,
 * el framework ni el reloj. Un aviso de condición sólo entra si existe una
 * notificación PENDIENTE del usuario, de su empresa, cuya clave lógica coincide
 * con la de un evento vigente recolectado en este momento. El texto visible
 * sale siempre del evento vigente, nunca del resumen guardado.
 */
final class UserDailyDigestAssembler
{
    /**
     * @param list<NotifiableEvent> $events Eventos vigentes recolectados una sola vez.
     * @param list<PendingDigestNotification> $pendingNotifications Notificaciones PENDIENTE del usuario.
     */
    public function assemble(
        array $events,
        array $pendingNotifications,
        DateTimeImmutable $today,
        ?DateTimeImmutable $lastDigestAt,
    ): DailyDigest {
        $eventsByKey = [];
        foreach ($events as $event) {
            if (! $event instanceof NotifiableEvent) {
                continue;
            }
            $key = $event->companyId() . '|' . $event->logicalKey();
            $eventsByKey[$key] ??= $event;
        }

        $buckets = [];
        foreach ($pendingNotifications as $pending) {
            if (! $pending instanceof PendingDigestNotification) {
                continue;
            }

            if ($pending->type() === 'equipo.lectura_semanal_incumplida') {
                $subject = trim((string) ($pending->subject() ?? ''));
                if ($subject === '') {
                    continue;
                }
                $entityId = trim((string) ($pending->entityId() ?? ''));
                $dedupe = $pending->companyId() . '|' . ($entityId !== '' ? $entityId : $subject);
                $this->push(
                    $buckets,
                    '9',
                    9,
                    '📋 *Pedir los km al chofer:*',
                    true,
                    new DailyDigestItem($subject, '', $this->isNew($pending->createdAt(), $lastDigestAt), 0),
                    $dedupe,
                );
                continue;
            }

            $key = $pending->companyId() . '|' . $pending->logicalKey();
            $event = $eventsByKey[$key] ?? null;
            if ($event === null || $event->type() !== $pending->type()) {
                continue;
            }
            $brief = $event->brief();
            if ($brief === null) {
                continue;
            }
            $subject = trim($brief->subject());
            if ($subject === '') {
                continue;
            }
            $item = new DailyDigestItem(
                $subject,
                trim($brief->detail()),
                $this->isNew($pending->createdAt(), $lastDigestAt),
                $brief->urgency(),
            );
            $this->placeEvent($buckets, $event, trim((string) ($brief->category() ?? '')), $item);
        }

        // Una misma orden puede generar varios avisos (demorada, para seguir,
        // asignada). Se muestra una sola vez en el grupo de menor número y
        // conserva la marca de nueva si cualquiera de los avisos lo era.
        $mergedNew = [];
        foreach ($buckets as $bucket) {
            foreach ($bucket['entries'] as $entry) {
                $merge = $entry['merge'] ?? null;
                if ($merge !== null) {
                    $mergedNew[$merge] = ($mergedNew[$merge] ?? false) || $entry['item']->isNew();
                }
            }
        }
        uasort($buckets, static function (array $left, array $right): int {
            return ($left['order'] <=> $right['order']) ?: strcmp($left['header'], $right['header']);
        });

        $groups = [];
        $seenMerge = [];
        foreach ($buckets as $bucket) {
            $entries = [];
            foreach ($bucket['entries'] as $entry) {
                $merge = $entry['merge'] ?? null;
                if ($merge !== null) {
                    if (isset($seenMerge[$merge])) {
                        continue;
                    }
                    $seenMerge[$merge] = true;
                    if (($mergedNew[$merge] ?? false) && ! $entry['item']->isNew()) {
                        $entry['item'] = new DailyDigestItem(
                            $entry['item']->subject(),
                            $entry['item']->detail(),
                            true,
                            $entry['item']->urgency(),
                        );
                    }
                }
                $entries[] = $entry;
            }
            usort($entries, static fn (array $left, array $right): int => self::compareItems($left['item'], $right['item']));

            $items = [];
            $seen = [];
            foreach ($entries as $entry) {
                if ($bucket['inline'] && $entry['dedupe'] !== null) {
                    if (isset($seen[$entry['dedupe']])) {
                        continue;
                    }
                    $seen[$entry['dedupe']] = true;
                }
                $items[] = $entry['item'];
            }
            if ($items === []) {
                continue;
            }
            $groups[] = new DailyDigestGroup($bucket['order'], $bucket['header'], $items, $bucket['inline']);
        }

        usort($groups, static function (DailyDigestGroup $left, DailyDigestGroup $right): int {
            return ($left->order() <=> $right->order()) ?: strcmp($left->header(), $right->header());
        });

        return new DailyDigest($groups);
    }

    /** @param array<string,array{order:int,header:string,inline:bool,entries:list<array{item:DailyDigestItem,dedupe:?string,merge:?string}>}> $buckets */
    private function placeEvent(array &$buckets, NotifiableEvent $event, string $category, DailyDigestItem $item): void
    {
        $type = $event->type();
        $orderMerge = $event->entityType() === 'orden_trabajo'
            ? $event->companyId() . '|' . $event->entityId()
            : null;
        switch ($type) {
            case 'equipo.vencimiento_vencido':
            case 'empleado.vencimiento_vencido':
                $kind = str_starts_with($type, 'empleado.') ? 'empleado' : 'equipo';
                $label = $category !== '' ? $category : 'Vencimiento';
                $isVtvItv = preg_match('/\b(?:VTV|ITV)\b/iu', $label) === 1;
                $header = ($kind === 'empleado' || ! $isVtvItv)
                    ? "🔴 *{$label}: renovar, está vencido*"
                    : "🔴 *{$label} vencida: sacar turno*";
                $this->push($buckets, "1|{$kind}|{$label}", 1, $header, false, $item, null);
                return;

            case 'preventivo.vencido':
                $label = $category !== '' ? $category : 'Servicio';
                $this->push($buckets, "2|{$label}", 2, "🔴 *Service vencido: {$label}*", false, $item, null);
                return;

            case 'orden.demorada':
                $this->push($buckets, '3', 3, '🔴 *Órdenes demoradas*', false, $item, null, $orderMerge);
                return;

            case 'equipo.vencimiento_proximo':
            case 'empleado.vencimiento_proximo':
                $label = $category !== '' ? $category : 'Vencimiento';
                $this->push($buckets, "4|{$label}", 4, "🟠 *{$label} por vencer*", false, $item, null);
                return;

            case 'preventivo.proximo':
                $label = $category !== '' ? $category : 'Servicio';
                $this->push($buckets, "5|{$label}", 5, "🟠 *Programar service: {$label}*", false, $item, null);
                return;

            case 'orden.espera_repuestos':
            case 'orden.proxima_objetivo':
                $this->push($buckets, '6', 6, '🟠 *Órdenes para seguir*', false, $item, null, $orderMerge);
                return;

            case 'garantia.proxima':
                if ($event->severity() === NotificationSeverity::CRITICAL) {
                    return;
                }
                $this->push($buckets, '7', 7, '🟠 *Garantías por vencer*', false, $item, null);
                return;

            case 'orden.asignada':
                $this->push($buckets, '8', 8, '📋 *Órdenes asignadas a vos*', false, $item, null, $orderMerge);
                return;

            case 'equipo.sin_lectura':
                $dedupe = $event->companyId() . '|' . $event->entityId();
                $this->push($buckets, '9', 9, '📋 *Pedir los km al chofer:*', true, $item, $dedupe);
                return;
        }
    }

    /** @param array<string,array{order:int,header:string,inline:bool,entries:list<array{item:DailyDigestItem,dedupe:?string,merge:?string}>}> $buckets */
    private function push(
        array &$buckets,
        string $bucketKey,
        int $order,
        string $header,
        bool $inline,
        DailyDigestItem $item,
        ?string $dedupe,
        ?string $merge = null,
    ): void {
        if (! isset($buckets[$bucketKey])) {
            $buckets[$bucketKey] = [
                'order' => $order,
                'header' => $header,
                'inline' => $inline,
                'entries' => [],
            ];
        }
        $buckets[$bucketKey]['entries'][] = ['item' => $item, 'dedupe' => $dedupe, 'merge' => $merge];
    }

    private function isNew(?DateTimeImmutable $createdAt, ?DateTimeImmutable $lastDigestAt): bool
    {
        if ($lastDigestAt === null) {
            return true;
        }
        if ($createdAt === null) {
            return false;
        }
        return $createdAt > $lastDigestAt;
    }

    private static function compareItems(DailyDigestItem $left, DailyDigestItem $right): int
    {
        if ($left->isNew() !== $right->isNew()) {
            return $left->isNew() ? -1 : 1;
        }
        if ($left->urgency() !== $right->urgency()) {
            return $right->urgency() <=> $left->urgency();
        }
        $fold = static fn (string $value): string => mb_strtolower($value, 'UTF-8');
        $subjectComparison = strcmp($fold($left->subject()), $fold($right->subject()));
        if ($subjectComparison !== 0) {
            return $subjectComparison;
        }
        $subjectRaw = strcmp($left->subject(), $right->subject());
        if ($subjectRaw !== 0) {
            return $subjectRaw;
        }
        return strcmp($fold($left->detail()), $fold($right->detail()))
            ?: strcmp($left->detail(), $right->detail());
    }
}
