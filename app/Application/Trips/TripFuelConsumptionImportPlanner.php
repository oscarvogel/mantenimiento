<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Domain\Trips\Trip;
use App\Domain\Trips\TripFuelDestination;
use DateTimeImmutable;

/**
 * Decide qué filas de un reporte de consumos se pueden cargar en un viaje.
 *
 * Reglas acordadas con el cliente (03/12/2026):
 * - entra sólo el camión asignado al viaje;
 * - entra sólo la fecha del viaje (para un viaje en curso, hasta hoy);
 * - no se importa el odómetro del reporte: en estos archivos viene con
 *   valores de la tarjeta, no del tablero, y ensuciaría el consumo;
 * - el importe es el total YER liquidado por la tarjeta;
 * - una carga ya existente se detecta por comprobante o por fecha+litros+importe.
 *
 * La clase es pura: recibe el viaje, la patente y las filas ya leídas. No toca
 * base de datos ni archivos, así se prueba sin infraestructura.
 */
final class TripFuelConsumptionImportPlanner
{
    public const IMPORTABLE = 'IMPORTABLE';
    public const DUPLICATE = 'DUPLICATE';
    public const EXCLUDED = 'EXCLUDED';
    public const INVALID = 'INVALID';

    public const STATUS_LABELS = [
        self::IMPORTABLE => 'Lista para importar',
        self::DUPLICATE => 'Ya está cargada',
        self::EXCLUDED => 'No entra al viaje',
        self::INVALID => 'Revisar',
    ];

    /**
     * @param list<FuelConsumptionReportRow> $rows
     * @param list<array{id?:int,fecha?:string,litros?:float,importe?:float|null,comprobante?:string|null}> $existingLoads
     * @return array{
     *   plate:string,
     *   range:array{from:string,to:string,from_label:string,to_label:string},
     *   rows:list<array<string,mixed>>,
     *   summary:array<string,int|float>
     * }
     */
    public function plan(
        Trip $trip,
        ?string $plate,
        array $rows,
        array $existingLoads,
        DateTimeImmutable $now,
    ): array {
        $tripPlate = $this->normalizePlate($plate);
        $from = ($trip->actualDeparture() ?? $trip->plannedDeparture())->setTime(0, 0, 0);
        $to = ($trip->actualReturn() ?? $now)->setTime(23, 59, 59);

        $existingReceipts = [];
        $existingComposites = [];
        foreach ($existingLoads as $load) {
            $receipt = $this->normalizeKey($load['comprobante'] ?? '');
            if ($receipt !== '') {
                $existingReceipts[$receipt] = true;
            }
            $existingComposites[$this->compositeKey(
                (string) ($load['fecha'] ?? ''),
                (float) ($load['litros'] ?? 0),
                $load['importe'] ?? null,
            )] = true;
        }

        $seenReceipts = [];
        $seenComposites = [];
        $planned = [];
        $summary = [
            'total' => 0,
            'importable' => 0,
            'duplicate' => 0,
            'excluded' => 0,
            'excluded_plate' => 0,
            'excluded_date' => 0,
            'invalid' => 0,
            'liters' => 0.0,
            'amount' => 0.0,
        ];

        foreach ($rows as $row) {
            $summary['total']++;
            $errors = $row->errors;
            $date = $row->date;
            $product = trim($row->product);
            $destination = TripFuelDestination::fromReportProduct($product);
            $currency = strtoupper(trim($row->currency));

            if ($date === null) {
                $this->addError($errors, 'La fecha no es válida.');
            }
            if ($row->plate === '') {
                $this->addError($errors, 'Falta la patente del camión.');
            }
            if ($row->liters <= 0) {
                $this->addError($errors, 'Los litros deben ser mayores que cero.');
            }
            if ($row->amount < 0) {
                $this->addError($errors, 'El importe no puede ser negativo.');
            }
            if ($currency === '') {
                $this->addError($errors, 'Falta la divisa de la carga.');
            } elseif ($currency !== 'ARS') {
                $this->addError($errors, "La carga está en {$currency}; importala a mano en pesos.");
            }
            if ($destination === null) {
                $this->addError($errors, 'No se reconoce el producto «' . $product . '». Tiene que ser gasoil o urea.');
            }

            $status = self::IMPORTABLE;
            $reason = '';
            if ($errors !== []) {
                $status = self::INVALID;
                $reason = implode(' ', $errors);
                $summary['invalid']++;
            } elseif ($tripPlate !== '' && $row->plate !== $tripPlate) {
                $status = self::EXCLUDED;
                $reason = "Es de otro camión ({$row->plate}), no del camión del viaje ({$tripPlate}).";
                $summary['excluded']++;
                $summary['excluded_plate']++;
            } elseif ($date < $from || $date > $to) {
                $status = self::EXCLUDED;
                $reason = 'La fecha ' . $date->format('d/m/Y H:i') . ' está fuera del viaje ('
                    . $from->format('d/m/Y') . ' a ' . $to->format('d/m/Y') . ').';
                $summary['excluded']++;
                $summary['excluded_date']++;
            } else {
                $receiptKey = $row->receiptIsUnique ? $this->normalizeKey($row->receipt) : '';
                $composite = $this->compositeKey($date->format('Y-m-d H:i:s'), $row->liters, $row->amount);
                $duplicate = ($receiptKey !== ''
                        && (isset($existingReceipts[$receiptKey]) || isset($seenReceipts[$receiptKey])))
                    || isset($existingComposites[$composite])
                    || isset($seenComposites[$composite]);

                if ($receiptKey !== '') {
                    $seenReceipts[$receiptKey] = true;
                }
                $seenComposites[$composite] = true;

                if ($duplicate) {
                    $status = self::DUPLICATE;
                    $reason = 'Ya hay una carga con el mismo comprobante o los mismos datos en este viaje.';
                    $summary['duplicate']++;
                } else {
                    $summary['importable']++;
                    $summary['liters'] += $row->liters;
                    $summary['amount'] += $row->amount;
                }
            }

            $planned[] = [
                'linea' => $row->line,
                'fecha' => $date?->format('d/m/Y H:i'),
                'fecha_iso' => $date?->format('Y-m-d H:i:s'),
                'litros' => round($row->liters, 2),
                // El total YER puede traer fracciones de centavo por el
                // precio por litro; se conservan cuatro decimales como en la
                // tabla de cargas.
                'importe' => round($row->amount, 4),
                'moneda' => $currency === '' ? 'ARS' : $currency,
                'estacion' => $row->station,
                'comprobante' => $row->receipt,
                'referencia' => $row->reference,
                'producto' => $product,
                'conductor' => $row->driver,
                'patente' => $row->plate,
                'odometro' => $row->odometer,
                'destino' => $destination?->value,
                'destino_label' => $destination?->label(),
                'estado' => $status,
                'estado_label' => self::STATUS_LABELS[$status] ?? $status,
                'motivo' => $reason,
                'importable' => $status === self::IMPORTABLE,
            ];
        }

        $summary['liters'] = round((float) $summary['liters'], 2);
        $summary['amount'] = round((float) $summary['amount'], 4);

        return [
            'plate' => $tripPlate,
            'range' => [
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'from_label' => $from->format('d/m/Y'),
                'to_label' => $to->format('d/m/Y'),
            ],
            'rows' => $planned,
            'summary' => $summary,
        ];
    }

    /** @param list<string> $errors */
    private function addError(array &$errors, string $error): void
    {
        if (! in_array($error, $errors, true)) {
            $errors[] = $error;
        }
    }

    private function normalizePlate(?string $plate): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $plate))) ?? '';
    }

    private function normalizeKey(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }

    private function compositeKey(string $date, float $liters, mixed $amount): string
    {
        return substr($date, 0, 16)
            . '|' . number_format($liters, 2, '.', '')
            . '|' . ($amount === null ? 'null' : number_format((float) $amount, 2, '.', ''));
    }
}
