<?php

declare(strict_types=1);

use App\Application\ReadingControl\EquipmentReadingControlRow;
use App\Domain\Measurement\TelemetryReadingAssessment;
use App\Presentation\ReadingControl\ReadingControlPayload;
use PHPUnit\Framework\TestCase;

final class ReadingControlPayloadTest extends TestCase
{
    private function row(bool $acceptable = true): EquipmentReadingControlRow
    {
        return new EquipmentReadingControlRow(
            equipmentId: 10,
            equipmentCode: 'CAM-01',
            equipmentPlate: 'AA123BB',
            typeName: 'Camión',
            branchId: 7,
            branchName: 'Central',
            controlsKm: true,
            driverEmployeeId: null,
            driverName: '(sin chofer)',
            driverPhone: null,
            lastKm: 100000,
            lastReadingAt: '2026-12-01 08:00:00',
            daysSinceLastReading: 13,
            equipmentUrl: '/equipos/10',
            telemetryKm: 105000,
            telemetryObservedAt: '2026-12-14 08:00:00',
            telemetryProvider: 'wialon',
            telemetryUnit: 'U-10',
            telemetryDifference: 5000,
            telemetryStatus: $acceptable ? TelemetryReadingAssessment::ACCEPTABLE : TelemetryReadingAssessment::LOWER,
            telemetryMessage: $acceptable ? null : 'La telemetría marca menos kilómetros.',
        );
    }

    public function testExponeTelemetriaYHabilitaAceptarSoloConPermisoYEstadoAceptable(): void
    {
        $payload = (new ReadingControlPayload())->build(
            ['items' => [$this->row()], 'total' => 1, 'pagination' => ['page' => 1, 'perPage' => 25, 'total' => 1, 'totalPages' => 1], 'summary' => []],
            [],
            [],
            [],
            ['enabled' => false, 'reason' => null],
            null,
            null,
            ['enabled' => true, 'reason' => null],
        );

        self::assertSame('http://example.com/mantenimiento/lecturas/control/telemetria', $payload['routes']['telemetry']);
        self::assertTrue($payload['telemetry']['enabled']);
        self::assertTrue($payload['results'][0]['canAcceptTelemetry']);
        self::assertSame(105000, $payload['results'][0]['telemetryKm']);
        self::assertSame(5000, $payload['results'][0]['telemetryDifference']);
        self::assertSame(TelemetryReadingAssessment::ACCEPTABLE, $payload['results'][0]['telemetryStatus']);
    }

    public function testSinPermisoOConEstadoNoAceptableNoHabilitaLaAccion(): void
    {
        $withoutPermission = (new ReadingControlPayload())->build(
            ['items' => [$this->row()], 'total' => 1, 'pagination' => ['page' => 1, 'perPage' => 25, 'total' => 1, 'totalPages' => 1], 'summary' => []],
            [],
            [],
            [],
            ['enabled' => false, 'reason' => null],
            null,
            null,
            ['enabled' => false, 'reason' => 'Sin permiso.'],
        );
        self::assertFalse($withoutPermission['results'][0]['canAcceptTelemetry']);

        $lower = (new ReadingControlPayload())->build(
            ['items' => [$this->row(false)], 'total' => 1, 'pagination' => ['page' => 1, 'perPage' => 25, 'total' => 1, 'totalPages' => 1], 'summary' => []],
            [],
            [],
            [],
            ['enabled' => false, 'reason' => null],
            null,
            null,
            ['enabled' => true, 'reason' => null],
        );
        self::assertFalse($lower['results'][0]['canAcceptTelemetry']);
        self::assertSame('La telemetría marca menos kilómetros.', $lower['results'][0]['telemetryMessage']);
    }
}
