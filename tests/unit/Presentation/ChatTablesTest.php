<?php

declare(strict_types=1);

use App\Domain\Chatbot\ToolCallResult;
use App\Presentation\ChatTables;
use PHPUnit\Framework\TestCase;

final class ChatTablesTest extends TestCase
{
    public function testProjectsOnlyApprovedFieldsFromSuccessfulReadTools(): void
    {
        $row = ['codigo' => 'U1', 'patente' => 'ABC', 'estado' => 'ACTIVO', 'private' => 'omitido', 'links' => ['detail' => '/equipos/1']];
        $tables = ChatTables::from([
            ToolCallResult::failure('1', 'consultar_equipo', 'Error'),
            ToolCallResult::success('2', 'desconocida', ['items' => [$row]]),
            ToolCallResult::success('3', 'buscar_equipo', ['items' => [$row]]),
            ToolCallResult::success('4', 'consultar_ultima_lectura', ['reading' => ['kilometers' => 0]]),
        ]);
        self::assertCount(2, $tables);
        self::assertSame(['U1', 'ABC', 'ACTIVO'], $tables[0]['rows'][0]['cells']);
        self::assertSame('/equipos/1', $tables[0]['rows'][0]['url']);
        self::assertSame('0', $tables[1]['rows'][0]['cells'][1]);
    }
}
