<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\FuelConsumptionReportRow;
use App\Application\Trips\Port\FuelConsumptionReportReader;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Lector del «ReporteConsumos» de la tarjeta de combustible (XLSX).
 *
 * Es un Anti-Corruption Layer del formato: el resto del sistema recibe filas
 * normalizadas y no conoce nombres de columnas ni el formato de fecha de la
 * tarjeta. Las columnas requeridas se buscan por nombre, no por posición, para
 * tolerar reportes con columnas extra.
 */
final class PhpSpreadsheetFuelConsumptionReportReader implements FuelConsumptionReportReader
{
    private const MAX_ROWS = 2000;

    /** @var array<string,list<string>> */
    private const COLUMN_ALIASES = [
        'fecha' => ['fecha'],
        'patente' => ['identificacion_tarjeta', 'patente', 'dominio'],
        'litros' => ['litros_unidades', 'litros', 'litros_unidad', 'cantidad_litros'],
        'importe' => ['imp_tot_yer', 'importe_total_yer', 'importe', 'total_yer'],
        'establecimiento' => ['establecimiento', 'estacion', 'estacion_servicio'],
        'producto' => ['producto', 'descripcion_producto'],
        'extracto' => ['extracto'],
        'remito' => ['remito'],
        'factura' => ['factura'],
        'conductor' => ['conductor'],
        'odometro' => ['odometro', 'kilometraje'],
        'divisa' => ['divisa', 'moneda'],
    ];

    /** @var list<string> */
    private const REQUIRED = ['fecha', 'patente', 'litros', 'importe'];

    public function read(string $path): array
    {
        if (! is_file($path)) {
            throw new DomainException('No se encontró el reporte de consumos.');
        }
        $signature = (string) file_get_contents($path, false, null, 0, 4);
        if (! str_starts_with($signature, "PK\x03\x04")) {
            throw new DomainException('El archivo no es un XLSX válido.');
        }
        if (! class_exists(IOFactory::class)) {
            throw new DomainException('No se puede leer XLSX: falta instalar phpoffice/phpspreadsheet.');
        }

        try {
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();
            $highestRow = $sheet->getHighestDataRow();
            $highestColumn = $sheet->getHighestDataColumn();
            if ($highestRow < 2) {
                throw new DomainException('El reporte de consumos está vacío.');
            }
            if ($highestRow - 1 > self::MAX_ROWS) {
                throw new DomainException('El reporte supera el límite de ' . self::MAX_ROWS . ' filas.');
            }
            $matrix = $sheet->rangeToArray(
                'A1:' . $highestColumn . $highestRow,
                null,
                true,
                false,
                false,
            );
        } catch (DomainException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new DomainException('No se pudo leer el reporte de consumos: ' . $exception->getMessage(), 0, $exception);
        }

        [$headerIndex, $columns] = $this->findHeader($matrix);
        $rows = [];
        foreach (array_slice($matrix, $headerIndex + 1) as $offset => $values) {
            if ($this->blank($values)) {
                continue;
            }
            $rows[] = $this->row($headerIndex + 2 + $offset, $values, $columns);
        }
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        if ($rows === []) {
            throw new DomainException('El reporte de consumos no tiene filas para importar.');
        }

        return $rows;
    }

    /**
     * @param list<array<int,mixed>> $matrix
     * @return array{int,array<string,int>}
     */
    private function findHeader(array $matrix): array
    {
        $limit = min(20, count($matrix));
        for ($index = 0; $index < $limit; $index++) {
            $normalized = [];
            foreach ($matrix[$index] as $column => $value) {
                $header = $this->normalizeHeader($value);
                if ($header !== '' && ! isset($normalized[$header])) {
                    $normalized[$header] = (int) $column;
                }
            }

            $columns = [];
            foreach (self::COLUMN_ALIASES as $canonical => $aliases) {
                foreach ($aliases as $alias) {
                    $alias = strtoupper($alias);
                    if (isset($normalized[$alias])) {
                        $columns[$canonical] = $normalized[$alias];
                        break;
                    }
                }
            }

            $missing = array_values(array_filter(
                self::REQUIRED,
                static fn (string $column): bool => ! isset($columns[$column]),
            ));
            if ($missing === []) {
                return [$index, $columns];
            }
        }

        throw new DomainException(
            'El archivo no parece un ReporteConsumos: faltan las columnas FECHA, IDENTIFICACION TARJETA, LITROS UNIDADES e IMP TOT YER.'
        );
    }

    /**
     * @param array<int,mixed> $values
     * @param array<string,int> $columns
     */
    private function row(int $line, array $values, array $columns): FuelConsumptionReportRow
    {
        $errors = [];
        $value = static fn (string $column): mixed => isset($columns[$column])
            ? ($values[$columns[$column]] ?? null)
            : null;

        $dateValue = $value('fecha');
        $date = $this->parseDate($dateValue);
        if ($date === null) {
            $errors[] = 'La fecha «' . $this->text($dateValue) . '» no es válida.';
        }

        $liters = $this->parseDecimal($value('litros'));
        if ($liters === null) {
            $errors[] = 'Los litros no son un número válido.';
            $liters = 0.0;
        }

        $amount = $this->parseDecimal($value('importe'));
        if ($amount === null) {
            $errors[] = 'El importe YER no es un número válido.';
            $amount = 0.0;
        }

        $plate = $this->normalizePlate($value('patente'));
        $extracto = $this->text($value('extracto'));
        $factura = $this->text($value('factura'));
        $remito = $this->text($value('remito'));
        // El remito identifica la carga; el extracto puede repetirse en dos
        // transacciones del mismo día y la factura puede agrupar varias.
        $receipt = $remito !== '' ? $remito : ($factura !== '' ? $factura : $extracto);
        $receiptIsUnique = $remito !== '';
        $reference = trim(implode(' · ', array_filter([
            $factura !== '' ? 'Factura ' . $factura : '',
            $extracto !== '' ? 'Extracto ' . $extracto : '',
        ])));

        $odometer = $this->parseDecimal($value('odometro'));

        return new FuelConsumptionReportRow(
            $line,
            $date,
            $liters,
            $amount,
            $plate,
            mb_substr($this->text($value('establecimiento')), 0, 120),
            mb_substr($receipt, 0, 80),
            mb_substr($this->text($value('producto')), 0, 120),
            mb_substr($this->text($value('conductor')), 0, 120),
            $this->currency($value('divisa')),
            $odometer === null || $odometer < 0 ? null : (int) $odometer,
            $errors,
            $receiptIsUnique,
            $reference,
        );
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if (is_int($value) || is_float($value)) {
            if ($value > 1000) {
                try {
                    $date = ExcelDate::excelToDateTimeObject((float) $value);

                    return new DateTimeImmutable($date->format('Y-m-d H:i:s'));
                } catch (\Throwable) {
                    return null;
                }
            }

            return null;
        }

        $text = $this->text($value);
        if ($text === '') {
            return null;
        }

        $formats = [
            'd/m/Y H:i:s',
            'd/m/Y G:i:s',
            'd/m/Y H:i',
            'd/m/Y G:i',
            'd/m/Y',
            'Y-m-d H:i:s',
            'Y-m-d\TH:i:s',
            'Y-m-d',
        ];
        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $text);
            if ($date instanceof DateTimeImmutable) {
                return $date;
            }
        }

        try {
            return new DateTimeImmutable($text);
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseDecimal(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = str_replace([' ', "\u{00A0}", '$'], '', $this->text($value));
        if ($text === '') {
            return null;
        }
        $hasComma = str_contains($text, ',');
        $hasDot = str_contains($text, '.');
        if ($hasComma && $hasDot) {
            if (strrpos($text, ',') > strrpos($text, '.')) {
                $text = str_replace('.', '', $text);
                $text = str_replace(',', '.', $text);
            } else {
                $text = str_replace(',', '', $text);
            }
        } elseif ($hasComma) {
            $text = str_replace(',', '.', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    private function currency(mixed $value): string
    {
        $text = $this->normalizeHeader($value);
        if ($text === '' || in_array($text, ['PESOS', 'PESO', 'ARS', 'MONEDA_NACIONAL'], true)) {
            return 'ARS';
        }
        if (in_array($text, ['DOLAR', 'DOLARES', 'USD', 'U$S', 'DOLAR_ESTADOUNIDENSE'], true)) {
            return 'USD';
        }

        return $text;
    }

    private function normalizePlate(mixed $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($this->text($value))) ?? '';
    }

    private function normalizeHeader(mixed $value): string
    {
        $text = strtoupper($this->text($value));
        $text = strtr($text, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
            'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
        ]);
        $text = preg_replace('/[^A-Z0-9]+/', '_', $text) ?? '';

        return trim($text, '_');
    }

    private function text(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return trim((string) $value);
    }

    /** @param array<int,mixed> $values */
    private function blank(array $values): bool
    {
        foreach ($values as $value) {
            if ($this->text($value) !== '') {
                return false;
            }
        }

        return true;
    }
}
