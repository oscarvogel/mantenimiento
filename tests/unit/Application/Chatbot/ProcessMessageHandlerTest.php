<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot;

use App\Application\Chatbot\Handler\ProcessMessageHandler;
use App\Application\Chatbot\Command\SendMessageCommand;
use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Chatbot\Port\ConversationRepository;
use App\Application\Chatbot\Port\MessageRepository;
use App\Application\Chatbot\Port\ToolExecutor;
use App\Application\Chatbot\Port\ToolRegistry;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ChatError;
use App\Domain\Chatbot\Conversation;
use App\Domain\Chatbot\ToolCallResult;
use App\Domain\Chatbot\ToolDefinition;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use PHPUnit\Framework\TestCase;

final class ProcessMessageHandlerTest extends TestCase
{
    private function createActor(int $userId = 1, int $companyId = 1): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => $userId,
            'company_id' => $companyId,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['administrador'],
            'permissions' => ['chatbot.usar', 'equipos.ver', 'lecturas.cargar'],
            'branch_ids' => [1],
        ]);
    }

    private function createSuperAdmin(int $userId = 99): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => $userId,
            'company_id' => null,
            'super_admin' => true,
            'all_company_branches' => false,
            'roles' => ['superadmin'],
            'permissions' => ['chatbot.usar', 'equipos.ver', 'lecturas.cargar'],
            'branch_ids' => [],
        ]);
    }

    private function conversationOwnedBy(int $convId, int $userId, int $companyId): Conversation
    {
        return Conversation::reconstitute(
            $convId,
            $userId,
            $companyId,
            null,
            new \DateTimeImmutable(),
            new \DateTimeImmutable(),
        );
    }

    public function testSimpleMessageWithoutToolCalls(): void
    {
        $msgRepo = $this->createMock(MessageRepository::class);
        $msgRepo->expects($this->any())->method('findForConversation')->willReturn([]);

        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(
            Conversation::reconstitute(1, 1, 1, null, new \DateTimeImmutable(), new \DateTimeImmutable())
        );

        $ai = $this->createMock(AIProvider::class);
        $ai->method('sendMessage')->willReturn(new AIResponse(content: 'Hola, ¿en qué puedo ayudarte?'));

        $handler = new ProcessMessageHandler(
            messages: $msgRepo,
            toolRegistry: new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            aiProvider: $ai,
            toolExecutor: $this->createMock(ToolExecutor::class),
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $result = $handler->execute($this->createActor(), new SendMessageCommand(conversationId: 1, content: 'Hola'));

        $this->assertEmpty($result->pendingToolCalls);
        $this->assertCount(2, $result->messages);
        $this->assertSame('user', $result->messages[0]->role);
        $this->assertSame('assistant', $result->messages[1]->role);
    }

    public function testWriteToolsAreNeverOfferedOrExecuted(): void
    {
        foreach ([true, false] as $confirmationRequired) {
            $tool = ToolDefinition::write('registrar_lectura', 'Lectura', [], 'lecturas.cargar', $confirmationRequired);
            $this->assertBlocked($tool, []);
        }
    }

    public function testProviderCannotInvokeAReadOutsideTheActorPermissions(): void
    {
        $this->assertBlocked(ToolDefinition::read('privada', 'Privada', [], 'lecturas.ver'), []);
    }

    public function testInvalidArgumentsAreRejectedBeforeDispatch(): void
    {
        $this->assertBlocked(ToolDefinition::read('buscar_equipo', 'Equipo', ['query' => ['type' => 'string']], 'equipos.ver'),
            ['query' => 'CAM-14', 'empresa_id' => 1], exposed: true);
    }

    private function assertBlocked(ToolDefinition $tool, array $args, bool $exposed = false): void
    {
        $registry = $this->createMock(ToolRegistry::class);
        $registry->method('find')->with($tool->name)->willReturn($tool);
        $registry->method('all')->willReturn([$tool]);
        $conversations = $this->createMock(ConversationRepository::class);
        $conversations->method('findOwned')->willReturn($this->conversationOwnedBy(1, 1, 1));

        $provider = $this->createMock(AIProvider::class);
        $provider->expects($this->once())->method('sendMessage')
            ->with($this->anything(), $exposed ? [$tool] : [])
            ->willReturn(new AIResponse('', [['name' => $tool->name, 'arguments' => $args]]));
        $executor = $this->createMock(ToolExecutor::class);
        $executor->expects($this->never())->method('execute');

        $handler = new ProcessMessageHandler(
            $this->createMock(MessageRepository::class), $registry, $provider, $executor,
            $this->createMock(ChatClock::class), $conversations,
        );
        try {
            $handler->execute($this->createActor(), new SendMessageCommand(1, 'Hola'));
            self::fail('La invocación debía rechazarse.');
        } catch (ChatError $error) {
            self::assertStringContainsString($exposed ? 'interpretar' : 'no está disponible', $error->getMessage());
        }
    }

    public function testReadToolCallsAreExecuted(): void
    {
        $readTool = ToolDefinition::read('buscar_equipo', 'Busca equipo', ['query' => ['type' => 'string']], 'equipos.ver');

        $msgRepo = $this->createMock(MessageRepository::class);
        $msgRepo->method('findForConversation')->willReturn([]);

        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(
            Conversation::reconstitute(1, 1, 1, null, new \DateTimeImmutable(), new \DateTimeImmutable())
        );

        $ai = $this->createMock(AIProvider::class);
        $ai->method('sendMessage')->willReturnOnConsecutiveCalls(
            new AIResponse(content: '', toolCalls: [['id' => 'call_1', 'name' => 'buscar_equipo', 'arguments' => ['query' => 'CAM-014']]]),
            new AIResponse(content: 'El CAM-014 es un Volvo FH16.'),
        );

        $executor = $this->createMock(ToolExecutor::class);
        $executor->expects($this->once())->method('execute')
            ->with('buscar_equipo', ['query' => 'CAM-014'], $this->anything())
            ->willReturn(ToolCallResult::success('call_1', 'buscar_equipo', [['codigo' => 'CAM-014']]));

        $registry = new class ($readTool) implements ToolRegistry {
            public function __construct(private readonly ToolDefinition $tool) {}
            public function all(): array { return [$this->tool]; }
            public function find(string $name): ?ToolDefinition { return $name === $this->tool->name ? $this->tool : null; }
        };

        $handler = new ProcessMessageHandler(
            messages: $msgRepo,
            toolRegistry: $registry,
            aiProvider: $ai,
            toolExecutor: $executor,
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $result = $handler->execute($this->createActor(), new SendMessageCommand(conversationId: 1, content: 'Buscá CAM-014'));

        $this->assertEmpty($result->pendingToolCalls);
        $this->assertCount(2, $result->messages);
    }

    public function testAccessDeniedWhenConversationBelongsToOtherUserInSameCompany(): void
    {
        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(
            $this->conversationOwnedBy(convId: 1, userId: 2, companyId: 1)
        );

        $handler = new ProcessMessageHandler(
            messages: $this->createMock(MessageRepository::class),
            toolRegistry: new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            aiProvider: $this->createMock(AIProvider::class),
            toolExecutor: $this->createMock(ToolExecutor::class),
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $this->expectException(\App\Domain\Chatbot\ChatError::class);
        $this->expectExceptionMessage('No tenés acceso a esta conversación.');

        $handler->execute(
            $this->createActor(userId: 1, companyId: 1),
            new SendMessageCommand(conversationId: 1, content: 'Hola')
        );
    }

    public function testAccessDeniedWhenConversationBelongsToAnotherCompany(): void
    {
        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(
            $this->conversationOwnedBy(convId: 1, userId: 1, companyId: 9)
        );

        $handler = new ProcessMessageHandler(
            messages: $this->createMock(MessageRepository::class),
            toolRegistry: new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            aiProvider: $this->createMock(AIProvider::class),
            toolExecutor: $this->createMock(ToolExecutor::class),
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $this->expectException(\App\Domain\Chatbot\ChatError::class);

        $handler->execute(
            $this->createActor(userId: 1, companyId: 1),
            new SendMessageCommand(conversationId: 1, content: 'Hola')
        );
    }

    public function testAccessDeniedWhenConversationNotFound(): void
    {
        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(null);

        $handler = new ProcessMessageHandler(
            messages: $this->createMock(MessageRepository::class),
            toolRegistry: new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            aiProvider: $this->createMock(AIProvider::class),
            toolExecutor: $this->createMock(ToolExecutor::class),
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $this->expectException(\App\Domain\Chatbot\ChatError::class);

        $handler->execute(
            $this->createActor(),
            new SendMessageCommand(conversationId: 999, content: 'Hola')
        );
    }

    public function testOwnerCanAccessOwnConversation(): void
    {
        $msgRepo = $this->createMock(MessageRepository::class);
        $msgRepo->method('findForConversation')->willReturn([]);
        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(
            $this->conversationOwnedBy(convId: 7, userId: 5, companyId: 1)
        );
        $ai = $this->createMock(AIProvider::class);
        $ai->expects($this->once())
            ->method('sendMessage')
            ->willReturn(new AIResponse(content: 'Hola.'));

        $handler = new ProcessMessageHandler(
            messages: $msgRepo,
            toolRegistry: new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            aiProvider: $ai,
            toolExecutor: $this->createMock(ToolExecutor::class),
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $result = $handler->execute(
            $this->createActor(userId: 5, companyId: 1),
            new SendMessageCommand(conversationId: 7, content: 'Hola')
        );

        $this->assertSame('Hola.', $result->messages[1]->content);
    }

    public function testSuperAdminCannotOperateOnAnotherUsersConversation(): void
    {
        $msgRepo = $this->createMock(MessageRepository::class);
        $msgRepo->method('findForConversation')->willReturn([]);
        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(
            $this->conversationOwnedBy(convId: 7, userId: 5, companyId: 12)
        );
        $ai = $this->createMock(AIProvider::class);
        $ai->expects($this->never())->method('sendMessage');

        $handler = new ProcessMessageHandler(
            messages: $msgRepo,
            toolRegistry: new class implements ToolRegistry {
                public function all(): array { return []; }
                public function find(string $name): ?ToolDefinition { return null; }
            },
            aiProvider: $ai,
            toolExecutor: $this->createMock(ToolExecutor::class),
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $this->expectException(ChatError::class);
        $handler->execute(
            $this->createSuperAdmin(),
            new SendMessageCommand(conversationId: 7, content: 'Hola')
        );
    }

    public function testUsageGuideToolIsExposedToActorWithChatbotPermission(): void
    {
        $msgRepo = $this->createMock(MessageRepository::class);
        $msgRepo->method('findForConversation')->willReturn([]);
        $msgRepo->method('append')->willReturn(1);

        $convRepo = $this->createMock(ConversationRepository::class);
        $convRepo->method('findOwned')->willReturn(
            $this->conversationOwnedBy(convId: 1, userId: 1, companyId: 1)
        );

        $provider = new class implements AIProvider {
            /** @var list<ToolDefinition>|null */
            public ?array $receivedTools = null;

            public function sendMessage(array $messages, array $tools = []): AIResponse
            {
                $this->receivedTools = $tools;

                return new AIResponse(content: 'Puedo ayudarte con eso.');
            }

            public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
            {
                return $this->sendMessage($messages, $tools);
            }
        };

        $handler = new ProcessMessageHandler(
            messages: $msgRepo,
            toolRegistry: new StaticToolRegistry(),
            aiProvider: $provider,
            toolExecutor: $this->createMock(ToolExecutor::class),
            clock: new class implements ChatClock {
                public function now(): \DateTimeImmutable { return new \DateTimeImmutable(); }
            },
            conversations: $convRepo,
        );

        $actor = ActorContext::fromArray([
            'user_id' => 1,
            'company_id' => 1,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['operador'],
            'permissions' => ['chatbot.usar'],
            'branch_ids' => [1],
        ]);

        $handler->execute($actor, new SendMessageCommand(conversationId: 1, content: '¿cómo creo un viaje?'));

        self::assertNotNull($provider->receivedTools);
        $toolNames = array_map(static fn (ToolDefinition $tool): string => $tool->name, $provider->receivedTools);
        foreach (['listar_guias_de_uso', 'consultar_guia_de_uso'] as $name) {
            self::assertContains($name, $toolNames);
            $tool = $provider->receivedTools[array_search($name, $toolNames, true)];
            self::assertSame('chatbot.usar', $tool->permission);
            self::assertFalse($tool->isWrite);
        }
        self::assertNotContains('buscar_guia_de_uso', $toolNames);
    }
}
