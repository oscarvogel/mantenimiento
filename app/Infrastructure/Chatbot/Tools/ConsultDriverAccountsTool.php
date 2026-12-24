<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetDriverAccount;
use App\Application\Trips\ListDriverAccounts;
use App\Domain\Chatbot\ToolHandler;

/**
 * Consulta de solo lectura sobre la cuenta corriente del chofer.
 *
 * Usa los mismos casos de uso y el mismo permiso que la pantalla tradicional.
 * No elige un chofer cuando hay varios candidatos: los devuelve para que la
 * persona confirme.
 */
final class ConsultDriverAccountsTool implements ToolHandler
{
    public function __construct(
        private readonly ?ListDriverAccounts $list = null,
        private readonly ?GetDriverAccount $get = null,
        private readonly ?ChatbotEntityLinkBuilder $links = null,
    ) {
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    public function execute(array $args, ActorContext $actor): array
    {
        $search = trim((string) ($args['busqueda'] ?? ''));
        $search = $search === '' ? null : mb_substr($search, 0, 80);
        $links = $this->links ?? new ChatbotEntityLinkBuilder();
        $list = ($this->list ?? service('listDriverAccounts'))->execute($actor, $search, 'todos', 1);
        $total = (int) ($list['pagination']['total'] ?? count($list['rows']));

        if ($total === 0) {
            return [
                'match' => 'none',
                'message' => 'No se encontró ningún chofer en tu alcance con ese nombre.',
                'candidates' => [],
                'links' => $links->driverAccounts(),
            ];
        }

        if ($total > 1) {
            $candidates = [];
            foreach ($list['rows'] as $row) {
                $driverId = (int) $row['id'];
                $candidates[] = [
                    'driver_id' => $driverId,
                    'nombre' => (string) $row['nombre_completo'],
                    'saldo_ars' => round((float) $row['saldo_ars'], 2),
                    'pending_payments_count' => (int) $row['pending_payments_count'],
                    'links' => $links->driverAccount($driverId),
                ];
            }

            return [
                'match' => 'multiple',
                'message' => 'Hay más de un chofer que coincide. Elegí uno de los candidatos para consultar su cuenta.',
                'total' => $total,
                'candidates' => $candidates,
                'links' => $links->driverAccounts(),
            ];
        }

        $driverId = (int) $list['rows'][0]['id'];
        $detail = ($this->get ?? service('getDriverAccount'))->execute($actor, $driverId);
        $pending = [];
        $canViewTrips = $actor->hasPermission('viajes.ver');
        foreach ($detail['pending_payments'] as $payment) {
            $paymentLinks = $canViewTrips ? $links->trip((int) $payment['viaje_id']) : [];
            $pending[] = [
                'viaje_id' => (int) $payment['viaje_id'],
                'viaje_numero' => (int) $payment['viaje_numero'],
                'total_ars' => round((float) $payment['total_ars'], 2),
                'links' => $paymentLinks,
            ];
        }

        return [
            'match' => 'single',
            'driver' => [
                'id' => $driverId,
                'nombre' => (string) $detail['driver']['nombre_completo'],
                'dado_de_baja' => (bool) $detail['driver']['dado_de_baja'],
            ],
            'saldo_ars' => round((float) $detail['current_balance_ars'], 2),
            'pending_payments_count' => count($detail['pending_payments']),
            'pending_payments' => $pending,
            'open_trips_count' => count($detail['open_trips']),
            'unsettled_count' => count($detail['unsettled_trips']),
            'limited_to_branches' => (bool) $detail['limited_to_branches'],
            'links' => $links->driverAccount($driverId) + $links->driverAccounts(),
        ];
    }
}
