<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Chatbot\Confirmation\RegisterReadingCapability;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ToolDefinition;

/**
 * Registro separado de herramientas de escritura del agente.
 *
 * No se mezcla con StaticToolRegistry: ese registro y el catálogo de lecturas
 * (ReadToolPolicy, ReadCapabilitySelector y ReadCapabilityManifest) siguen
 * admitiendo únicamente herramientas de lectura. Una escritura solo se ofrece
 * al modelo cuando el interruptor ai.agentWritesEnabled está encendido.
 */
final class AgentWriteCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::write(
            name: RegisterReadingCapability::NAME,
            description: 'Propone registrar una lectura nueva de kilometraje y/o horómetro para un equipo ya resuelto con buscar_equipo. No guarda la lectura: el servidor arma una vista previa y el usuario debe confirmarla. Usala solo cuando el usuario pida cargar o registrar una lectura; para consultar la última lectura usá consultar_ultima_lectura.',
            parameters: [
                'equipment_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'ID interno del equipo previamente resuelto con buscar_equipo',
                ],
                'kilometers' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'required' => false,
                    'description' => 'Kilometraje total que marca el odómetro, como entero sin puntos ni unidades',
                ],
                'hours' => [
                    'type' => 'string',
                    'maxLength' => 20,
                    'required' => false,
                    'description' => 'Horómetro total en horas, con un decimal como máximo (por ejemplo 1234.5 o 1234,5)',
                ],
                'date' => [
                    'type' => 'string',
                    'format' => 'date',
                    'maxLength' => 10,
                    'required' => false,
                    'description' => 'Fecha de la lectura en formato YYYY-MM-DD. Si se omite, es el momento actual; un día anterior se registra a las 12:00.',
                ],
            ],
            permission: RegisterReadingCapability::PERMISSION,
            confirmationRequired: true,
        );
    }

    /** @return list<ToolDefinition> */
    public static function availableFor(ActorContext $actor): array
    {
        if ($actor->isSuperAdmin() || ($actor->companyId() ?? 0) <= 0 || ! $actor->hasPermission('chatbot.usar')) {
            return [];
        }

        return array_values(array_filter(
            iterator_to_array(self::definitions(), false),
            static fn (ToolDefinition $tool): bool => $tool->isWrite && $actor->hasPermission($tool->permission),
        ));
    }
}
