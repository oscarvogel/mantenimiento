<?php

declare(strict_types=1);

namespace App\Application\Chatbot;

use App\Application\Chatbot\Port\EntityLookup;
use App\Application\Identity\ActorContext;
use DomainException;
use InvalidArgumentException;

final class ResolveEntity
{
    private const LIMIT = 8;
    private const PERMISSIONS = [
        'equipo' => 'equipos.ver',
        'chofer' => 'empleados.ver',
        'cliente' => 'viajes.maestros.ver',
        'viaje' => 'viajes.ver',
        'ot' => 'ordenes.ver',
        'lectura' => 'lecturas.ver',
        'plan' => 'planes.ver',
        'neumatico' => 'neumaticos.ver',
        'comprobante' => 'facturacion.ver',
    ];

    public function __construct(private readonly EntityLookup $lookup)
    {
    }

    /** @return list<string> */
    public static function availableTypes(ActorContext $actor): array
    {
        if ($actor->isSuperAdmin() || ! $actor->hasPermission('chatbot.usar')) {
            return [];
        }

        return array_keys(array_filter(self::PERMISSIONS, $actor->hasPermission(...)));
    }

    public function handle(ActorContext $actor, string $type, string $query): array
    {
        $query = trim($query);
        if (! isset(self::PERMISSIONS[$type]) || ! preg_match('/^(?:#[1-9][0-9]{0,17}|(?!#)[^%_\p{C}]{2,80})$/uD', $query)) {
            throw new InvalidArgumentException('Escribí una referencia de 2 a 80 caracteres o un ID como #123.');
        }
        if (! in_array($type, self::availableTypes($actor), true)) {
            throw new DomainException('No tenés permiso para consultar estos registros.');
        }

        $rows = $this->lookup->search($actor, $type, $query, self::LIMIT + 1);
        $unique = count($rows) === 1 && $rows[0]['exact'];

        return [
            'status' => $rows === [] ? 'none' : ($unique ? 'unique' : 'ambiguous'),
            'candidates' => array_map(
                static fn (array $row): array => ['id' => $row['id'], 'label' => $row['label']],
                array_slice($rows, 0, self::LIMIT),
            ),
            'has_more' => count($rows) > self::LIMIT,
        ];
    }
}
