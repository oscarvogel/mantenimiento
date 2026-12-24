<?php

declare(strict_types=1);

use App\Application\Notifications\DailyDigest;
use App\Application\Notifications\PendingDigestNotification;
use App\Application\Notifications\UserDailyDigestAssembler;
use App\Domain\Notifications\NotifiableEvent;
use App\Domain\Notifications\NotificationBrief;
use App\Domain\Notifications\NotificationSeverity;
use App\Infrastructure\Notifications\UserDailyDigestMessageBuilder;
use PHPUnit\Framework\TestCase;

final class UserDailyDigestMessageBuilderTest extends TestCase
{
    public function testBuildsTheExactActionableDigestFromTheSpecification(): void
    {
        $now = new DateTimeImmutable('2026-12-24 08:00:00');
        $events = [
            $this->event('equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:1:fecha:20261203', 'equipo', '1', 'IUU5G88', 'VTV / ITV', 'hace 21 días', 21),
            $this->event('equipo.vencimiento_vencido', 'equipo_vencimiento_vencido:vencimiento:2:fecha:20261204', 'equipo', '2', 'OJG526', 'VTV / ITV', 'hace 20 días', 20),
            $this->event('preventivo.proximo', 'preventivo.proximo:plan:3:ciclo:120000:-:-', 'plan_mantenimiento', '3', 'BEN6G63', 'Servicio Motor', 'faltan 800 km', -800),
            $this->event('preventivo.proximo', 'preventivo.proximo:plan:4:ciclo:130000:-:-', 'plan_mantenimiento', '4', 'HLD283', 'Servicio Motor', 'faltan 1.200 km', -1200),
            $this->event('equipo.sin_lectura', 'equipo_sin_lectura:equipo:5:dim:KM:ultima:sin_lectura', 'equipo', '5', 'GZD587', null, 'Nunca registró km', 0),
            $this->event('equipo.sin_lectura', 'equipo_sin_lectura:equipo:6:dim:KM:ultima:sin_lectura', 'equipo', '6', 'NEB021', null, 'Nunca registró km', 0),
            $this->event('equipo.sin_lectura', 'equipo_sin_lectura:equipo:7:dim:KM:ultima:sin_lectura', 'equipo', '7', 'OIU270', null, 'Nunca registró km', 0),
        ];
        $pending = array_map(
            fn (NotifiableEvent $event): PendingDigestNotification => new PendingDigestNotification(
                1,
                $event->type(),
                $event->logicalKey(),
                new DateTimeImmutable('2026-12-24 07:00:00'),
                $event->entityType(),
                $event->entityId(),
            ),
            $events,
        );

        $digest = (new UserDailyDigestAssembler())->assemble($events, $pending, $now, null);
        $message = (new UserDailyDigestMessageBuilder())->build(
            'TSA',
            'Carlos Gomez',
            $digest,
            false,
            true,
            'https://example.test/notificaciones',
            $now,
        );

        $expected = str_replace("\r\n", "\n", <<<TEXT
*TSA · jueves 24/12*
Carlos, hay 4 temas para resolver:

🔴 *VTV / ITV vencida: sacar turno*
• IUU5G88: hace 21 días
• OJG526: hace 20 días

🟠 *Programar service: Servicio Motor*
• BEN6G63: faltan 800 km
• HLD283: faltan 1.200 km

📋 *Pedir los km al chofer:* GZD587, NEB021, OIU270

Ver todo: https://example.test/notificaciones
TEXT);
        self::assertSame($expected, $message);
    }

    public function testUsesSingularAndOnlyReadingRemindersGreeting(): void
    {
        $now = new DateTimeImmutable('2026-12-24 08:00:00');
        $builder = new UserDailyDigestMessageBuilder();

        $onlyKm = new DailyDigest([
            $this->group(9, '📋 *Pedir los km al chofer:*', true, ['GZD587', 'NEB021']),
        ]);
        self::assertStringContainsString(
            "Carlos, faltan cargar km:\n\n📋 *Pedir los km al chofer:* GZD587, NEB021",
            $builder->build('TSA', 'carlos.tsa', $onlyKm, false, true, 'https://url/notificaciones', $now),
        );

        $singleTopic = new DailyDigest([
            $this->group(1, '🔴 *VTV / ITV vencida: sacar turno*', false, ['IUU5G88: hace 21 días']),
            $this->group(9, '📋 *Pedir los km al chofer:*', true, ['GZD587']),
        ]);
        $message = $builder->build('TSA', 'Carlos Gomez', $singleTopic, false, true, 'https://url/notificaciones', $now);
        self::assertStringContainsString('Carlos, hay 1 tema para resolver:', $message);
    }

    public function testWithoutNameGreetsWithHolaAndKeepsCompanyFallback(): void
    {
        $now = new DateTimeImmutable('2026-12-24 08:00:00');
        $digest = new DailyDigest([
            $this->group(2, '🔴 *Service vencido: Servicio Motor*', false, ['BEN6G63: pasado por 1.305 km']),
        ]);

        $message = (new UserDailyDigestMessageBuilder())->build(
            '',
            '',
            $digest,
            false,
            false,
            'https://url/notificaciones',
            $now,
        );

        self::assertStringStartsWith("*Empresa · jueves 24/12*\nHola, hay 1 tema para resolver:", $message);
    }

    public function testPilotHeaderIsPreserved(): void
    {
        $now = new DateTimeImmutable('2026-12-24 08:00:00');
        $digest = new DailyDigest([
            $this->group(1, '🔴 *VTV / ITV vencida: sacar turno*', false, ['IUU5G88: hace 21 días']),
        ]);

        $message = (new UserDailyDigestMessageBuilder())->build(
            'TSA',
            'Carlos Gomez',
            $digest,
            true,
            false,
            'https://url/notificaciones',
            $now,
        );

        self::assertStringStartsWith(
            "🧪 *PRUEBA CONTROLADA · NO ENVIADO AL DESTINATARIO REAL*\n"
            . "*Destinatario previsto:* Carlos Gomez\n"
            . "*Teléfono real:* no válido o no cargado\n\n"
            . "*TSA · jueves 24/12*\n",
            $message,
        );
    }

    public function testGroupWithMoreThanFiveItemsTruncatesAndCountsAllTopics(): void
    {
        $events = [];
        $pending = [];
        for ($index = 1; $index <= 7; $index++) {
            $code = 'EQ0000' . $index;
            $key = 'equipo_vencimiento_vencido:vencimiento:' . $index . ':fecha:20261201';
            $events[] = $this->event('equipo.vencimiento_vencido', $key, 'equipo', (string) $index, $code, 'VTV / ITV', 'hace 23 días', 23 - $index);
            $pending[] = new PendingDigestNotification(1, 'equipo.vencimiento_vencido', $key, new DateTimeImmutable('2026-12-24 07:00:00'), 'equipo', (string) $index);
        }

        $now = new DateTimeImmutable('2026-12-24 08:00:00');
        $digest = (new UserDailyDigestAssembler())->assemble($events, $pending, $now, null);
        self::assertSame(7, $digest->topicCount());

        $message = (new UserDailyDigestMessageBuilder())->build('TSA', 'Carlos', $digest, false, true, 'https://url/notificaciones', $now);
        self::assertStringContainsString('Carlos, hay 7 temas para resolver:', $message);
        self::assertStringContainsString("• EQ00001: hace 23 días\n", $message);
        self::assertStringNotContainsString('EQ00006:', $message);
        self::assertStringContainsString("\n• y 2 más\n\nVer todo:", $message);
    }

    /** @param list<string> $lines */
    private function group(int $order, string $header, bool $inline, array $lines): \App\Application\Notifications\DailyDigestGroup
    {
        $items = [];
        foreach ($lines as $line) {
            [$subject, $detail] = array_pad(explode(': ', $line, 2), 2, '');
            $items[] = new \App\Application\Notifications\DailyDigestItem($subject, $detail, true, 0);
        }
        return new \App\Application\Notifications\DailyDigestGroup($order, $header, $items, $inline);
    }

    private function event(
        string $type,
        string $logicalKey,
        string $entityType,
        string $entityId,
        string $subject,
        ?string $category,
        string $detail,
        int $urgency,
    ): NotifiableEvent {
        return new NotifiableEvent(
            1,
            1,
            $type,
            NotificationSeverity::CRITICAL,
            'Título ' . $subject,
            'Resumen ' . $subject,
            $entityType,
            $entityId,
            $logicalKey,
            '/mantenimiento/notificaciones',
            new DateTimeImmutable('2026-12-24 07:00:00'),
            null,
            new NotificationBrief($subject, $category, $detail, $urgency),
        );
    }
}
