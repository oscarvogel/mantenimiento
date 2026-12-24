<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Tools;

use App\Application\Trips\ListDriverAccounts;
use App\Domain\Chatbot\ReadCapability;
use App\Domain\Chatbot\ToolDefinition;

final class TripsCapabilities
{
    /** @return iterable<ToolDefinition> */
    public static function definitions(): iterable
    {
        yield ToolDefinition::read(
            name: 'consultar_cuenta_choferes',
            description: 'Consulta la cuenta corriente de los choferes de la empresa: cuánto se le debe a cada chofer o cuánto debe él, pendientes de pago, viajes abiertos y viajes sin liquidar. Es la tool para preguntas como "cuánto le debemos a Juan", "cuál es la cuenta del chofer X" o "qué choferes tienen saldo pendiente". Si hay un solo chofer que coincide devuelve su saldo, pendientes y enlace; si hay varios devuelve la lista de candidatos con saldo sin elegir ninguno. Si se indica el nombre, filtrar con busqueda.',
            parameters: [
                'busqueda' => [
                    'type' => 'string',
                    'description' => 'Nombre o apellido del chofer para filtrar (opcional)',
                    'required' => false,
                    'maxLength' => 80,
                ],
            ],
            permission: 'viajes.liquidacion_chofer.ver',
            handlerClass: ConsultDriverAccountsTool::class,
            capability: new ReadCapability(
                id: 'VIA-01',
                context: 'Trips',
                title: 'Consultar cuenta corriente de choferes',
                useCase: ListDriverAccounts::class,
                renderer: 'detail',
                resolvers: ['chofer'],
            ),
        );
    }
}
