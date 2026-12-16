<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot;

use App\Application\Chatbot\Command\SendMessageCommand;
use App\Application\Chatbot\Handler\ProcessMessageHandler;
use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Chatbot\Port\ConversationRepository;
use App\Application\Chatbot\Port\MessageRepository;
use App\Application\Chatbot\Port\ToolExecutor;
use App\Application\Chatbot\Port\ToolRegistry;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\Conversation;
use App\Domain\Chatbot\Message;
use App\Domain\Chatbot\ToolCallResult;
use App\Domain\Chatbot\ToolDefinition;
use PHPUnit\Framework\TestCase;

final class ProcessMessageHistoryAndGuardTest extends TestCase
{
    private function actor(): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 7,
            'company_id' => 3,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['administrador'],
            'permissions' => ['chatbot.usar', 'equipos.ver', 'lecturas.ver', 'viajes.ver'],
            'branch_ids' => [1],
        ]);
    }

    private function messageRepo(array $initial = []): object
    {
        return new class ($initial) implements MessageRepository {
            public array $items;

            public function __construct(array $initial)
            {
                $this->items = $initial;
            }

            public function append(Message $message): int
            {
                $this->items[] = $message;
                return count($this->items);
            }

            public function findForConversation(int $conversationId, int $limit = 50, int $offset = 0): array
            {
                return array_values(array_filter(
                    $this->items,
                    static fn (Message $m): bool => $m->conversationId === $conversationId,
                ));
            }

            public function countForConversation(int $conversationId): int
            {
                return count($this->items);
            }
        };
    }

    private function conversations(): ConversationRepository
    {
        return new class implements ConversationRepository {
            public function save(Conversation $conversation): int { return 1; }
            public function find(int $id): ?Conversation
            {
                return Conversation::reconstitute(1, 7, 3, null, new \DateTimeImmutable(), new \DateTimeImmutable());
            }
            public function findByUser(int $usuarioId, int $empresaId, int $limit = 20, int $offset = 0): array { return []; }
            public function findOwned(int $id, int $usuarioId, int $empresaId): ?Conversation { return $this->find($id); }
        };
    }

    private function clock(): ChatClock
    {
        return new class implements ChatClock {
            public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
        };
    }

    public function testHistoryReconstructsAssistantToolCallsBeforeToolMessage(): void
    {
        $repo = $this->messageRepo([
            Message::user(1, '¿Qué OT tengo abiertas?'),
            Message::tool(1, 'call_ot_1', 'listar_ordenes_trabajo', ['state' => 'abierta'], ['total' => 0]),
            Message::assistant(1, 'No hay órdenes abiertas.'),
        ]);

        $provider = new class implements AIProvider {
            public array $payloads = [];
            public function sendMessage(array $messages, array $tools = []): AIResponse
            {
                $this->payloads[] = $messages;
                return new AIResponse('Respuesta final.');
            }
            public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
            {
                return $this->sendMessage($messages, $tools);
            }
        };

        $handler = new ProcessMessageHandler(
            $repo,
            new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            $provider,
            $this->createMock(ToolExecutor::class),
            $this->clock(),
            $this->conversations(),
        );

        $handler->execute($this->actor(), new SendMessageCommand(1, '¿Y cuáles están en proceso?'));

        $payload = $provider->payloads[0];
        $assistantIndex = null;
        foreach ($payload as $index => $message) {
            if (($message['role'] ?? null) === 'tool' && ($message['tool_call_id'] ?? null) === 'call_ot_1') {
                $assistantIndex = $index - 1;
                break;
            }
        }

        self::assertNotNull($assistantIndex);
        $assistant = $payload[$assistantIndex];
        self::assertSame('assistant', $assistant['role']);
        self::assertSame('call_ot_1', $assistant['tool_calls'][0]['id']);
        self::assertSame('listar_ordenes_trabajo', $assistant['tool_calls'][0]['function']['name']);
        self::assertSame('{"state":"abierta"}', $assistant['tool_calls'][0]['function']['arguments']);
    }

    public function testConsecutiveToolsShareOneReconstructedAssistantMessage(): void
    {
        $repo = $this->messageRepo([
            Message::user(1, 'Buscá CAM-014 y sus planes'),
            Message::tool(1, 'call_search', 'buscar_equipo', ['query' => 'CAM-014'], ['items' => [['id' => 14]]]),
            Message::tool(1, 'call_plans', 'consultar_planes_equipo', ['equipment_id' => 14], ['total' => 0]),
            Message::assistant(1, 'El equipo no tiene planes.'),
        ]);

        $provider = new class implements AIProvider {
            public array $payloads = [];
            public function sendMessage(array $messages, array $tools = []): AIResponse
            {
                $this->payloads[] = $messages;
                return new AIResponse('Ok.');
            }
            public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
            {
                return $this->sendMessage($messages, $tools);
            }
        };

        $handler = new ProcessMessageHandler(
            $repo,
            new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            $provider,
            $this->createMock(ToolExecutor::class),
            $this->clock(),
            $this->conversations(),
        );

        $handler->execute($this->actor(), new SendMessageCommand(1, 'Gracias'));

        $payload = $provider->payloads[0];
        $toolAssistants = array_values(array_filter(
            $payload,
            static fn (array $m): bool => ($m['role'] ?? null) === 'assistant' && isset($m['tool_calls']),
        ));
        self::assertCount(1, $toolAssistants);
        self::assertSame(
            ['call_search', 'call_plans'],
            array_column($toolAssistants[0]['tool_calls'], 'id'),
        );

        $assistantPosition = array_search($toolAssistants[0], $payload, true);
        self::assertSame('tool', $payload[$assistantPosition + 1]['role']);
        self::assertSame('tool', $payload[$assistantPosition + 2]['role']);
        self::assertSame('call_search', $payload[$assistantPosition + 1]['tool_call_id']);
        self::assertSame('call_plans', $payload[$assistantPosition + 2]['tool_call_id']);
    }

    public function testHistoryStartingWithToolIsNotOrphan(): void
    {
        $repo = $this->messageRepo([
            Message::tool(1, '', 'buscar_equipo', ['query' => 'CAM-014'], ['items' => []]),
            Message::assistant(1, 'No encontré el equipo.'),
        ]);

        $provider = new class implements AIProvider {
            public array $payloads = [];
            public function sendMessage(array $messages, array $tools = []): AIResponse
            {
                $this->payloads[] = $messages;
                return new AIResponse('Ok.');
            }
            public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
            {
                return $this->sendMessage($messages, $tools);
            }
        };

        $handler = new ProcessMessageHandler(
            $repo,
            new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            $provider,
            $this->createMock(ToolExecutor::class),
            $this->clock(),
            $this->conversations(),
        );

        $handler->execute($this->actor(), new SendMessageCommand(1, '¿Y ahora?'));

        $payload = $provider->payloads[0];
        foreach ($payload as $index => $message) {
            if (($message['role'] ?? null) !== 'tool') {
                continue;
            }

            $previous = $payload[$index - 1] ?? null;
            self::assertSame('assistant', $previous['role'] ?? null);
            $callIds = array_column($previous['tool_calls'] ?? [], 'id');
            self::assertContains($message['tool_call_id'], $callIds);
            self::assertNotSame('', $message['tool_call_id']);
        }
    }

    public function testDeterministicShortcutToolMessagesAlsoReconstructOnNextTurn(): void
    {
        $repo = $this->messageRepo();

        $registry = new class implements ToolRegistry {
            public function all(): array { return []; }
            public function find(string $name): ?ToolDefinition
            {
                return match ($name) {
                    'buscar_equipo' => ToolDefinition::read('buscar_equipo', 'Busca', ['query' => ['type' => 'string']], 'equipos.ver'),
                    'consultar_ultima_lectura' => ToolDefinition::read('consultar_ultima_lectura', 'Lee', ['equipment_id' => ['type' => 'integer']], 'lecturas.ver'),
                    default => null,
                };
            }
        };

        $executor = new class implements ToolExecutor {
            public function execute(string $toolName, array $args, ActorContext $actor): ToolCallResult
            {
                return match ($toolName) {
                    'buscar_equipo' => ToolCallResult::success('det_search', 'buscar_equipo', [
                        'items' => [['id' => 92, 'codigo' => 'CA-EX-01', 'patente' => 'AA000BB']],
                        'total' => 1,
                        'exact_match' => true,
                        'suggestions' => [],
                    ]),
                    'consultar_ultima_lectura' => ToolCallResult::success('det_metric', 'consultar_ultima_lectura', [
                        'equipment_id' => 92,
                        'has_reading' => true,
                        'reading' => ['kilometers' => 205500, 'hours' => '3100.0', 'recorded_at' => '2026-08-22 12:22:39'],
                        'links' => ['detail' => 'https://mantenimiento.example/equipos/92'],
                    ]),
                    default => ToolCallResult::failure('unknown', $toolName, 'unknown'),
                };
            }
        };

        $provider = new class implements AIProvider {
            public array $payloads = [];
            public function sendMessage(array $messages, array $tools = []): AIResponse
            {
                $this->payloads[] = $messages;
                return new AIResponse('En el próximo turno respondo.');
            }
            public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
            {
                return $this->sendMessage($messages, $tools);
            }
        };

        $handler = new ProcessMessageHandler(
            $repo,
            $registry,
            $provider,
            $executor,
            $this->clock(),
            $this->conversations(),
        );

        $first = $handler->execute($this->actor(), new SendMessageCommand(1, 'cuantos km tiene el movil AA000BB'));
        self::assertStringContainsString('https://mantenimiento.example/equipos/92', $first->messages[1]->content);

        $handler->execute($this->actor(), new SendMessageCommand(1, 'Hola'));

        $payload = $provider->payloads[0];
        $toolMessages = array_values(array_filter($payload, static fn (array $m): bool => ($m['role'] ?? null) === 'tool'));
        self::assertCount(2, $toolMessages);
        $firstToolIndex = null;
        foreach ($payload as $index => $message) {
            if (($message['role'] ?? null) === 'tool') {
                $firstToolIndex = $index;
                break;
            }
        }
        self::assertNotNull($firstToolIndex);
        $previous = $payload[$firstToolIndex - 1] ?? null;
        self::assertSame('assistant', $previous['role'] ?? null);
        $callIds = array_column($previous['tool_calls'] ?? [], 'id');
        foreach ($toolMessages as $toolMessage) {
            self::assertContains($toolMessage['tool_call_id'], $callIds);
        }
    }

    public function testCurrentTurnGeneratesSameIdForAssistantAndToolWhenProviderOmitsIt(): void
    {
        $repo = $this->messageRepo();

        $registry = new class implements ToolRegistry {
            public function all(): array { return []; }
            public function find(string $name): ?ToolDefinition
            {
                return $name === 'buscar_equipo'
                    ? ToolDefinition::read('buscar_equipo', 'Busca', ['query' => ['type' => 'string']], 'equipos.ver')
                    : null;
            }
        };

        $executor = new class implements ToolExecutor {
            public function execute(string $toolName, array $args, ActorContext $actor): ToolCallResult
            {
                return ToolCallResult::success('', $toolName, ['items' => []]);
            }
        };

        $provider = new class implements AIProvider {
            public array $payloads = [];
            private int $round = 0;
            public function sendMessage(array $messages, array $tools = []): AIResponse
            {
                $this->payloads[] = $messages;
                $this->round++;
                if ($this->round === 1) {
                    return new AIResponse('', [['name' => 'buscar_equipo', 'arguments' => ['query' => 'CAM-1']]]);
                }

                return new AIResponse('Listo.');
            }
            public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
            {
                return $this->sendMessage($messages, $tools);
            }
        };

        $handler = new ProcessMessageHandler(
            $repo,
            $registry,
            $provider,
            $executor,
            $this->clock(),
            $this->conversations(),
        );

        $handler->execute($this->actor(), new SendMessageCommand(1, 'Buscá CAM-1'));

        $payload = $provider->payloads[1];
        $assistant = null;
        $tool = null;
        foreach ($payload as $message) {
            if (($message['role'] ?? null) === 'assistant' && isset($message['tool_calls'])) {
                $assistant = $message;
            }
            if (($message['role'] ?? null) === 'tool') {
                $tool = $message;
            }
        }

        self::assertNotNull($assistant);
        self::assertNotNull($tool);
        $assistantId = $assistant['tool_calls'][0]['id'];
        self::assertNotSame('', $assistantId);
        self::assertSame($assistantId, $tool['tool_call_id']);
    }

    public function testPersistedAssistantMessageDropsNonAllowedUrlReturnedByProvider(): void
    {
        $repo = $this->messageRepo();
        $allowed = 'https://mantenimiento.staging.example.sslip/viajes/operativos';
        $altered = 'https://mantenimiento.staging.example/viajes/operativos';

        $guideTool = ToolDefinition::read(
            'consultar_guia_de_uso',
            'Guía',
            ['guide_key' => ['type' => 'string', 'required' => true]],
            'chatbot.usar',
        );

        $registry = new class ($guideTool) implements ToolRegistry {
            public function __construct(private readonly ToolDefinition $tool) {}
            public function all(): array { return [$this->tool]; }
            public function find(string $name): ?ToolDefinition { return $name === $this->tool->name ? $this->tool : null; }
        };

        $executor = new class ($allowed) implements ToolExecutor {
            public function __construct(private readonly string $allowed) {}
            public function execute(string $toolName, array $args, ActorContext $actor): ToolCallResult
            {
                return ToolCallResult::success('call_guide', $toolName, [
                    'status' => 'found',
                    'links' => ['guide' => $this->allowed],
                ]);
            }
        };

        $provider = new class ($allowed, $altered) implements AIProvider {
            private int $round = 0;
            public function __construct(private readonly string $allowed, private readonly string $altered) {}
            public function sendMessage(array $messages, array $tools = []): AIResponse
            {
                $this->round++;
                if ($this->round === 1) {
                    return new AIResponse('', [['id' => 'call_guide', 'name' => 'consultar_guia_de_uso', 'arguments' => ['guide_key' => 'viajes.cargar_datos']]]);
                }

                return new AIResponse(
                    'Podés ir a [Viajes operativos](' . $this->altered . ') o usar [Viajes operativos](' . $this->allowed . ').',
                );
            }
            public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
            {
                return $this->sendMessage($messages, $tools);
            }
        };

        $handler = new ProcessMessageHandler(
            $repo,
            $registry,
            $provider,
            $executor,
            $this->clock(),
            $this->conversations(),
        );

        $result = $handler->execute($this->actor(), new SendMessageCommand(1, '¿cómo cargo un viaje?'));

        $assistant = $result->messages[1];
        self::assertSame('assistant', $assistant->role);
        self::assertStringContainsString('[' . 'Viajes operativos' . '](' . $allowed . ')', $assistant->content);
        self::assertStringNotContainsString($altered, $assistant->content);
        self::assertStringContainsString('Podés ir a Viajes operativos o usar', $assistant->content);
    }
}
