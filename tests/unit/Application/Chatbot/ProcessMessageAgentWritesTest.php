<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot;

use App\Application\Chatbot\Command\SendMessageCommand;
use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\RegisterReadingCapability;
use App\Application\Chatbot\Handler\ProcessMessageHandler;
use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;
use App\Application\Chatbot\Port\AgentWriteProposer;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Chatbot\Port\ConversationRepository;
use App\Application\Chatbot\Port\MessageRepository;
use App\Application\Chatbot\Port\ToolExecutor;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ChatError;
use App\Domain\Chatbot\Conversation;
use App\Domain\Chatbot\Message;
use App\Domain\Chatbot\ToolCallResult;
use App\Domain\Chatbot\ToolDefinition;
use App\Infrastructure\Chatbot\Tools\AgentWriteCapabilities;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProcessMessageAgentWritesTest extends TestCase
{
    private const WRITE_TEXT = 'Revisá los datos y confirmá para guardar la lectura.';

    public function testRegistrarLecturaCreatesProposalCutsCycleAndDoesNotExecuteTool(): void
    {
        $proposal = $this->proposal();
        $provider = $this->provider([
            new AIResponse('', [[
                'id' => 'w1',
                'name' => 'registrar_lectura',
                'arguments' => ['equipment_id' => 10, 'kilometers' => 189_234, 'date' => '2026-12-25'],
            ]]),
        ]);
        $executor = new AgentWritesFakeExecutor([
            'buscar_equipo' => ToolCallResult::success('s', 'buscar_equipo', ['items' => [], 'exact_match' => false]),
        ]);
        $proposer = new AgentWritesFakeProposer([$this->writeTool()], $proposal);
        $messages = new AgentWritesFakeMessages();
        $handler = $this->handler($provider, $executor, $proposer, $messages);

        $result = $handler->execute(
            $this->actor(),
            new SendMessageCommand(1, 'Registrá 189.234 km al AB589ZB'),
        );

        self::assertSame(1, $provider->calls, 'El ciclo debe cortarse sin volver a consultar al modelo.');
        self::assertSame([], $executor->executed, 'Las escrituras no pasan por ToolExecutor.');
        self::assertCount(1, $proposer->calls);
        self::assertSame(RegisterReadingCapability::NAME, $proposer->calls[0]['name']);
        self::assertSame([
            'equipment_id' => 10,
            'recorded_at' => '2026-12-25 12:00:00',
            'kilometers' => 189_234,
        ], $proposer->calls[0]['arguments']);
        self::assertCount(1, $result->pendingToolCalls);
        self::assertSame($proposal['confirmation_id'], $result->pendingToolCalls[0]['confirmation_id']);
        self::assertSame(self::WRITE_TEXT, $result->messages[1]->content);
        self::assertContains(
            'registrar_lectura',
            array_map(static fn (ToolDefinition $tool): string => $tool->name, $provider->receivedTools[0]),
        );

        $toolMessages = array_values(array_filter(
            $messages->items,
            static fn (Message $message): bool => $message->role === 'tool',
        ));
        self::assertCount(1, $toolMessages);
        $persisted = json_encode($toolMessages[0]->toolCalls, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('confirmation_id', $persisted);
        self::assertStringNotContainsString($proposal['confirmation_id'], $persisted);
        self::assertStringContainsString('PENDIENTE', $persisted);
        self::assertSame([
            'equipment_id' => 10,
            'kilometers' => 189_234,
            'date' => '2026-12-25',
        ], $toolMessages[0]->toolCalls['arguments'] ?? null, 'El mensaje tool persiste los argumentos tal como los envió el modelo.');
        self::assertArrayNotHasKey('recorded_at', $toolMessages[0]->toolCalls['arguments'] ?? []);
    }

    public function testPersistedToolMessageKeepsModelArgumentsIncludingHoursAndDate(): void
    {
        $proposal = $this->proposal();
        $provider = $this->provider([
            new AIResponse('', [[
                'id' => 'w1',
                'name' => 'registrar_lectura',
                'arguments' => [
                    'equipment_id' => 10,
                    'hours' => '1234.5',
                    'date' => '2026-12-24',
                ],
            ]]),
        ]);
        $proposer = new AgentWritesFakeProposer([$this->writeTool()], $proposal);
        $messages = new AgentWritesFakeMessages();
        $handler = $this->handler($provider, new AgentWritesFakeExecutor(), $proposer, $messages);

        $handler->execute($this->actor(), new SendMessageCommand(1, 'Registrá 1234,5 horas al AB589ZB de ayer'));

        self::assertSame([
            'equipment_id' => 10,
            'recorded_at' => '2026-12-24 12:00:00',
            'hours' => '1234.5',
        ], $proposer->calls[0]['arguments'], 'A propose() le siguen llegando los argumentos canónicos.');
        $toolMessages = array_values(array_filter(
            $messages->items,
            static fn (Message $message): bool => $message->role === 'tool',
        ));
        self::assertCount(1, $toolMessages);
        self::assertSame([
            'equipment_id' => 10,
            'hours' => '1234.5',
            'date' => '2026-12-24',
        ], $toolMessages[0]->toolCalls['arguments'] ?? null);
    }

    public function testMoreThanOneWriteCallInTurnCreatesNoProposalAndAsksOneAtATime(): void
    {
        $provider = $this->provider([
            new AIResponse('', [
                ['id' => 'w1', 'name' => 'registrar_lectura', 'arguments' => ['equipment_id' => 10, 'kilometers' => 101_000]],
                ['id' => 'w2', 'name' => 'registrar_lectura', 'arguments' => ['equipment_id' => 11, 'kilometers' => 102_000]],
            ]),
        ]);
        $executor = new AgentWritesFakeExecutor();
        $proposer = new AgentWritesFakeProposer([$this->writeTool()], $this->proposal());
        $handler = $this->handler($provider, $executor, $proposer);

        $result = $handler->execute($this->actor(), new SendMessageCommand(1, 'Registrá dos lecturas'));

        self::assertSame(1, $provider->calls);
        self::assertSame([], $executor->executed);
        self::assertSame([], $proposer->calls);
        self::assertSame([], $result->pendingToolCalls);
        self::assertStringContainsString('por vez', $result->messages[1]->content);
    }

    public function testValidationAndDomainErrorsRespondUsefulMessageWithoutProposal(): void
    {
        $invalid = $this->provider([
            new AIResponse('', [[
                'id' => 'w1',
                'name' => 'registrar_lectura',
                'arguments' => ['equipment_id' => 10, 'kilometers' => -10],
            ]]),
        ]);
        $proposer = new AgentWritesFakeProposer([$this->writeTool()], $this->proposal());
        $result = $this->handler($invalid, new AgentWritesFakeExecutor(), $proposer)
            ->execute($this->actor(), new SendMessageCommand(1, 'Registrá -10 km'));
        self::assertSame([], $proposer->calls);
        self::assertSame([], $result->pendingToolCalls);
        self::assertStringContainsString('kilometraje', $result->messages[1]->content);
        self::assertSame(1, $invalid->calls);

        $notFound = $this->provider([
            new AIResponse('', [[
                'id' => 'w2',
                'name' => 'registrar_lectura',
                'arguments' => ['equipment_id' => 99, 'kilometers' => 101_000],
            ]]),
        ]);
        $proposerThrow = new AgentWritesFakeProposer([$this->writeTool()], $this->proposal());
        $proposerThrow->throw = ConfirmationError::unavailable();
        $result = $this->handler($notFound, new AgentWritesFakeExecutor(), $proposerThrow)
            ->execute($this->actor(), new SendMessageCommand(1, 'Registrá 101000 km al desconocido'));
        self::assertSame([], $result->pendingToolCalls);
        self::assertSame('No encontré ese equipo entre los que podés usar.', $result->messages[1]->content);
        self::assertStringNotContainsString('99', $result->messages[1]->content);

        $unexpected = $this->provider([
            new AIResponse('', [[
                'id' => 'w3',
                'name' => 'registrar_lectura',
                'arguments' => ['equipment_id' => 10, 'kilometers' => 101_000],
            ]]),
        ]);
        $proposerCrash = new AgentWritesFakeProposer([$this->writeTool()], $this->proposal());
        $proposerCrash->throw = new RuntimeException('detalle interno secreto');
        $result = $this->handler($unexpected, new AgentWritesFakeExecutor(), $proposerCrash)
            ->execute($this->actor(), new SendMessageCommand(1, 'Registrá 101000 km'));
        self::assertSame([], $result->pendingToolCalls);
        self::assertStringNotContainsString('secreto', $result->messages[1]->content);
        self::assertStringContainsString('No pude preparar la vista previa', $result->messages[1]->content);
    }

    public function testShortcutSkipsLoadRequestsWhenWriteAvailableAndKeepsQuestions(): void
    {
        $loadRequests = [
            'Registrá 189.234 km al AB589ZB',
            'Registrar 189.234 km al AB589ZB',
            'Cargale 189.234 km al AB589ZB',
            'Anotale 189.234 km al AB589ZB',
            'Ponele 189.234 km al AB589ZB',
            'Actualizá 189.234 km al AB589ZB',
            'El AB589ZB tiene 189234 km',
            'Registrame 189234 km al AB589ZB',
            'Registrame el km de AB589ZB: 189234',
            'Registrale 189234 km al AB589ZB',
            'Registralo 189234 km en AB589ZB',
            'Registrala 189234 km en AB589ZB',
            'Registrales 189234 km a AB589ZB',
            'Registralos 189234 km a AB589ZB',
            'Registralas 189234 km a AB589ZB',
            'Registrámelo 189234 km al AB589ZB',
            'Registramelo 189234 km al AB589ZB',
            'Cargame 189234 km al AB589ZB',
            'Cargámelo 189234 km al AB589ZB',
            'Cargamelo 189234 km al AB589ZB',
            'Anotame 189234 km al AB589ZB',
            'Anotale 189234 km al AB589ZB',
            'Anotalo 189234 km en AB589ZB',
            'Anotámelo 189234 km al AB589ZB',
            'Poneme 189234 km al AB589ZB',
            'Ponele 189234 km al AB589ZB',
            'Ponelo 189234 km en AB589ZB',
            'Ponela 189234 km en AB589ZB',
            'Poneles 189234 km a AB589ZB',
            'Ponelos 189234 km a AB589ZB',
            'Ponelas 189234 km a AB589ZB',
            'Ponémelo 189234 km al AB589ZB',
            'Ponemelo 189234 km al AB589ZB',
            'Actualizame 189234 km al AB589ZB',
            'Actualizale los km al AB589ZB a 189234',
            'Actualizalo 189234 km en AB589ZB',
            'Actualizala 189234 km en AB589ZB',
            'Actualizales 189234 km a AB589ZB',
            'Actualizalos 189234 km a AB589ZB',
            'Actualizalas 189234 km a AB589ZB',
            'Actualizámelo 189234 km al AB589ZB',
            'Actualizamelo 189234 km al AB589ZB',
        ];
        foreach ($loadRequests as $message) {
            $provider = $this->provider([new AIResponse('Lo derivé al modelo.')]);
            $executor = $this->executorWithEquipment();
            $handler = $this->handler(
                $provider,
                $executor,
                new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
            );
            $result = $handler->execute($this->actor(), new SendMessageCommand(1, $message));
            self::assertSame(1, $provider->calls, $message);
            self::assertSame([], $executor->executed, $message);
            self::assertSame('Lo derivé al modelo.', $result->messages[1]->content);
        }

        $provider = $this->provider([new AIResponse('No debería llamarse.')]);
        $executor = $this->executorWithEquipment();
        $handler = $this->handler(
            $provider,
            $executor,
            new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
        );
        $result = $handler->execute($this->actor(), new SendMessageCommand(1, '¿Cuántos km tiene el AB589ZB?'));
        self::assertSame(0, $provider->calls);
        self::assertSame(
            [['buscar_equipo', ['query' => 'AB589ZB']], ['consultar_ultima_lectura', ['equipment_id' => 10]]],
            $executor->executed,
        );
        self::assertStringContainsString('189.234 km', $result->messages[1]->content);
    }

    public function testFollowUpAfterLoadRequestReachesModelInsteadOfShortcut(): void
    {
        $cases = [
            ['Registrá 189234 km', 'AB589ZB'],
            ['Registrá 189234 al AB589ZB', '189234 km'],
            ['Cargá una lectura al AB589ZB', 'son 189234 km'],
        ];
        foreach ($cases as [$first, $followUp]) {
            $provider = $this->provider([new AIResponse('Lo derivé al modelo.')]);
            $executor = $this->executorWithEquipment();
            $messages = new AgentWritesFakeMessages();
            $messages->append(Message::user(1, $first));
            $messages->append(Message::assistant(1, '¿Qué equipo querés cargar?'));
            $handler = $this->handler(
                $provider,
                $executor,
                new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
                $messages,
            );

            $result = $handler->execute($this->actor(), new SendMessageCommand(1, $followUp));

            self::assertSame(1, $provider->calls, $followUp);
            self::assertSame([], $executor->executed, $followUp);
            self::assertSame('Lo derivé al modelo.', $result->messages[1]->content, $followUp);
        }
    }

    public function testExplicitQuestionAfterLoadRequestStillUsesShortcut(): void
    {
        $provider = $this->provider([new AIResponse('No debería llamarse.')]);
        $executor = $this->executorWithEquipment();
        $messages = new AgentWritesFakeMessages();
        $messages->append(Message::user(1, 'Registrá 189234 km al AB589ZB'));
        $messages->append(Message::assistant(1, '¿Qué equipo querés cargar?'));
        $handler = $this->handler(
            $provider,
            $executor,
            new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
            $messages,
        );

        $result = $handler->execute($this->actor(), new SendMessageCommand(1, '¿Cuántos km tiene el AB589ZB?'));

        self::assertSame(0, $provider->calls);
        self::assertSame(
            [['buscar_equipo', ['query' => 'AB589ZB']], ['consultar_ultima_lectura', ['equipment_id' => 10]]],
            $executor->executed,
        );
        self::assertStringContainsString('189.234 km', $result->messages[1]->content);
    }

    public function testQuestionsThatMentionRegistraUseShortcutWithoutProvider(): void
    {
        $questions = [
            '¿Cuántos km registra el AB589ZB?',
            '¿Cuál es el kilometraje que registra el AB589ZB?',
            '¿Qué km registra el AB589ZB?',
        ];
        foreach ($questions as $message) {
            $provider = $this->provider([new AIResponse('No debería llamarse.')]);
            $executor = $this->executorWithEquipment();
            $handler = $this->handler(
                $provider,
                $executor,
                new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
            );

            $result = $handler->execute($this->actor(), new SendMessageCommand(1, $message));

            self::assertSame(0, $provider->calls, $message);
            self::assertSame(
                [['buscar_equipo', ['query' => 'AB589ZB']], ['consultar_ultima_lectura', ['equipment_id' => 10]]],
                $executor->executed,
                $message,
            );
            self::assertStringContainsString('189.234 km', $result->messages[1]->content, $message);
        }
    }

    public function testEllipticFollowUpAfterQueryKeepsShortcutWithWriteAvailable(): void
    {
        $provider = $this->provider([new AIResponse('No debería llamarse.')]);
        $executor = $this->executorWithEquipment();
        $messages = new AgentWritesFakeMessages();
        $messages->append(Message::user(1, '¿Cuántos km tiene el AB589ZB?'));
        $messages->append(Message::assistant(1, 'El equipo AB589ZB registra 189.234 km.'));
        $handler = $this->handler(
            $provider,
            $executor,
            new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
            $messages,
        );

        $result = $handler->execute($this->actor(), new SendMessageCommand(1, 'y el AB589ZB?'));

        self::assertSame(0, $provider->calls);
        self::assertSame(
            [['buscar_equipo', ['query' => 'AB589ZB']], ['consultar_ultima_lectura', ['equipment_id' => 10]]],
            $executor->executed,
        );
        self::assertStringContainsString('189.234 km', $result->messages[1]->content);
    }

    public function testShortcutStillCapturesLoadRequestsWhenWriteIsOff(): void
    {
        $provider = $this->provider([new AIResponse('No debería llamarse.')]);
        $executor = $this->executorWithEquipment();
        $handler = $this->handler($provider, $executor, null);

        $result = $handler->execute($this->actor(), new SendMessageCommand(1, 'Registrá 189234 km al AB589ZB'));

        self::assertSame(0, $provider->calls);
        self::assertSame(
            [['buscar_equipo', ['query' => 'AB589ZB']], ['consultar_ultima_lectura', ['equipment_id' => 10]]],
            $executor->executed,
        );
        self::assertStringContainsString('189.234 km', $result->messages[1]->content);
    }

    public function testWriteOffKeepsPromptReadOnlyAndDoesNotOfferOrExecuteWrite(): void
    {
        $provider = $this->provider([new AIResponse('Hola.')]);
        $handler = $this->handler($provider, new AgentWritesFakeExecutor(), null);

        $handler->execute($this->actor(), new SendMessageCommand(1, 'Hola'));

        self::assertStringContainsString(
            'El asistente es de solo lectura',
            $provider->payloads[0][0]['content'],
        );
        $names = array_map(static fn (ToolDefinition $tool): string => $tool->name, $provider->receivedTools[0]);
        self::assertNotContains('registrar_lectura', $names);

        $provider = $this->provider([
            new AIResponse('', [[
                'id' => 'w1',
                'name' => 'registrar_lectura',
                'arguments' => ['equipment_id' => 10, 'kilometers' => 101_000],
            ]]),
        ]);
        $handler = $this->handler($provider, new AgentWritesFakeExecutor(), null);
        try {
            $handler->execute($this->actor(), new SendMessageCommand(1, 'Hola'));
            self::fail('Con la escritura apagada la herramienta no debe ejecutarse.');
        } catch (ChatError $error) {
            self::assertStringContainsString('no está disponible', $error->getMessage());
        }
    }

    public function testPromptWithWriteAvailableHasWriteRulesAndCurrentDate(): void
    {
        $provider = $this->provider([new AIResponse('Hola.')]);
        $handler = $this->handler(
            $provider,
            new AgentWritesFakeExecutor(),
            new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
        );

        $handler->execute($this->actor(), new SendMessageCommand(1, 'Hola'));

        $prompt = $provider->payloads[0][0]['content'];
        self::assertStringNotContainsString('El asistente es de solo lectura', $prompt);
        self::assertStringContainsString('Podés proponer lecturas', $prompt);
        self::assertStringContainsString('nunca afirmes que guardaste', $prompt);
        self::assertStringContainsString('buscar_equipo', $prompt);
        self::assertStringContainsString('varias coincidencias', $prompt);
        self::assertStringContainsString('km u horas', $prompt);
        self::assertStringContainsString('Fecha actual: 2026-12-26', $prompt);
        $names = array_map(static fn (ToolDefinition $tool): string => $tool->name, $provider->receivedTools[0]);
        self::assertContains('registrar_lectura', $names);
    }

    public function testActorWithoutLoadPermissionGetsNoWriteToolNorPromptChange(): void
    {
        $provider = $this->provider([new AIResponse('Hola.')]);
        $executor = $this->executorWithEquipment();
        $handler = $this->handler(
            $provider,
            $executor,
            new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
        );

        $result = $handler->execute(
            $this->actor(permissions: ['chatbot.usar', 'equipos.ver', 'lecturas.ver']),
            new SendMessageCommand(1, 'Registrá 189234 km al AB589ZB'),
        );

        self::assertSame(0, $provider->calls);
        self::assertStringContainsString('189.234 km', $result->messages[1]->content);
        self::assertSame(
            [['buscar_equipo', ['query' => 'AB589ZB']], ['consultar_ultima_lectura', ['equipment_id' => 10]]],
            $executor->executed,
        );

        $provider = $this->provider([new AIResponse('Hola.')]);
        $handler = $this->handler(
            $provider,
            new AgentWritesFakeExecutor(),
            new AgentWritesFakeProposer([$this->writeTool()], $this->proposal()),
        );
        $handler->execute(
            $this->actor(permissions: ['chatbot.usar', 'equipos.ver']),
            new SendMessageCommand(1, 'Hola'),
        );
        $names = array_map(static fn (ToolDefinition $tool): string => $tool->name, $provider->receivedTools[0]);
        self::assertNotContains('registrar_lectura', $names);
        self::assertStringContainsString('El asistente es de solo lectura', $provider->payloads[0][0]['content']);
    }

    public function testAvailableForIsUsedForOfferingDefinition(): void
    {
        $provider = $this->provider([new AIResponse('Hola.')]);
        $proposer = new AgentWritesFakeProposer([], $this->proposal());
        $proposer->useRealAvailability = true;
        $handler = $this->handler($provider, new AgentWritesFakeExecutor(), $proposer);

        $handler->execute($this->actor(), new SendMessageCommand(1, 'Hola'));

        $names = array_map(static fn (ToolDefinition $tool): string => $tool->name, $provider->receivedTools[0]);
        self::assertContains(RegisterReadingCapability::NAME, $names);
        self::assertSame(1, $proposer->availableCalls);
    }

    private function handler(
        AIProvider $provider,
        ToolExecutor $executor,
        ?AgentWriteProposer $proposer,
        ?AgentWritesFakeMessages $messages = null,
    ): ProcessMessageHandler {
        return new ProcessMessageHandler(
            $messages ?? new AgentWritesFakeMessages(),
            new StaticToolRegistry(),
            $provider,
            $executor,
            new AgentWritesFixedClock(new DateTimeImmutable('2026-12-26 10:30:00', new DateTimeZone('America/Argentina/Buenos_Aires'))),
            new AgentWritesFakeConversations(),
            guideCatalog: null,
            registerReadingCapability: $proposer === null ? null : $this->capability(),
            writeProposer: $proposer,
        );
    }

    private function actor(array $permissions = ['chatbot.usar', 'equipos.ver', 'lecturas.ver', 'lecturas.cargar']): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 7,
            'company_id' => 3,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['operador'],
            'permissions' => $permissions,
            'branch_ids' => [1],
        ]);
    }

    private function writeTool(): ToolDefinition
    {
        foreach (AgentWriteCapabilities::definitions() as $tool) {
            return $tool;
        }
        self::fail('No hay definición de escritura.');
    }

    /** @return array<string, mixed> */
    private function proposal(): array
    {
        return [
            'confirmation_id' => str_repeat('a', 64),
            'status' => 'PENDIENTE',
            'preview' => [
                'title' => 'Registrar lectura',
                'summary' => 'Registrar 189.234 km para CAM-01 (AB589ZB).',
                'items' => [['label' => 'Equipo', 'value' => 'CAM-01 (AB589ZB)']],
            ],
            'expires_at' => '2026-12-26T13:40:00+00:00',
        ];
    }

    private function capability(): RegisterReadingCapability
    {
        $clock = new AgentWritesFixedClock(
            new DateTimeImmutable('2026-12-26 10:30:00', new DateTimeZone('America/Argentina/Buenos_Aires')),
        );
        $equipment = $this->createStub(\App\Application\Assets\Port\EquipmentRepository::class);
        $coordinator = new \App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate(
            new \App\Application\Measurement\RegisterReadingHandler(
                $equipment,
                $this->createStub(\App\Application\Measurement\Port\ReadingRepository::class),
                $this->createStub(\App\Application\Measurement\Port\UnitOfWork::class),
            ),
            new \App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading(
                $this->createStub(\App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository::class),
                $this->createStub(\App\Application\PreventiveMaintenance\Port\PreventiveAssetGateway::class),
                $clock,
                new \App\Domain\PreventiveMaintenance\EvaluadorVencimiento(),
                new \App\Application\PreventiveMaintenance\MaterializarAvisoVencido(
                    $this->createStub(\App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository::class),
                ),
                $this->createStub(\App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository::class),
            ),
            $this->createStub(\App\Application\MaintenanceCircuit\Port\ReadingPreventiveUnitOfWork::class),
            $clock,
        );

        return new RegisterReadingCapability($equipment, $coordinator, $clock);
    }

    /** @param list<AIResponse> $responses */
    private function provider(array $responses): AgentWritesFakeProvider
    {
        return new AgentWritesFakeProvider($responses);
    }

    private function executorWithEquipment(): AgentWritesFakeExecutor
    {
        return new AgentWritesFakeExecutor([
            'buscar_equipo' => ToolCallResult::success('s', 'buscar_equipo', [
                'items' => [['id' => 10, 'codigo' => 'CAM-01', 'patente' => 'AB589ZB']],
                'total' => 1,
                'query' => 'AB589ZB',
                'exact_match' => true,
                'suggestions' => [],
            ]),
            'consultar_ultima_lectura' => ToolCallResult::success('r', 'consultar_ultima_lectura', [
                'equipment_id' => 10,
                'has_reading' => true,
                'reading' => [
                    'kilometers' => 189_234,
                    'hours' => null,
                    'recorded_at' => '2026-12-20 08:00:00',
                ],
                'links' => [],
            ]),
        ]);
    }
}

final class AgentWritesFakeProvider implements AIProvider
{
    public int $calls = 0;
    /** @var list<list<array<string, mixed>>> */
    public array $payloads = [];
    /** @var list<list<ToolDefinition>> */
    public array $receivedTools = [];

    /** @param list<AIResponse> $responses */
    public function __construct(private array $responses)
    {
    }

    public function sendMessage(array $messages, array $tools = []): AIResponse
    {
        $this->calls++;
        $this->payloads[] = $messages;
        $this->receivedTools[] = $tools;
        $response = array_shift($this->responses);
        if ($response === null) {
            throw new RuntimeException('El provider no debía ser consultado otra vez.');
        }

        return $response;
    }

    public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
    {
        return $this->sendMessage($messages, $tools);
    }
}

final class AgentWritesFakeProposer implements AgentWriteProposer
{
    public array $calls = [];
    public int $availableCalls = 0;
    public ?\Throwable $throw = null;
    public bool $useRealAvailability = false;

    /** @param list<ToolDefinition> $tools @param array<string, mixed> $proposal */
    public function __construct(
        private readonly array $tools,
        private readonly array $proposal,
    ) {
    }

    public function availableFor(ActorContext $actor): array
    {
        $this->availableCalls++;

        return $this->useRealAvailability ? AgentWriteCapabilities::availableFor($actor) : $this->tools;
    }

    public function propose(ActorContext $actor, int $conversationId, string $name, array $arguments): array
    {
        $this->calls[] = ['actor' => $actor, 'conversation' => $conversationId, 'name' => $name, 'arguments' => $arguments];
        if ($this->throw !== null) {
            throw $this->throw;
        }

        return $this->proposal;
    }
}

final class AgentWritesFakeExecutor implements ToolExecutor
{
    public array $executed = [];

    /** @param array<string, ToolCallResult> $results */
    public function __construct(private readonly array $results = [])
    {
    }

    public function execute(string $toolName, array $args, ActorContext $actor): ToolCallResult
    {
        $this->executed[] = [$toolName, $args];

        return $this->results[$toolName]
            ?? ToolCallResult::failure('missing', $toolName, 'resultado no configurado');
    }
}

final class AgentWritesFakeMessages implements MessageRepository
{
    /** @var list<Message> */
    public array $items = [];

    public function append(Message $message): int
    {
        $this->items[] = $message;

        return count($this->items);
    }

    public function findForConversation(int $conversationId, int $limit = 50, int $offset = 0): array
    {
        return array_values(array_filter(
            $this->items,
            static fn (Message $message): bool => $message->conversationId === $conversationId,
        ));
    }

    public function countForConversation(int $conversationId): int
    {
        return count($this->items);
    }
}

final class AgentWritesFakeConversations implements ConversationRepository
{
    public function save(Conversation $conversation): int
    {
        return 1;
    }

    public function find(int $id): ?Conversation
    {
        return $this->conversation();
    }

    public function findByUser(int $usuarioId, int $empresaId, int $limit = 20, int $offset = 0): array
    {
        return [];
    }

    public function findOwned(int $id, int $usuarioId, int $empresaId): ?Conversation
    {
        return $this->conversation();
    }

    private function conversation(): Conversation
    {
        return Conversation::reconstitute(1, 7, 3, null, new DateTimeImmutable(), new DateTimeImmutable());
    }
}

final class AgentWritesFixedClock implements ChatClock, \App\Application\Measurement\Port\Clock, \App\Application\PreventiveMaintenance\Port\Clock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
