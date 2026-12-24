<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Chatbot\Tools;

use App\Application\Assets\Port\EquipmentListReadModel;
use App\Application\Identity\ActorContext;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use App\Infrastructure\Chatbot\Tools\ToolExecutor;
use PHPUnit\Framework\TestCase;

final class UsageGuideToolsTest extends TestCase
{
    private function actor(): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 1,
            'company_id' => 1,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['operador'],
            'permissions' => ['chatbot.usar', 'viajes.ver', 'viajes.operar', 'viajes.liquidar', 'viajes.liquidacion_chofer.ver'],
            'branch_ids' => [1],
        ]);
    }

    private function readOnlyActor(): ActorContext
    {
        return ActorContext::fromArray([
            'user_id' => 1,
            'company_id' => 1,
            'super_admin' => false,
            'all_company_branches' => false,
            'roles' => ['consulta'],
            'permissions' => ['chatbot.usar', 'viajes.ver'],
            'branch_ids' => [1],
        ]);
    }

    public function testBothToolsAreRegisteredAsReadWithChatbotPermission(): void
    {
        $registry = new StaticToolRegistry();

        $list = $registry->find('listar_guias_de_uso');
        self::assertNotNull($list);
        self::assertFalse($list->isWrite);
        self::assertFalse($list->confirmationRequired);
        self::assertSame('chatbot.usar', $list->permission);
        self::assertArrayHasKey('module', $list->parameters);
        self::assertFalse($list->parameters['module']['required']);

        $get = $registry->find('consultar_guia_de_uso');
        self::assertNotNull($get);
        self::assertFalse($get->isWrite);
        self::assertFalse($get->confirmationRequired);
        self::assertSame('chatbot.usar', $get->permission);
        self::assertArrayHasKey('guide_key', $get->parameters);
        self::assertTrue($get->parameters['guide_key']['required']);

        self::assertNull($registry->find('buscar_guia_de_uso'));
    }

    public function testExecutorWiresBothUsageGuideTools(): void
    {
        $executor = new ToolExecutor($this->createMock(EquipmentListReadModel::class));

        $listResult = $executor->execute('listar_guias_de_uso', [], $this->actor());
        self::assertTrue($listResult->success);
        self::assertCount(count((new \App\Infrastructure\Chatbot\Guides\StaticUsageGuideCatalog())->all()), $listResult->result['guides']);
        self::assertArrayNotHasKey('links', $listResult->result);

        $getResult = $executor->execute('consultar_guia_de_uso', ['guide_key' => 'viajes.crear'], $this->actor());
        self::assertTrue($getResult->success);
        self::assertSame('found', $getResult->result['status']);
        self::assertSame('viajes.crear', $getResult->result['guide']['key']);
        self::assertArrayHasKey('guide', $getResult->result['links']);
    }

    public function testListToolFiltersByModuleAndReturnsNoLinks(): void
    {
        $executor = new ToolExecutor($this->createMock(EquipmentListReadModel::class));
        $result = $executor->execute('listar_guias_de_uso', ['module' => 'trips'], $this->actor());

        self::assertTrue($result->success);
        $keys = array_column($result->result['guides'], 'key');
        self::assertSame(['viajes.crear', 'viajes.cargar_datos', 'viajes.finalizar', 'viajes.pagar_liquidacion', 'viajes.cuenta_chofer'], $keys);
        foreach ($result->result['guides'] as $item) {
            self::assertArrayNotHasKey('steps', $item);
            self::assertArrayNotHasKey('links', $item);
            self::assertTrue($item['available']);
        }
    }

    public function testGetToolReturnsForbiddenWithoutLinkForReadOnlyActor(): void
    {
        $executor = new ToolExecutor($this->createMock(EquipmentListReadModel::class));
        $result = $executor->execute(
            'consultar_guia_de_uso',
            ['guide_key' => 'viajes.finalizar'],
            $this->readOnlyActor(),
        );

        self::assertTrue($result->success);
        self::assertSame('forbidden', $result->result['status']);
        self::assertArrayNotHasKey('links', $result->result);
        self::assertArrayNotHasKey('guide', $result->result);
        self::assertArrayNotHasKey('steps', $result->result);
    }

    public function testGetToolDistinguishesUnknownKeyFromMissingRequiredArgument(): void
    {
        $executor = new ToolExecutor($this->createMock(EquipmentListReadModel::class));

        $result = $executor->execute('consultar_guia_de_uso', ['guide_key' => 'viajes.inexistente'], $this->actor());
        self::assertTrue($result->success);
        self::assertSame('not_found', $result->result['status']);
        self::assertArrayNotHasKey('links', $result->result);
        self::assertFalse($executor->execute('consultar_guia_de_uso', [], $this->actor())->success);
    }

    public function testExecutorRefusesAWriteEvenIfAMatchingHandlerExists(): void
    {
        $registry = new StaticToolRegistry();
        $registry->register(\App\Domain\Chatbot\ToolDefinition::write(
            'listar_guias_de_uso', 'Escritura', [], 'chatbot.usar', false,
        ));
        $executor = new ToolExecutor($this->createMock(EquipmentListReadModel::class), $registry);

        self::assertFalse($executor->execute('listar_guias_de_uso', [], $this->actor())->success);
    }
}
