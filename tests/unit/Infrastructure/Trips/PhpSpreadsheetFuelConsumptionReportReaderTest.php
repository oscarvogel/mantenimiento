<?php

declare(strict_types=1);

use App\Infrastructure\Trips\PhpSpreadsheetFuelConsumptionReportReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

final class PhpSpreadsheetFuelConsumptionReportReaderTest extends TestCase
{
    public function testReadsTheCardReportAndKeepsRowErrors(): void
    {
        if (! class_exists(ZipArchive::class) || ! class_exists(Xlsx::class)) {
            self::markTestSkipped('XLSX requiere la extensión zip y phpspreadsheet.');
        }

        $path = $this->fixture();
        try {
            $rows = (new PhpSpreadsheetFuelConsumptionReportReader())->read($path);
        } finally {
            @unlink($path);
        }

        self::assertCount(3, $rows);

        self::assertSame(2, $rows[0]->line);
        self::assertSame('2026-11-22 09:13:57', $rows[0]->date?->format('Y-m-d H:i:s'));
        self::assertSame('AB123CD', $rows[0]->plate);
        self::assertSame(237.51, $rows[0]->liters);
        self::assertSame(563041.206, $rows[0]->amount);
        self::assertSame('01067 - ESTACION DEMO', $rows[0]->station);
        self::assertSame('D.DIESEL 500', $rows[0]->product);
        self::assertSame('R-0001', $rows[0]->receipt);
        self::assertTrue($rows[0]->receiptIsUnique);
        self::assertSame('ARS', $rows[0]->currency);
        self::assertSame(10000, $rows[0]->odometer);
        self::assertSame('Extracto EXTRACTO-20261130', $rows[0]->reference);
        self::assertSame([], $rows[0]->errors);

        // Dos cargas del mismo día comparten extracto, pero no remito: no se
        // pueden confundir como duplicadas.
        self::assertSame('R-0002', $rows[1]->receipt);
        self::assertSame('R-0003', $rows[2]->receipt);

        self::assertSame([], $rows[1]->errors);
    }

    public function testRejectsAFileWithoutTheRequiredColumns(): void
    {
        if (! class_exists(ZipArchive::class) || ! class_exists(Xlsx::class)) {
            self::markTestSkipped('XLSX requiere la extensión zip y phpspreadsheet.');
        }

        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([['FECHA', 'OTRA COLUMNA'], ['22/11/2026', 'x']]);
        $path = tempnam(sys_get_temp_dir(), 'fuel_bad_') . '.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        try {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('ReporteConsumos');
            (new PhpSpreadsheetFuelConsumptionReportReader())->read($path);
        } finally {
            @unlink($path);
        }
    }

    private function fixture(): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([
            [
                'FECHA', 'ESTABLECIMIENTO', 'IDENTIFICACION TARJETA', 'PRODUCTO', 'REMITO',
                'FACTURA', 'EXTRACTO', 'LITROS UNIDADES', 'IMP TOT YER', 'DIVISA', 'ODOMETRO', 'CONDUCTOR',
            ],
            [
                '22/11/2026 9:13:57', '01067 - ESTACION DEMO', 'AB123CD', 'D.DIESEL 500', 'R-0001',
                '', 'EXTRACTO-20261130', 237.51, 563041.206, 'PESOS', 10000, 'PEREZ, JUAN',
            ],
            [
                '15/11/2026 11:47:30', '19014 - ESTACION DEMO 2', 'AB123CD', 'D.DIESEL 500', 'R-0002',
                'F-0001', 'EXTRACTO-20261115', 40.64, 96341.184, 'PESOS', 1234, 'PEREZ, JUAN',
            ],
            [
                '15/11/2026 11:33:27', '19014 - ESTACION DEMO 2', 'AB123CD', 'D.DIESEL 500', 'R-0003',
                'F-0001', 'EXTRACTO-20261115', 408.97, 969504.282, 'PESOS', 1234, 'PEREZ, JUAN',
            ],
        ]);

        $path = tempnam(sys_get_temp_dir(), 'fuel_') . '.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }
}
