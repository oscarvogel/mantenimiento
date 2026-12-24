<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\DriverAccountReadModel;

/**
 * Listado de cuentas corrientes de choferes (etapa 1, solo consulta).
 *
 * Incluye a los choferes con algún viaje asignado o pago en el alcance, también
 * los dados de baja (marcados). Muestra el saldo, pendientes de pago, viajes
 * abiertos, «sin liquidar» y el último pago. Los totales cubren todo lo filtrado,
 * no solo la página visible.
 */
final class ListDriverAccounts
{
    public const PER_PAGE = 25;
    public const BALANCE_FILTERS = ['todos', 'le_debemos', 'nos_debe', 'al_dia'];

    public function __construct(private readonly DriverAccountReadModel $readModel)
    {
    }

    /** @return array<string,mixed> */
    public function execute(
        ActorContext $actor,
        ?string $search = null,
        ?string $balance = null,
        int $page = 1,
    ): array {
        $companyId = DriverAccountAccess::company($actor);
        $branchIds = DriverAccountAccess::branches($actor);
        $limited = $branchIds !== null;
        $search = $search === null ? null : (trim($search) === '' ? null : mb_substr(trim($search), 0, 80));
        $balance = $balance === null ? 'todos' : strtolower(trim($balance));
        if (! in_array($balance, self::BALANCE_FILTERS, true)) {
            $balance = 'todos';
        }
        $page = max(1, $page);

        if ($branchIds === []) {
            return $this->payload($search, $balance, [], 0.0, 0.0, $page, $limited);
        }

        $data = $this->readModel->load($companyId, $branchIds);
        $accounts = DriverAccountLedger::build($data, $actor->hasPermission('viajes.ver'));

        $needle = $search === null ? [] : self::searchTokens($search);
        $filtered = [];
        foreach ($accounts as $account) {
            $driver = $account['driver'];
            if ($needle !== []) {
                $haystack = ' ' . implode(' ', self::searchTokens((string) $driver['nombre_completo'])) . ' ';
                $matches = true;
                foreach ($needle as $token) {
                    if (! str_contains($haystack, $token)) {
                        $matches = false;
                        break;
                    }
                }
                if (! $matches) {
                    continue;
                }
            }
            $balanceValue = (float) $account['saldo_ars'];
            if ($balance === 'le_debemos' && $balanceValue <= 0.005) {
                continue;
            }
            if ($balance === 'nos_debe' && $balanceValue >= -0.005) {
                continue;
            }
            if ($balance === 'al_dia' && abs($balanceValue) > 0.005) {
                continue;
            }
            $filtered[] = $account;
        }

        usort($filtered, static function (array $a, array $b): int {
            $byBalance = $b['saldo_ars'] <=> $a['saldo_ars'];
            if ($byBalance !== 0) {
                return $byBalance;
            }
            $byName = strcmp(
                mb_strtolower((string) $a['driver']['nombre_completo'], 'UTF-8'),
                mb_strtolower((string) $b['driver']['nombre_completo'], 'UTF-8'),
            );

            return $byName !== 0 ? $byName : $a['driver']['id'] <=> $b['driver']['id'];
        });

        $weOwe = 0.0;
        $theyOwe = 0.0;
        foreach ($filtered as $account) {
            $value = (float) $account['saldo_ars'];
            if ($value > 0) {
                $weOwe += $value;
            } elseif ($value < 0) {
                $theyOwe += -$value;
            }
        }
        $weOwe = round($weOwe, 2);
        $theyOwe = round($theyOwe, 2);

        $total = count($filtered);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $slice = array_slice($filtered, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $rows = array_map(static fn (array $account): array => [
            'id' => $account['driver']['id'],
            'nombre' => $account['driver']['nombre'],
            'apellido' => $account['driver']['apellido'],
            'nombre_completo' => $account['driver']['nombre_completo'],
            'documento' => $account['driver']['documento'],
            'legajo' => $account['driver']['legajo'],
            'activo' => $account['driver']['activo'],
            'dado_de_baja' => $account['driver']['dado_de_baja'],
            'fecha_baja' => $account['driver']['fecha_baja'],
            'saldo_ars' => round((float) $account['saldo_ars'], 2),
            'pending_payments_count' => count($account['pending_payments']),
            'open_trips_count' => count($account['open_trips']),
            'unsettled_count' => count($account['unsettled_trips']),
            'last_payment_at' => $account['last_payment_at'],
            'last_payment_ars' => $account['last_payment_ars'],
        ], $slice);

        return $this->payload($search, $balance, $rows, $weOwe, $theyOwe, $page, $limited, $total, $pages);
    }

    /**
     * Busca sin distinguir mayúsculas ni acentos, con las palabras en cualquier
     * orden. No requiere intl: la normalización se hace con mbstring y strtr.
     *
     * @return list<string>
     */
    private static function searchTokens(string $value): array
    {
        $folded = strtr(mb_strtolower($value, 'UTF-8'), [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n', 'ç' => 'c',
        ]);
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $folded) ?? $folded;
        $parts = preg_split('/\s+/u', trim($clean), -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [] : $parts;
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function payload(
        ?string $search,
        string $balance,
        array $rows,
        float $weOwe,
        float $theyOwe,
        int $page,
        bool $limited,
        ?int $total = null,
        int $pages = 1,
    ): array {
        $total ??= count($rows);
        $pages = max(1, $pages);
        $page = max(1, min($page, $pages));

        return [
            'search' => $search,
            'balance' => $balance,
            'rows' => $rows,
            'totals' => [
                'we_owe_ars' => $weOwe,
                'they_owe_ars' => $theyOwe,
            ],
            'pagination' => [
                'page' => $page,
                'perPage' => self::PER_PAGE,
                'total' => $total,
                'pages' => $pages,
                'from' => $total === 0 ? 0 : (($page - 1) * self::PER_PAGE) + 1,
                'to' => min($page * self::PER_PAGE, $total),
            ],
            'limited_to_branches' => $limited,
        ];
    }
}
