<?php

declare(strict_types=1);

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

final class FacturacionReconciliarPendientes extends BaseCommand
{
    use OpcionLegible;

    protected $group       = 'Mantenimiento';
    protected $name        = 'facturacion:reconciliar-pendientes';
    protected $description = 'Consulta el estado de los comprobantes PENDIENTE ante ARCA sin reemitirlos.';
    protected $usage       = 'facturacion:reconciliar-pendientes [--minutos 10] [--empresa 4]';
    protected $arguments   = [];
    protected $options     = [
        '--minutos' => 'Antigüedad mínima en minutos de un comprobante PENDIENTE. Por defecto 10.',
        '--empresa' => 'Id de la empresa a reconciliar. Opcional; por defecto se revisan todas.',
    ];

    public function run(array $params): int
    {
        $minutosValor = $this->opcion($params, 'minutos');
        if ($minutosValor === null) {
            $minutos = (int) env('facturacion.reconciliacionMinutos', 10);
        } elseif (preg_match('/^\d+$/', $minutosValor) === 1) {
            $minutos = (int) $minutosValor;
        } else {
            CLI::error('--minutos debe ser un número entero mayor o igual a 1.');

            return EXIT_ERROR;
        }

        if ($minutos < 1) {
            CLI::error('--minutos debe ser un número entero mayor o igual a 1.');

            return EXIT_ERROR;
        }

        $empresaValor = $this->opcion($params, 'empresa');
        $empresaId = null;
        if ($empresaValor !== null) {
            if (preg_match('/^\d+$/', $empresaValor) !== 1 || (int) $empresaValor <= 0) {
                CLI::error('--empresa debe ser un número entero mayor a 0.');

                return EXIT_ERROR;
            }

            $empresaId = (int) $empresaValor;
        }

        try {
            $resultado = service('reconciliarComprobantesPendientes')->execute($minutos, $empresaId);
        } catch (Throwable $exception) {
            CLI::error('No se pudo reconciliar comprobantes pendientes (' . $exception::class . ').');

            return EXIT_ERROR;
        }

        CLI::write((string) json_encode($resultado, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return EXIT_SUCCESS;
    }
}
