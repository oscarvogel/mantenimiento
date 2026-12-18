<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot;

use App\Application\Assets\GetEquipmentDetails;
use App\Application\Assets\Port\EquipmentReadModel;
use App\Application\Chatbot\Catalog\ReadCapabilityManifest;
use App\Application\Chatbot\Catalog\ReadCapabilitySelector;
use App\Application\Chatbot\Support\ReadToolPolicy;
use App\Application\Identity\ActorContext;
use App\Application\Measurement\ListReadingHistoryHandler;
use App\Application\Measurement\ListReadingHistoryQuery;
use App\Application\Measurement\Port\ReadingHistoryPort;
use App\Application\Measurement\ReadingHistoryPage;
use App\Infrastructure\Chatbot\Tools\ChatbotEntityLinkBuilder;
use App\Infrastructure\Chatbot\Tools\ConsultEquipmentTool;
use App\Infrastructure\Chatbot\Tools\ConsultLatestReadingTool;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use PHPUnit\Framework\TestCase;

final class ReadCapabilityCatalogTest extends TestCase
{
    public function testManifestAndSelectionMatchRuntimeContracts(): void
    {
        $registry = new StaticToolRegistry();
        $rows = ReadCapabilityManifest::export($registry)['capabilities'];
        self::assertCount(12, $rows);
        self::assertCount(12, array_unique(array_column($rows, 'id')));
        foreach ($rows as $row) {
            $tool = $registry->find($row['name']);
            self::assertSame('read', $row['type']);
            self::assertSame($tool->permission, $row['permission']);
            self::assertSame($tool->toFunctionCallingFormat()['function']['parameters'], $row['parameters']);
            self::assertSame([], $row['screen_refresh']);
            self::assertSame('none', $row['confirmation']);
            [$path, $anchor] = explode('#', $row['guide']);
            self::assertStringContainsString('## ' . strtoupper($anchor), file_get_contents(ROOTPATH . $path));
            $authorized = $this->actor(['chatbot.usar', $tool->permission]);
            self::assertContains($tool, ReadCapabilitySelector::select($registry, $authorized, '¿Y ahora?'));
            self::assertFalse(ReadToolPolicy::available($tool, $this->actor([])));
            if ($tool->permission !== 'chatbot.usar') {
                self::assertNotContains($tool, ReadCapabilitySelector::select($registry, $this->actor(['chatbot.usar']), '', $row['bounded_context']));
            }
        }
        $global = new ActorContext(1, null, true, true, [], array_column($rows, 'permission'), []);
        self::assertSame([], ReadCapabilitySelector::select($registry, $global, 'equipos'));
    }

    public function testSelectionCombinesQuestionsAndHintsWithoutLosingGuidesOrSearch(): void
    {
        $registry = new StaticToolRegistry();
        $actor = $this->actor(array_column($registry->all(), 'permission'));
        $selected = ReadCapabilitySelector::select($registry, $actor, '¿Qué OT tiene el camión?', '/mantenimiento/planes');
        $names = array_column($selected, 'name');
        foreach (['listar_ordenes_trabajo', 'consultar_planes_equipo', 'buscar_equipo', 'listar_guias_de_uso', 'listar_alertas_operativas'] as $name) {
            self::assertContains($name, $names);
        }
        self::assertNotContains('consultar_ultima_lectura', $names);
    }

    public function testEquipmentAndReadingUseTheSameScopedQueriesAsTheTraditionalFlow(): void
    {
        $actor = $this->actor(['chatbot.usar', 'equipos.ver', 'lecturas.ver']);
        $links = new ChatbotEntityLinkBuilder();
        $assets = $this->createMock(EquipmentReadModel::class);
        $assets->expects(self::exactly(2))->method('findDetails')->with(15, 8, [2], 1, 5, 1, 5)
            ->willReturn(['equipment' => ['codigo' => 'EQ-8']]);
        $details = new GetEquipmentDetails($assets);
        $traditional = $details->execute($actor, 8, 1, 5, 1, 5);
        $tool = new ConsultEquipmentTool($links, $details);
        self::assertSame($traditional['equipment']['codigo'], $tool->execute(['equipment_id' => 8], $actor)['code']);

        $history = $this->createMock(ReadingHistoryPort::class);
        $history->expects(self::exactly(2))->method('forEquipment')->with(15, 8, [2], 1, 20)
            ->willReturn(new ReadingHistoryPage([], 0, 1, 20));
        $readings = new ListReadingHistoryHandler($history);
        $page = $readings->execute($actor, new ListReadingHistoryQuery(8, 1, 20));
        $latest = new ConsultLatestReadingTool($links, $readings);
        self::assertSame($page->items !== [], $latest->execute(['equipment_id' => 8], $actor)['has_reading']);
    }

    private function actor(array $permissions): ActorContext
    {
        return new ActorContext(3, 15, false, false, [], $permissions, [2]);
    }
}
