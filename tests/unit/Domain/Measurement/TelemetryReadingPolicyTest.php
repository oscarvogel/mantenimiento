<?php

declare(strict_types=1);

use App\Domain\Measurement\TelemetryReadingAssessment;
use App\Domain\Measurement\TelemetryReadingPolicy;
use PHPUnit\Framework\TestCase;

final class TelemetryReadingPolicyTest extends TestCase
{
    private function lastReading(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01 08:00:00');
    }

    private function observed(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-14 08:00:00');
    }

    public function testAceptaTelemetriaMayorYPlausible(): void
    {
        $assessment = (new TelemetryReadingPolicy())->evaluate(
            120000,
            $this->lastReading(),
            123000,
            $this->observed(),
        );

        self::assertSame(TelemetryReadingAssessment::ACCEPTABLE, $assessment->status);
        self::assertTrue($assessment->canAccept());
    }

    public function testAceptaComoLecturaInicialCuandoElEquipoNoTieneKm(): void
    {
        $assessment = (new TelemetryReadingPolicy())->evaluate(null, null, 441487, $this->observed());

        self::assertTrue($assessment->canAccept());
    }

    public function testBloqueaTelemetriaMenorALaUltimaLectura(): void
    {
        $assessment = (new TelemetryReadingPolicy())->evaluate(
            8812843,
            $this->lastReading(),
            878851,
            $this->observed(),
        );

        self::assertSame(TelemetryReadingAssessment::LOWER, $assessment->status);
        self::assertFalse($assessment->canAccept());
        self::assertStringContainsString('menos kilómetros', (string) $assessment->message);
    }

    public function testBloqueaTelemetriaIgualSinCambios(): void
    {
        $assessment = (new TelemetryReadingPolicy())->evaluate(120000, $this->lastReading(), 120000, $this->observed());

        self::assertSame(TelemetryReadingAssessment::UNCHANGED, $assessment->status);
        self::assertFalse($assessment->canAccept());
    }

    public function testBloqueaSaltoImplausible(): void
    {
        $assessment = (new TelemetryReadingPolicy())->evaluate(
            881135,
            $this->lastReading(),
            8811354,
            $this->observed(),
        );

        self::assertSame(TelemetryReadingAssessment::IMPLAUSIBLE, $assessment->status);
        self::assertFalse($assessment->canAccept());
    }

    public function testBloqueaTelemetriaAnteriorALaUltimaLectura(): void
    {
        $assessment = (new TelemetryReadingPolicy())->evaluate(
            120000,
            new DateTimeImmutable('2026-12-14 10:00:00'),
            125000,
            new DateTimeImmutable('2026-12-14 09:00:00'),
        );

        self::assertSame(TelemetryReadingAssessment::STALE, $assessment->status);
        self::assertFalse($assessment->canAccept());
    }

    public function testBloqueaAusenteSinKilometrajeYSinObservacion(): void
    {
        $policy = new TelemetryReadingPolicy();

        self::assertSame(
            TelemetryReadingAssessment::ABSENT,
            $policy->evaluate(100000, $this->lastReading(), 101000, $this->observed(), true)->status,
        );
        self::assertSame(
            TelemetryReadingAssessment::NO_TELEMETRY,
            $policy->evaluate(100000, $this->lastReading(), null, $this->observed())->status,
        );
        self::assertSame(
            TelemetryReadingAssessment::STALE,
            $policy->evaluate(100000, $this->lastReading(), 101000, null)->status,
        );
    }
}
