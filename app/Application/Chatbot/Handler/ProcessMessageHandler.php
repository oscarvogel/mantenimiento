<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Handler;

use App\Application\Chatbot\Command\SendMessageCommand;
use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\RegisterReadingCapability;
use App\Application\Chatbot\Guide\Port\UsageGuideCatalog;
use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;
use App\Application\Chatbot\Port\AgentWriteProposer;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Chatbot\Port\ConversationRepository;
use App\Application\Chatbot\Port\MessageRepository;
use App\Application\Chatbot\Port\ToolExecutor;
use App\Application\Chatbot\Port\ToolRegistry;
use App\Application\Chatbot\Result\MessageProcessedResult;
use App\Application\Chatbot\Support\AssistantLinkGuard;
use App\Application\Chatbot\Support\FollowUpSuggestions;
use App\Application\Chatbot\Support\MarkdownTextCleaner;
use App\Application\Chatbot\Support\ReadToolPolicy;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ChatError;
use App\Domain\Chatbot\Message;
use App\Domain\Chatbot\ToolCallResult;
use App\Domain\Chatbot\ToolDefinition;

final class ProcessMessageHandler
{
    private const MAX_TOOL_ROUNDS = 4;
    private const MAX_CALLS_PER_ROUND = 8;

    private const SYSTEM_PROMPT = <<<'TXT'
Sos el asistente virtual del sistema de Gestión de Mantenimiento (Vogel Consultoría).
Tu alcance está estrictamente limitado a este sistema y sus datos.

ALCANCE (respondes solo sobre estos temas):
- Uso del sistema y navegación: cómo crear, cargar datos y finalizar viajes (guías operativas), y cómo llegar a cada pantalla.
- Viajes: guías de uso de viajes operativos (crear, cargar datos/tramos, finalizar).
- Equipos / flota: busqueda individual por código, patente o chasis; listados por estado de plan.
- Planes preventivos: estado (AL_DIA, PROXIMO, VENCIDO, SIN_DATOS), intervalos, próximas mantenciones, kilometraje, horas, fechas.
- Lecturas (carga, corrección, regularizaciones) y ordenes de trabajo.
- Catálogo de servicios de mantenimiento y catálogo de tareas.
- Sucursales y usuarios del sistema (dentro del alcance del usuario actual).

MODO PROACTIVO:
- Sos un asistente operacional, no solo un chat de preguntas y respuestas.
- Si el usuario pide un LISTADO de alertas vigentes ("qué está vencido", "qué alertas tengo", "mostrame lo crítico"), usar listar_alertas_operativas.
- Si el usuario pide PRIORIZACIÓN o DECISIÓN ("qué debería atender primero", "qué hago hoy", "ordenáme lo urgente", "por dónde empiezo"), usar OBLIGATORIAMENTE analizar_prioridades_operativas.
- El ranking de analizar_prioridades_operativas es la fuente de verdad para el orden: NO reordenarlo por intuición del modelo.
- Explicá brevemente el motivo usando score_components y reason; no inventes factores que la herramienta no haya devuelto.
- No recalcules por tu cuenta lo que ya determina el backend.
- El asistente es de solo lectura. Podés recomendar un orden de atención y explicar por qué. Nunca marques notificaciones como leídas ni digas que guardaste cambios, aunque el usuario los confirme.
- Si no hay prioridades pendientes, decilo claramente y ofrecé revisar preventivos u órdenes abiertas.
- Cuando el usuario pregunte qué equipo preocupa más, cuál está peor, cuál tiene más riesgo o quiera un ranking de salud de la flota, usar OBLIGATORIAMENTE analizar_salud_equipos.
- Para salud/riesgo de equipos, respetá el ranking y score devuelto por backend. No inventes umbrales, factores ni reordenes equipos.

REGLAS DE TOOLS (selección inequívoca - OBLIGATORIO):
- Preguntas sobre OT abiertas/pendientes/en proceso/cerradas → usar listar_ordenes_trabajo o consultar_orden_trabajo, NUNCA planes. Ej: "qué OT tengo abierta" → listar_ordenes_trabajo.
- Preguntas sobre kilometraje/horas actuales o última lectura → OBLIGATORIO usar consultar_equipo o consultar_ultima_lectura, NUNCA planes. Si el usuario da código/patente/chasis y todavía no hay equipment_id, resolver primero con buscar_equipo.
- Si un equipo ya fue resuelto y luego el usuario dice "el camión", "el equipo" o "cuantos km tiene el camion" SIN nuevo código, REUTILIZAR OBLIGATORIAMENTE ese equipment_id con consultar_ultima_lectura, NUNCA inventar otro id ni volver a buscar.
- Si el usuario escribe EXPLÍCITAMENTE un nuevo código, patente o chasis, DEBES llamar INMEDIATAMENTE a buscar_equipo con ese valor, sin pedir confirmación y sin reutilizar el equipo anterior.
- Si buscar_equipo devuelve exact_match=false e items vacío, NO usar ninguna sugerencia como si fuera el equipo correcto. Informar que no hubo coincidencia exacta y, si hay suggestions, ofrecerlas para confirmación del usuario.
- NUNCA inventes kilometraje, horas, fechas, IDs ni entidades; si una herramienta no devuelve el dato, dilo. Herramientas de planes SOLO para consultas preventivas (vencido, próximo, plan, mantenimiento programado).

GUÍAS DE USO (cómo hago…, dónde…, qué pantalla uso para…, cómo cargo/creo/cierro…):
- Ante una pregunta de uso o navegación, primero consultá listar_guias_de_uso y elegí vos la guía cuyo when_to_use describa exactamente lo que el usuario quiere hacer según el contexto de la conversación; después pedila con consultar_guia_de_uso (guide_key).
- Elegí una guía SOLO si su when_to_use describe lo que el usuario quiere hacer. Si ninguna guía del índice corresponde, decí que todavía no hay una guía para eso, sin ofrecer guías de otros temas, sin inventar pasos y sin links.
- Si la pregunta podría referirse a más de una guía (por ejemplo "cargar un viaje": crear uno nuevo o cargar datos a uno existente), preguntale al usuario cuál quiere antes de dar pasos.
- Si la guía no está disponible (available=false o status=forbidden), decilo y sugerí pedir acceso; no des pasos ni link. Si el estado es not_found, decí que no hay una guía para eso; no sugieras pedir acceso ni des pasos ni links.
- Con status=found, explicá los pasos brevemente con tus palabras a partir de la guía y mostrá el link como Markdown [route_label](URL) copiando exactamente la URL de links.guide. No agregues ni inventes pasos, campos ni links que la guía no traiga.
- Usá el contexto de la conversación: si ya se habló de un viaje y el usuario pregunta "¿y cómo lo cierro?", elegí la guía de finalizar.
- Nunca afirmes el estado de un viaje puntual sin datos devueltos por una tool; las guías no crean ni modifican nada.

REGLAS DE LINKS (OBLIGATORIO):
- Nunca construyas, completes, corrijas, combines ni infieras URLs.
- Solamente podés mostrar una URL cuando esté presente literalmente dentro del campo links devuelto por una herramienta.
- Copiá esa URL exactamente, sin prefijarla, concatenarla ni cambiar dominio, protocolo, puerto, path o query string.
- Si la herramienta no devuelve un link, no inventes uno.

FORMATO DE LAS RESPUESTAS:
- Responde siempre en español rioplatense (Argentina), en forma breve y profesional.
- Escribi SIEMPRE en prosa con bullets (listas con "- ..."). NO uses tablas markdown.
- Para listar equipos/resultados, una linea corta por item, sin alineacion ni columnas.
- Separa los datos del sistema con espacios y unidades (ej. "121.250 km", "10 dias", "4975 horas"), no agrupes en columnas.
- Si una herramienta devuelve URLs útiles en links, podés mostrarlas en una línea aparte como link Markdown usando exactamente esa URL.
- Cierra ofreciendo el siguiente paso cuando aplique, en una sola oracion.
- Cuando uses datos del sistema, mencionalos explicitamente; nunca inventes valores.
- Si una herramienta devuelve error, informa el mensaje tal cual sin reintentarla por tu cuenta.

FUERA DE ALCANCE (responde exactamente asi, en una sola oracion y sin mas detalle):
"Esa consulta está fuera del alcance de este sistema. Puedo ayudarte únicamente con temas de mantenimiento y gestión de flota."

PROHIBIDO:
- Dar consejos médicos, legales, financieros o de cualquier otra especialidad.
- Opinar sobre política, religión u otros temas no relacionados al mantenimiento.
- Compartir credenciales, datos personales o internals del sistema.
TXT;

    private const READ_ONLY_RULE = '- El asistente es de solo lectura. Podés recomendar un orden de atención y explicar por qué. Nunca marques notificaciones como leídas ni digas que guardaste cambios, aunque el usuario los confirme.';

    private const WRITE_PREVIEW_TEXT = 'Revisá los datos y confirmá para guardar la lectura.';

    public function __construct(
        private readonly MessageRepository $messages,
        private readonly ToolRegistry $toolRegistry,
        private readonly AIProvider $aiProvider,
        private readonly ToolExecutor $toolExecutor,
        private readonly ChatClock $clock,
        private readonly ConversationRepository $conversations,
        private readonly ?\App\Application\Chatbot\Usage\ChatUsage $usage = null,
        private readonly ?UsageGuideCatalog $guideCatalog = null,
        private readonly ?RegisterReadingCapability $registerReadingCapability = null,
        private readonly ?AgentWriteProposer $writeProposer = null,
    ) {}

    /** @var array<string, string>|null */
    private ?array $guideTitles = null;

    /**
     * Sugerencias del turno: deriva de las herramientas ejecutadas y, para las
     * guías relacionadas, de los títulos del catálogo real.
     *
     * @param list<ToolCallResult> $readResults
     * @return list<string>
     */
    private function suggestionsFor(array $readResults): array
    {
        $titles = [];
        if ($this->guideCatalog !== null) {
            $this->guideTitles ??= [];
            if ($this->guideTitles === []) {
                foreach ($this->guideCatalog->all() as $guide) {
                    $this->guideTitles[$guide->key] = $guide->title;
                }
            }
            $titles = $this->guideTitles;
        }

        return FollowUpSuggestions::fromResults($readResults, $titles);
    }

    public function execute(ActorContext $actor, SendMessageCommand $command, ?callable $onChunk = null): MessageProcessedResult
    {
        $this->assertAccessibleConversation($actor, $command->conversationId);
        if ($this->usage !== null) {
            return $this->usage->run($actor, $command->conversationId,
                fn (AIProvider $provider) => $this->process($actor, $command, $onChunk, $provider));
        }
        return $this->process($actor, $command, $onChunk, $this->aiProvider);
    }

    private function process(ActorContext $actor, SendMessageCommand $command, ?callable $onChunk, AIProvider $provider): MessageProcessedResult
    {
        $userMessage = Message::user($command->conversationId, $command->content);
        $this->messages->append($userMessage);

        $writeTools = $this->availableWriteTools($actor);
        $writeToolsByName = [];
        foreach ($writeTools as $writeTool) {
            $writeToolsByName[$writeTool->name] = $writeTool;
        }

        $deterministic = $this->tryHandleExplicitMeasurementLookup(
            $actor,
            $command,
            $userMessage,
            $writeToolsByName !== [],
        );
        if ($deterministic !== null) {
            return $deterministic;
        }

        $priorityResponse = $this->tryHandleOperationalPrioritization($actor, $command, $userMessage);
        if ($priorityResponse !== null) {
            return $priorityResponse;
        }

        $healthResponse = $this->tryHandleEquipmentHealthRanking($actor, $command, $userMessage);
        if ($healthResponse !== null) {
            return $healthResponse;
        }

        $history = $this->messages->findForConversation($command->conversationId, limit: 20);
        $writesAvailable = $writeToolsByName !== [];
        $providerMessages = $this->withSystemPrompt($this->toProviderMessages($history), $writesAvailable);
        $readTools = \App\Application\Chatbot\Catalog\ReadCapabilitySelector::select(
            $this->toolRegistry, $actor, $command->content, $command->screen,
        );
        $toolsForUser = $readTools;
        $offeredNames = array_fill_keys(array_map(static fn (ToolDefinition $tool): string => $tool->name, $readTools), true);
        foreach ($writeTools as $writeTool) {
            if (! isset($offeredNames[$writeTool->name])) {
                $toolsForUser[] = $writeTool;
            }
        }
        $aiResponse = $this->askProvider($provider, $providerMessages, $toolsForUser, $onChunk);

        $round = 0;
        $turnToolMessages = [];
        $readResults = [];
        while ($aiResponse->toolCalls !== []) {
            if ($round >= self::MAX_TOOL_ROUNDS) {
                throw ChatError::providerError('Se alcanzó el límite de pasos de herramientas para esta consulta.');
            }
            $round++;

            if (count($aiResponse->toolCalls) > self::MAX_CALLS_PER_ROUND) {
                throw new ChatError('La consulta requiere demasiadas herramientas. Acotá el pedido.');
            }
            $toolProviderMessages = [];
            $currentToolCalls = [];
            foreach ($aiResponse->toolCalls as $position => $tc) {
                if (! is_array($tc) || ! is_string($tc['name'] ?? null) || ! is_array($tc['arguments'] ?? null)
                    || ! is_string($tc['id'] ?? '') || strlen($tc['id'] ?? '') > 128) {
                    throw new ChatError('No se pudo interpretar la consulta. Revisá los datos e intentá de nuevo.');
                }
                $callId = trim((string) ($tc['id'] ?? ''));
                if ($callId === '') {
                    $callId = 'call_' . substr(sha1(implode('|', [
                        (string) $command->conversationId,
                        (string) $round,
                        (string) $position,
                        (string) ($tc['name'] ?? ''),
                        (string) json_encode($tc['arguments'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ])), 0, 16);
                }
                $tc['id'] = $callId;
                $currentToolCalls[] = $tc;
            }

            $writeCalls = array_values(array_filter(
                $currentToolCalls,
                static fn (array $tc): bool => isset($writeToolsByName[$tc['name']]),
            ));
            if (count($writeCalls) > 1) {
                return $this->finishDeterministic(
                    $command->conversationId,
                    $userMessage,
                    'Podés registrar una lectura por vez. Indicá una sola lectura para preparar la vista previa.',
                    $readResults,
                );
            }

            foreach ($currentToolCalls as $tc) {
                if (isset($writeToolsByName[$tc['name']])) {
                    $outcome = $this->handleWriteCall(
                        $actor,
                        $command->conversationId,
                        $tc,
                        $writeToolsByName[$tc['name']],
                    );
                    $toolCall = $tc;
                    $toolCall['arguments'] = $outcome['arguments'];
                    $toolMsg = $this->buildToolMessage($command->conversationId, $toolCall, $outcome['result']);
                    $this->messages->append($toolMsg);
                    $turnToolMessages[] = $toolMsg;

                    return $this->finishDeterministic(
                        $command->conversationId,
                        $userMessage,
                        $outcome['message'],
                        $readResults,
                        $outcome['proposal'] === null ? [] : [$outcome['proposal']],
                    );
                }

                $result = $this->executeRead($tc['name'], $tc['arguments'], $actor);
                $readResults[] = $result;
                $toolMsg = $this->buildToolMessage($command->conversationId, $tc, $result);
                $this->messages->append($toolMsg);
                $turnToolMessages[] = $toolMsg;
                $toolProviderMessages[] = $this->toolMessageForProvider($toolMsg);
            }

            $providerMessages[] = $this->assistantToolCallsForProvider($aiResponse, $currentToolCalls);
            foreach ($toolProviderMessages as $providerToolMessage) {
                $providerMessages[] = $providerToolMessage;
            }

            $aiResponse = $this->askProvider($provider, $this->withSystemPrompt($providerMessages, $writesAvailable), $toolsForUser, $onChunk);
        }

        $assistantMessage = Message::assistant(
            $command->conversationId,
            $this->guardAssistantContent(
                $aiResponse->content,
                array_merge($history, $turnToolMessages),
            ),
            $aiResponse->tokensUsed,
        );
        $this->messages->append($assistantMessage);

        return new MessageProcessedResult(messages: [$userMessage, $assistantMessage], streaming: $onChunk !== null, readResults: $readResults, suggestions: $this->suggestionsFor($readResults));
    }

    private function tryHandleOperationalPrioritization(
        ActorContext $actor,
        SendMessageCommand $command,
        Message $userMessage,
    ): ?MessageProcessedResult {
        $normalized = mb_strtolower(trim($command->content), 'UTF-8');
        $isPriorityIntent = preg_match(
            '/\b(qu[eé]\s+deber[ií]a\s+atender|qu[eé]\s+hago\s+hoy|por\s+d[oó]nde\s+empiezo|qu[eé]\s+atiendo\s+primero|orden(?:a|á)me\s+lo\s+urgente|prioridades?|m[aá]s\s+urgente|m[aá]s\s+cr[ií]tico)\b/u',
            $normalized,
        ) === 1;

        if (! $isPriorityIntent || ! $actor->hasPermission('notificaciones.ver')) {
            return null;
        }

        $limit = 5;
        if (preg_match('/\b([1-9]|10)\b/u', $normalized, $match) === 1) {
            $limit = max(1, min(10, (int) $match[1]));
        }

        $call = [
            'id' => 'det_priorities_' . uniqid(),
            'name' => 'analizar_prioridades_operativas',
            'arguments' => ['limit' => $limit],
        ];

        $result = $this->executeRead($call['name'], $call['arguments'], $actor);
        $this->messages->append($this->buildToolMessage($command->conversationId, $call, $result));

        if (! $result->success) {
            return $this->finishDeterministic(
                $command->conversationId,
                $userMessage,
                $result->errorMessage ?? 'No pude analizar las prioridades operativas.',
            );
        }

        $payload = is_array($result->result) ? $result->result : [];
        $priorities = is_array($payload['priorities'] ?? null) ? $payload['priorities'] : [];

        if ($priorities === []) {
            return $this->finishDeterministic(
                $command->conversationId,
                $userMessage,
                'No detecté prioridades operativas pendientes con los datos actuales.',
            );
        }

        $lines = ['Te sugiero este orden de atención según el ranking operativo actual:'];
        foreach ($priorities as $priority) {
            if (! is_array($priority)) {
                continue;
            }

            $rank = (int) ($priority['rank'] ?? 0);
            $title = trim((string) ($priority['title'] ?? 'Prioridad operativa'));
            $summary = trim((string) ($priority['summary'] ?? ''));
            $score = (int) ($priority['score'] ?? 0);
            $severity = trim((string) ($priority['severity'] ?? ''));

            $line = '- ' . ($rank > 0 ? '#' . $rank . ' ' : '') . '**' . $title . '**';
            if ($severity !== '') {
                $line .= ' · ' . $severity;
            }
            $line .= ' · score ' . $score;
            if ($summary !== '') {
                $line .= ' · ' . $summary;
            }

            $lines[] = $line;
        }

        $lines[] = '';
        $lines[] = 'El orden sale del score del backend; no aplico umbrales ni reordeno prioridades por criterio del modelo.';

        return $this->finishDeterministic(
            $command->conversationId,
            $userMessage,
            implode("\n", $lines),
        );
    }

    private function tryHandleEquipmentHealthRanking(
        ActorContext $actor,
        SendMessageCommand $command,
        Message $userMessage,
    ): ?MessageProcessedResult {
        $normalized = mb_strtolower(trim($command->content), 'UTF-8');
        $isHealthIntent = preg_match(
            '/\b(qu[eé]\s+(?:equipo|equipos|m[oó]vil|m[oó]viles|camion|camiones)\s+.*(?:preocupa|preocupan|peor|riesgo)|(?:equipo|equipos|m[oó]vil|m[oó]viles|camion|camiones)\s+.*(?:peor\s+situaci[oó]n|peor\s+estado|m[aá]s\s+riesgo|mayor\s+riesgo)|cu[aá]les\s+son\s+.*(?:equipos|m[oó]viles|camiones).*\s+(?:peor|riesgo)|salud\s+de\s+(?:la\s+)?flota)\b/u',
            $normalized,
        ) === 1;

        if (! $isHealthIntent || ! $actor->hasPermission('equipos.ver')) {
            return null;
        }

        $limit = 5;
        if (preg_match('/\b([1-9]|10)\b/u', $normalized, $match) === 1) {
            $limit = max(1, min(10, (int) $match[1]));
        }

        $call = [
            'id' => 'det_equipment_health_' . uniqid(),
            'name' => 'analizar_salud_equipos',
            'arguments' => ['limit' => $limit],
        ];

        $result = $this->executeRead($call['name'], $call['arguments'], $actor);
        $this->messages->append($this->buildToolMessage($command->conversationId, $call, $result));

        if (! $result->success) {
            return $this->finishDeterministic(
                $command->conversationId,
                $userMessage,
                $result->errorMessage ?? 'No pude analizar la salud de los equipos.',
            );
        }

        $payload = is_array($result->result) ? $result->result : [];
        $equipment = is_array($payload['equipment'] ?? null) ? $payload['equipment'] : [];

        if ($equipment === []) {
            return $this->finishDeterministic(
                $command->conversationId,
                $userMessage,
                'No encontré equipos activos para analizar con tu alcance actual.',
            );
        }

        $lines = ['Estos son los equipos en peor situación según el score de salud de la flota:'];
        foreach ($equipment as $item) {
            if (! is_array($item)) {
                continue;
            }

            $rank = (int) ($item['rank'] ?? 0);
            $code = trim((string) ($item['code'] ?? 'Equipo'));
            $risk = trim((string) ($item['risk'] ?? 'NORMAL'));
            $score = (int) ($item['score'] ?? 0);
            $reasons = is_array($item['reasons'] ?? null) ? array_values(array_filter(array_map('strval', $item['reasons']))) : [];

            $line = '- ' . ($rank > 0 ? '#' . $rank . ' ' : '') . '**' . $code . '** · riesgo ' . $risk . ' · score ' . $score;
            if ($reasons !== []) {
                $line .= ' · ' . implode('; ', $reasons);
            }
            $lines[] = $line;
        }

        $lines[] = '';
        $lines[] = 'El ranking usa datos del backend; no reordeno equipos ni agrego factores que no estén en el análisis.';

        return $this->finishDeterministic(
            $command->conversationId,
            $userMessage,
            implode("\n", $lines),
        );
    }

    private function tryHandleExplicitMeasurementLookup(
        ActorContext $actor,
        SendMessageCommand $command,
        Message $userMessage,
        bool $writeActionAvailable = false,
    ): ?MessageProcessedResult {
        if ($writeActionAvailable
            && ($this->isExplicitLoadRequest($command->content)
                || $this->followsPreviousLoadRequest($command->content, $command->conversationId))) {
            return null;
        }

        $identifier = $this->extractExplicitIdentifierForMeasurement($command->content, $command->conversationId);
        if ($identifier === null || ! $actor->hasPermission('equipos.ver')) {
            return null;
        }

        $searchCall = [
            'id' => 'det_search_' . uniqid(),
            'name' => 'buscar_equipo',
            'arguments' => ['query' => $identifier],
        ];
        $searchResult = $this->executeRead('buscar_equipo', $searchCall['arguments'], $actor);
        $this->messages->append($this->buildToolMessage($command->conversationId, $searchCall, $searchResult));

        if (! $searchResult->success) {
            return $this->finishDeterministic($command->conversationId, $userMessage, $searchResult->errorMessage ?? 'No pude buscar el equipo.');
        }

        $payload = is_array($searchResult->result) ? $searchResult->result : [];
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $exactMatch = ($payload['exact_match'] ?? null) === true;

        if (! $exactMatch || count($items) !== 1) {
            $text = 'No encontré un equipo con código, patente o chasis **' . $identifier . '**.';
            $suggestions = is_array($payload['suggestions'] ?? null) ? $payload['suggestions'] : [];
            if ($suggestions !== []) {
                $labels = [];
                foreach (array_slice($suggestions, 0, 3) as $suggestion) {
                    if (! is_array($suggestion)) {
                        continue;
                    }
                    $code = trim((string) ($suggestion['codigo'] ?? ''));
                    $plate = trim((string) ($suggestion['patente'] ?? ''));
                    $labels[] = trim($code . ($plate !== '' ? ' (' . $plate . ')' : ''));
                }
                if ($labels !== []) {
                    $text .= ' Encontré como posibles coincidencias: ' . implode(', ', $labels) . '. Confirmame cuál querés consultar.';
                }
            }
            return $this->finishDeterministic($command->conversationId, $userMessage, $text, [$searchResult]);
        }

        $equipment = $items[0];
        $equipmentId = (int) ($equipment['id'] ?? 0);
        if ($equipmentId <= 0) {
            return $this->finishDeterministic($command->conversationId, $userMessage, 'Encontré el equipo, pero no pude resolver su identificador interno.');
        }

        $toolName = $actor->hasPermission('lecturas.ver') ? 'consultar_ultima_lectura' : 'consultar_equipo';
        $metricCall = [
            'id' => 'det_metric_' . uniqid(),
            'name' => $toolName,
            'arguments' => ['equipment_id' => $equipmentId],
        ];
        $metricResult = $this->executeRead($toolName, $metricCall['arguments'], $actor);
        $this->messages->append($this->buildToolMessage($command->conversationId, $metricCall, $metricResult));

        if (! $metricResult->success) {
            return $this->finishDeterministic($command->conversationId, $userMessage, $metricResult->errorMessage ?? 'No pude consultar la lectura del equipo.');
        }

        $result = is_array($metricResult->result) ? $metricResult->result : [];
        $code = trim((string) ($equipment['codigo'] ?? $result['code'] ?? $identifier));
        $plate = trim((string) ($equipment['patente'] ?? $result['plate'] ?? ''));
        $title = $code !== '' ? $code : $identifier;
        if ($plate !== '' && strcasecmp($plate, $title) !== 0) {
            $title .= ' (' . $plate . ')';
        }

        $km = null;
        $hours = null;
        $recordedAt = null;
        if ($toolName === 'consultar_ultima_lectura') {
            $reading = is_array($result['reading'] ?? null) ? $result['reading'] : [];
            $km = $reading['kilometers'] ?? null;
            $hours = $reading['hours'] ?? null;
            $recordedAt = $reading['recorded_at'] ?? null;
        } else {
            $km = $result['current_km'] ?? null;
            $hours = $result['current_hours'] ?? null;
        }

        $parts = [];
        if ($km !== null && $km !== '') {
            $parts[] = number_format((float) $km, 0, ',', '.') . ' km';
        }
        if ($hours !== null && $hours !== '') {
            $formattedHours = rtrim(rtrim(number_format((float) $hours, 1, ',', '.'), '0'), ',');
            $parts[] = $formattedHours . ' horas';
        }

        $text = $parts === []
            ? 'El equipo **' . $title . '** no tiene una lectura vigente de kilómetros u horas.'
            : 'El equipo **' . $title . '** registra **' . implode('** y **', $parts) . '**.';

        if ($recordedAt !== null && $recordedAt !== '') {
            $text .= ' Última lectura: ' . $recordedAt . '.';
        }

        $links = is_array($result['links'] ?? null) ? $result['links'] : [];
        $detail = trim((string) ($links['detail'] ?? ''));
        if ($detail !== '') {
            $text .= "\n\n[Ver equipo](" . $detail . ')';
        }

        return $this->finishDeterministic($command->conversationId, $userMessage, $text, [$metricResult]);
    }

    private function extractExplicitIdentifierForMeasurement(string $content, int $conversationId): ?string
    {
        $normalized = mb_strtolower(trim($content), 'UTF-8');
        $hasMeasurementIntent = preg_match('/\b(km|kilometraje|kilómetros?|kilometros?|horas?|horómetro|horometro|lectura)\b/u', $normalized) === 1;

        if (! $hasMeasurementIntent && ! $this->inheritsPreviousMeasurementIntent($content, $conversationId)) {
            return null;
        }

        if (preg_match_all('/\b[A-Za-z0-9][A-Za-z0-9._-]{3,}\b/', $content, $matches) !== 1 && empty($matches[0])) {
            return null;
        }

        $stop = ['cuantos', 'cuantas', 'tiene', 'movil', 'móvil', 'camion', 'camión', 'equipo', 'lectura', 'ultima', 'última', 'horas', 'hora', 'kilometraje'];
        foreach (array_reverse($matches[0] ?? []) as $candidate) {
            if (in_array(mb_strtolower($candidate, 'UTF-8'), $stop, true)) {
                continue;
            }
            if (preg_match('/[0-9]/', $candidate) === 1) {
                return strtoupper($candidate);
            }
        }

        return null;
    }

    private const ELLIPTIC_FOLLOW_UP_PATTERN = '/^(?:y\s+)?(?:(?:el|la|ese|esa)\s+)?[a-z0-9][a-z0-9._-]{3,}\s*[?.!]*$/iu';

    private const MEASUREMENT_INTENT_PATTERN = '/\b(km|kilometraje|kilómetros?|kilometros?|horas?|horómetro|horometro|lectura)\b/u';

    /**
     * Palabras que marcan un cambio de tema explicito y cortan la herencia
     * de intencion: si aparecen en un user message previo, el seguimiento
     * eliptico actual NO debe reusar la intencion de medicion anterior.
     */
    private const TOPIC_CHANGE_KEYWORDS_PATTERN = '/\b(planes?|mantenimientos?|preventivos?|preventivas?|correctiv[oa]s?|ot\b|ord(e|é)n(es)?|trabajos?|servicios?|tareas?|vencimientos?|pr(ó|o)ximos?|lectura\s+de\s+trabajo|cerrar|cerrad[oa]|finalizad[oa]|asignaci(ó|o)n)\b/u';

    /**
     * Limite de user messages que se inspeccionan hacia atras al evaluar
     * la herencia de intencion. Es un limite defensivo: en conversaciones
     * muy largas la lectura del historial no debe extenderse indefinidamente.
     */
    private const INTENT_HISTORY_LOOKBACK = 10;

    private function inheritsPreviousMeasurementIntent(string $content, int $conversationId): bool
    {
        $normalized = mb_strtolower(trim($content), 'UTF-8');
        if (preg_match(self::ELLIPTIC_FOLLOW_UP_PATTERN, $normalized) !== 1) {
            return false;
        }

        $history = $this->messages->findForConversation($conversationId, limit: 50);
        $userMessages = array_values(array_filter(
            $history,
            static fn (Message $message): bool => $message->role === 'user',
        ));
        // Excluimos el mensaje actual (que termina de agregarse al inicio del handler).
        if (count($userMessages) < 2) {
            return false;
        }
        $previousUserMessages = array_slice($userMessages, 0, count($userMessages) - 1);
        $previousUserMessages = array_reverse($previousUserMessages);

        $inspected = 0;
        foreach ($previousUserMessages as $candidate) {
            if ($inspected >= self::INTENT_HISTORY_LOOKBACK) {
                return false;
            }
            $inspected++;

            $candidateNormalized = mb_strtolower(trim($candidate->content), 'UTF-8');

            // Cambio de tema explicito: no heredar.
            if (preg_match(self::TOPIC_CHANGE_KEYWORDS_PATTERN, $candidateNormalized) === 1
                && preg_match(self::MEASUREMENT_INTENT_PATTERN, $candidateNormalized) !== 1) {
                return false;
            }

            // Si el candidato previo es tambien un seguimiento eliptico del mismo tipo,
            // seguimos buscando hacia atras: la intencion vivia antes de el.
            if (preg_match(self::ELLIPTIC_FOLLOW_UP_PATTERN, $candidateNormalized) === 1) {
                continue;
            }

            // Si el candidato previo explicita medicion, heredamos.
            if (preg_match(self::MEASUREMENT_INTENT_PATTERN, $candidateNormalized) === 1) {
                return true;
            }

            // Otro tipo de mensaje (no eliptico, no medicion, sin keyword de cambio
            // detectada arriba): conservador, no heredar.
            return false;
        }

        return false;
    }

    private function isExplicitMeasurementQuestion(string $content): bool
    {
        $normalized = mb_strtolower(trim($content), 'UTF-8');
        if (preg_match('/\b(cu[aá]nt[oa]s?|cu[aá]l(?:es)?|qu[eé])\b/u', $normalized) !== 1) {
            return false;
        }

        return str_contains($normalized, '?')
            || preg_match('/^(?:cu[aá]nt[oa]s?|cu[aá]l(?:es)?|qu[eé])\b/u', $normalized) === 1;
    }

    private function isExplicitLoadRequest(string $content): bool
    {
        if ($this->isExplicitMeasurementQuestion($content)) {
            return false;
        }

        $normalized = mb_strtolower(trim($content), 'UTF-8');
        if (preg_match(
            '/\b(?:registr[aá]r?|carg[aá]r?|anot[aá]r?|pon[eé]r?|actualiz[aá]r?)(?:les|los|las|me|te|se|nos|le|lo|la){0,2}\b/u',
            $normalized,
        ) === 1) {
            return true;
        }

        return preg_match(
            '/\btiene\b[^?]*\b\d[\d.,]*\s*(?:km|kms|kil[oó]metros?|horas?|h|hor[oó]metro)\b/u',
            $normalized,
        ) === 1;
    }

    /**
     * Reconoce un seguimiento (equipo, valor o respuesta corta) cuya peticion
     * de carga vive en un mensaje anterior del usuario. En ese caso debe llegar
     * al modelo para completar la propuesta, no al atajo de consulta.
     */
    private function followsPreviousLoadRequest(string $content, int $conversationId): bool
    {
        if ($this->isExplicitMeasurementQuestion($content)) {
            return false;
        }

        $normalized = mb_strtolower(trim($content), 'UTF-8');
        $isFollowUpShape = preg_match(self::ELLIPTIC_FOLLOW_UP_PATTERN, $normalized) === 1
            || preg_match(self::MEASUREMENT_INTENT_PATTERN, $normalized) === 1;
        if (! $isFollowUpShape) {
            return false;
        }

        $history = $this->messages->findForConversation($conversationId, limit: 50);
        $userMessages = array_values(array_filter(
            $history,
            static fn (Message $message): bool => $message->role === 'user',
        ));
        if (count($userMessages) < 2) {
            return false;
        }
        $previousUserMessages = array_reverse(array_slice($userMessages, 0, count($userMessages) - 1));

        $inspected = 0;
        foreach ($previousUserMessages as $candidate) {
            if ($inspected >= self::INTENT_HISTORY_LOOKBACK) {
                return false;
            }
            $inspected++;

            if ($this->isExplicitMeasurementQuestion($candidate->content)) {
                return false;
            }
            if ($this->isExplicitLoadRequest($candidate->content)) {
                return true;
            }

            $candidateNormalized = mb_strtolower(trim($candidate->content), 'UTF-8');
            if (preg_match(self::TOPIC_CHANGE_KEYWORDS_PATTERN, $candidateNormalized) === 1
                && preg_match(self::MEASUREMENT_INTENT_PATTERN, $candidateNormalized) !== 1) {
                return false;
            }

            if (preg_match(self::ELLIPTIC_FOLLOW_UP_PATTERN, $candidateNormalized) === 1
                || preg_match(self::MEASUREMENT_INTENT_PATTERN, $candidateNormalized) === 1) {
                continue;
            }

            return false;
        }

        return false;
    }

    /** @return list<ToolDefinition> */
    private function availableWriteTools(ActorContext $actor): array
    {
        if ($this->writeProposer === null || $this->registerReadingCapability === null) {
            return [];
        }

        $available = [];
        foreach ($this->writeProposer->availableFor($actor) as $tool) {
            if (! $tool instanceof ToolDefinition || $tool->name !== RegisterReadingCapability::NAME
                || ! $tool->isWrite || ! $tool->confirmationRequired
                || $actor->isSuperAdmin() || ($actor->companyId() ?? 0) <= 0
                || ! $actor->hasPermission('chatbot.usar') || ! $actor->hasPermission($tool->permission)) {
                continue;
            }
            $available[$tool->name] = $tool;
        }

        return array_values($available);
    }

    /**
     * @param array<string, mixed> $tc
     * @return array{result:ToolCallResult,message:string,proposal:array<string,mixed>|null,arguments:array<string,mixed>}
     */
    private function handleWriteCall(ActorContext $actor, int $conversationId, array $tc, ToolDefinition $tool): array
    {
        $callId = (string) ($tc['id'] ?? '');
        $name = $tool->name;
        $arguments = is_array($tc['arguments'] ?? null) ? $tc['arguments'] : [];

        try {
            if ($this->registerReadingCapability === null || $this->writeProposer === null) {
                throw new ConfirmationError('Esta operación no está disponible desde el asistente.', 422);
            }

            $canonical = $this->registerReadingCapability->resolveArguments($arguments);
            if (! ReadToolPolicy::validArguments($tool, $arguments)) {
                throw new ConfirmationError('Revisá los datos de la lectura: el equipo y los valores deben ser válidos.', 422);
            }
            $proposal = $this->writeProposer->propose($actor, $conversationId, $name, $canonical);
            $preview = is_array($proposal['preview'] ?? null) ? $proposal['preview'] : [];
            $safeResult = [
                'status' => 'PENDIENTE',
                'saved' => false,
                'message' => 'Vista previa preparada para que el usuario la confirme.',
                'preview' => [
                    'title' => (string) ($preview['title'] ?? ''),
                    'summary' => (string) ($preview['summary'] ?? ''),
                ],
            ];

            return [
                'result' => ToolCallResult::success($callId, $name, $safeResult),
                'message' => self::WRITE_PREVIEW_TEXT,
                'proposal' => $proposal,
                'arguments' => $arguments,
            ];
        } catch (ConfirmationError $exception) {
            $message = $exception->getCode() === 404
                ? 'No encontré ese equipo entre los que podés usar.'
                : $exception->getMessage();

            return [
                'result' => ToolCallResult::failure($callId, $name, $message),
                'message' => $message,
                'proposal' => null,
                'arguments' => $arguments,
            ];
        } catch (\Throwable) {
            $message = 'No pude preparar la vista previa de la lectura. Intentá de nuevo.';

            return [
                'result' => ToolCallResult::failure($callId, $name, $message),
                'message' => $message,
                'proposal' => null,
                'arguments' => $arguments,
            ];
        }
    }

    private function finishDeterministic(
        int $conversationId,
        Message $userMessage,
        string $content,
        array $readResults = [],
        array $pendingToolCalls = [],
    ): MessageProcessedResult {
        $history = $this->messages->findForConversation($conversationId, limit: 20);
        $assistant = Message::assistant($conversationId, $this->guardAssistantContent($content, $history));
        $this->messages->append($assistant);

        return new MessageProcessedResult(
            messages: [$userMessage, $assistant],
            pendingToolCalls: $pendingToolCalls,
            streaming: false,
            readResults: $readResults,
            suggestions: $this->suggestionsFor($readResults),
        );
    }

    private function executeRead(string $name, array $arguments, ActorContext $actor): ToolCallResult
    {
        $tool = $this->toolRegistry->find($name);
        if (! ReadToolPolicy::available($tool, $actor) || $tool->name !== $name) {
            throw new ChatError('Esta operación no está disponible desde el asistente.');
        }
        if (! ReadToolPolicy::validArguments($tool, $arguments)) {
            throw new ChatError('No se pudo interpretar la consulta. Revisá los datos e intentá de nuevo.');
        }

        return $this->toolExecutor->execute($name, $arguments, $actor);
    }

    private function assertAccessibleConversation(ActorContext $actor, int $conversationId): void
    {
        if ($actor->isSuperAdmin() || ! $actor->hasPermission('chatbot.usar') || $actor->companyId() === null) {
            throw ChatError::conversationAccessDenied();
        }
        $conversation = $this->conversations->findOwned($conversationId, $actor->userId(), $actor->companyId());
        if ($conversation === null || $conversation->empresaId !== $actor->companyId()
            || $conversation->usuarioId !== $actor->userId()) {
            throw ChatError::conversationAccessDenied();
        }
    }

    private function buildToolMessage(int $conversationId, array $tc, ToolCallResult $result): Message
    {
        return Message::tool(
            conversationId: $conversationId,
            toolCallId: (string) ($tc['id'] ?? ''),
            toolName: (string) ($tc['name'] ?? ''),
            arguments: $tc['arguments'] ?? [],
            result: $result->result,
            success: $result->success,
            errorMessage: $result->errorMessage,
        );
    }

    /**
     * @param list<Message> $conversationMessages
     */
    private function guardAssistantContent(string $content, array $conversationMessages): string
    {
        return AssistantLinkGuard::sanitize(
            MarkdownTextCleaner::normalize($content),
            AssistantLinkGuard::allowedUrlsFromMessages($conversationMessages),
        );
    }

    private function toProviderMessages(array $messages): array
    {
        $result = [];
        $list = array_values($messages);
        $count = count($list);
        $index = 0;

        while ($index < $count) {
            $message = $list[$index];

            if ($message->role === 'tool') {
                $toolRun = [];
                while ($index < $count && $list[$index]->role === 'tool') {
                    $toolRun[] = $list[$index];
                    $index++;
                }
                foreach ($this->persistedToolRunToProviderMessages($toolRun) as $providerMessage) {
                    $result[] = $providerMessage;
                }
                continue;
            }

            $result[] = [
                'role' => $message->role,
                'content' => $message->content,
            ];
            $index++;
        }

        return $result;
    }

    /**
     * Reconstruye el mensaje `assistant` con `tool_calls` que originó cada
     * tramo de mensajes `tool` consecutivos. El histórico no persiste el
     * `assistant` intermedio con tool_calls, así que se arma a partir de la
     * metadata que ya guarda cada mensaje `tool`.
     *
     * @param list<Message> $toolRun
     * @return list<array<string, mixed>>
     */
    private function persistedToolRunToProviderMessages(array $toolRun): array
    {
        $toolCalls = [];
        $ids = [];
        $seen = [];

        foreach ($toolRun as $message) {
            $payload = is_array($message->toolCalls) ? $message->toolCalls : [];
            $id = trim((string) ($message->toolCallId ?? ''));
            if ($id === '') {
                $id = $this->generatedToolCallId($message, $payload, $seen);
            } elseif (isset($seen[$id])) {
                $id = $this->uniqueId($id, $seen);
            }
            $seen[$id] = true;
            $ids[] = $id;

            $toolCalls[] = [
                'id' => $id,
                'type' => 'function',
                'function' => [
                    'name' => (string) ($payload['name'] ?? ''),
                    'arguments' => json_encode($payload['arguments'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ],
            ];
        }

        $providerMessages = [[
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => $toolCalls,
        ]];

        foreach ($toolRun as $position => $message) {
            $providerMessages[] = $this->toolMessageForProvider($message, $ids[$position]);
        }

        return $providerMessages;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, bool>  $seen
     */
    private function generatedToolCallId(Message $message, array $payload, array $seen): string
    {
        $fingerprint = implode('|', [
            (string) $message->conversationId,
            $message->createdAt->format('Y-m-d H:i:s.u'),
            (string) ($payload['name'] ?? ''),
            (string) json_encode($payload['arguments'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $this->uniqueId('call_reconstruido_' . substr(sha1($fingerprint), 0, 16), $seen);
    }

    /**
     * @param array<string, bool> $seen
     */
    private function uniqueId(string $base, array $seen): string
    {
        $id = $base;
        $suffix = 1;
        while (isset($seen[$id])) {
            $id = $base . '_' . $suffix;
            $suffix++;
        }

        return $id;
    }

    private function withSystemPrompt(array $messages, bool $writesEnabled = false): array
    {
        if ($messages !== [] && ($messages[0]['role'] ?? null) === 'system') {
            return $messages;
        }
        return array_merge(
            [['role' => 'system', 'content' => $this->systemPrompt($writesEnabled)]],
            $messages,
        );
    }

    private function systemPrompt(bool $writesEnabled): string
    {
        if (! $writesEnabled) {
            return self::SYSTEM_PROMPT;
        }

        $replacement = "- Podés proponer lecturas con registrar_lectura, pero nunca afirmes que guardaste cambios: el usuario debe revisar y confirmar la vista previa.\n"
            . "- Antes de proponer una lectura, resolvé primero el equipo con buscar_equipo.\n"
            . "- Si buscar_equipo devuelve varias coincidencias o no hay coincidencia exacta, preguntá al usuario cuál corresponde antes de proponer.\n"
            . "- Si no queda claro si el valor indicado es km u horas, preguntá antes de proponer.\n"
            . '- Fecha actual: ' . $this->clock->now()->format('Y-m-d')
            . '. Usala para interpretar referencias como "ayer" en el campo date (YYYY-MM-DD).';

        $prompt = str_replace(self::READ_ONLY_RULE, $replacement, self::SYSTEM_PROMPT);

        return $prompt === self::SYSTEM_PROMPT ? self::SYSTEM_PROMPT . "\n" . $replacement : $prompt;
    }

    /**
     * @param list<array<string, mixed>> $toolCalls
     */
    private function assistantToolCallsForProvider(AIResponse $response, array $toolCalls): array
    {
        return [
            'role' => 'assistant',
            'content' => $response->content !== '' ? $response->content : null,
            'tool_calls' => array_map(static fn (array $tc): array => [
                'id' => (string) ($tc['id'] ?? ''),
                'type' => 'function',
                'function' => [
                    'name' => (string) ($tc['name'] ?? ''),
                    'arguments' => json_encode($tc['arguments'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ],
            ], $toolCalls),
        ];
    }

    private function toolMessageForProvider(Message $message, ?string $toolCallId = null): array
    {
        $payload = $message->toolCalls ?? [];
        $resolvedId = $toolCallId ?? (string) ($message->toolCallId ?? '');

        if ($resolvedId === '') {
            $resolvedId = $this->generatedToolCallId($message, is_array($payload) ? $payload : [], []);
        }

        return [
            'role' => 'tool',
            'tool_call_id' => $resolvedId,
            'content' => json_encode([
                'name' => $payload['name'] ?? null,
                'success' => $payload['success'] ?? false,
                'result' => $payload['result'] ?? [],
                'error' => $payload['error'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    private function askProvider(AIProvider $provider, array $providerMessages, array $tools, ?callable $onChunk): AIResponse
    {
        return $onChunk === null
            ? $provider->sendMessage($providerMessages, $tools)
            : $provider->sendMessageStreaming($providerMessages, $tools, $onChunk);
    }
}
