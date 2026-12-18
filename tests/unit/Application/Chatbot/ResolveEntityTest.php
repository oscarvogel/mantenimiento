<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot;

use App\Application\Chatbot\Port\EntityLookup;
use App\Application\Chatbot\ResolveEntity;
use App\Application\Identity\ActorContext;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ResolveEntityTest extends TestCase
{
    public function testPermissionScopeAndInputAreCheckedBeforeLookup(): void
    {
        $lookup = $this->createMock(EntityLookup::class);
        $lookup->expects(self::never())->method('search');
        $resolver = new ResolveEntity($lookup);
        $viewer = new ActorContext(1, 5, false, true, [], ['chatbot.usar'], []);
        $equipmentViewer = new ActorContext(1, 5, false, true, [], ['chatbot.usar', 'equipos.ver'], []);
        self::assertSame(['equipo'], ResolveEntity::availableTypes($equipmentViewer));
        foreach ([
            [$viewer, 'ot', '#1', DomainException::class],
            [$equipmentViewer, 'lectura', '#1', DomainException::class],
            [$viewer, 'equipo', '%%', InvalidArgumentException::class],
            [new ActorContext(1, 5, false, true, [], ['equipos.ver'], []), 'equipo', '#1', DomainException::class],
            [new ActorContext(1, null, true, true, [], ['chatbot.usar', 'equipos.ver'], []), 'equipo', '#1', DomainException::class],
            [$viewer, 'equipo', '#0', InvalidArgumentException::class],
            [$viewer, 'equipo', str_repeat('a', 81), InvalidArgumentException::class],
            [$viewer, 'usuarios', '#1', InvalidArgumentException::class],
        ] as [$actor, $type, $query, $expected]) {
            try {
                $resolver->handle($actor, $type, $query);
                self::fail('La consulta debió ser rechazada.');
            } catch (InvalidArgumentException|DomainException $error) {
                self::assertInstanceOf($expected, $error);
            }
        }
    }
}
