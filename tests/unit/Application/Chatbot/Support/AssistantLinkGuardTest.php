<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot\Support;

use App\Application\Chatbot\Support\AssistantLinkGuard;
use App\Domain\Chatbot\Message;
use PHPUnit\Framework\TestCase;

final class AssistantLinkGuardTest extends TestCase
{
    public function testKeepsAllowedMarkdownLinkAndUrlUntouched(): void
    {
        $allowed = 'https://mantenimiento.staging.example/viajes/operativos';
        $text = 'Abrí [Viajes operativos](' . $allowed . ') o entrá a ' . $allowed . '.';

        self::assertSame($text, AssistantLinkGuard::sanitize($text, [$allowed]));
    }

    public function testDegradesMarkdownLinkWithNonAllowedUrlToItsLabel(): void
    {
        $allowed = 'https://mantenimiento.staging.example.sslip/viajes/operativos';
        $altered = 'https://mantenimiento.staging.example/viajes/operativos';
        $text = 'Ir a [Viajes operativos](' . $altered . ')';

        self::assertSame(
            'Ir a Viajes operativos',
            AssistantLinkGuard::sanitize($text, [$allowed]),
        );
    }

    public function testRemovesBareUrlNotAllowedAndKeepsPunctuation(): void
    {
        $allowed = 'https://bueno.example/viajes/operativos';
        $text = 'Entrá a https://malo.example/viajes/operativos, o a ' . $allowed . '.';

        self::assertSame(
            'Entrá a , o a ' . $allowed . '.',
            AssistantLinkGuard::sanitize($text, [$allowed]),
        );
    }

    public function testTextWithoutUrlsIsUnchanged(): void
    {
        $text = "Paso 1: abrí Viajes operativos.\nPaso 2: cerrá el viaje.";

        self::assertSame($text, AssistantLinkGuard::sanitize($text, ['https://x.example']));
    }

    public function testAllowedUrlsAreCollectedOnlyFromLinksAtAnyDepth(): void
    {
        $message = Message::tool(
            conversationId: 1,
            toolCallId: 'call_1',
            toolName: 'consultar_guia_de_uso',
            arguments: ['guide_key' => 'viajes.crear'],
            result: [
                'status' => 'found',
                'guide' => ['step' => 'No es un link https://no-va.example'],
                'links' => [
                    'guide' => 'https://guia.example/viajes/operativos/nuevo',
                    'related' => ['extra' => 'https://relacionada.example/viajes'],
                    'empty' => null,
                ],
            ],
        );

        $allowed = AssistantLinkGuard::allowedUrlsFromMessages([$message]);

        sort($allowed);
        self::assertSame([
            'https://guia.example/viajes/operativos/nuevo',
            'https://relacionada.example/viajes',
        ], $allowed);
    }
}
