<?php

declare(strict_types=1);

use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;
use App\Application\Chatbot\Usage\ChatUsage;
use App\Application\Chatbot\Usage\ProviderFactory;
use App\Application\Chatbot\Usage\ProviderPlan;
use App\Application\Identity\ActorContext;
use App\Database\Migrations\CreateChatbotUsage;
use App\Infrastructure\Chatbot\AI\MiniMaxStreamBuffer;
use App\Infrastructure\Chatbot\AI\CompanyProviderFactory;
use App\Infrastructure\Chatbot\Persistence\CodeIgniterUsageStore;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class ChatUsageTest extends TestCase
{
    private ChatUsage $usage;
    private ActorContext $actor;
    private AIProvider $provider;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            self::markTestSkipped('Se requiere sqlite3.');
        }
        $db = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $db->query('CREATE TABLE conversaciones (id INT PRIMARY KEY, empresa_id INT, usuario_id INT)');
        $db->query('INSERT INTO conversaciones VALUES (3,5,1),(4,6,1),(5,5,2)');
        require_once APPPATH . 'Database/Migrations/2026-12-18-120300_CreateChatbotUsage.php';
        (new CreateChatbotUsage(Database::forge($db)))->up();
        $this->actor = new ActorContext(1, 5, false, true, [], ['chatbot.usar', 'roles.editar'], []);
        $this->provider = $this->createStub(AIProvider::class);
        $factory = $this->createStub(ProviderFactory::class);
        $factory->method('forCompany')->willReturn(new ProviderPlan($this->provider, 'demo', 'modelo', true, 'USD', '1.25'));
        $this->usage = new ChatUsage(new CodeIgniterUsageStore($db), $factory);
    }

    public function testAggregatesRoundsAndScopesRecentRequests(): void
    {
        $this->provider->method('sendMessage')->willReturn(new AIResponse('respuesta', [], 123));
        $this->provider->method('sendMessageStreaming')->willReturn(new AIResponse('respuesta', [], 77));
        $this->usage->run($this->actor, 3, static function (AIProvider $provider) {
            $provider->sendMessage(['texto privado']);
            $provider->sendMessageStreaming(['texto privado']);
        });
        $data = $this->usage->overview($this->actor);
        self::assertCount(1, $data['items']);
        $row = $data['items'][0];
        self::assertSame(200, $row['tokens']);
        self::assertSame('0.00025', $row['cost']);
        self::assertSame('USD', $row['currency']);
        self::assertSame(2, $row['calls']);
        self::assertGreaterThan(0, $row['prompt_bytes']);
        self::assertStringNotContainsString('privado', json_encode($data));
        foreach ([[1,6],[2,5]] as [$user, $company]) {
            $other = new ActorContext($user, $company, false, true, [], ['chatbot.usar', 'roles.editar'], []);
            self::assertSame([], $this->usage->overview($other)['items']);
        }
    }

    public function testOverviewDeniedForNonAdmin(): void
    {
        $operator = new ActorContext(9, 5, false, true, [], ['chatbot.usar'], []);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Solo un administrador puede consultar el consumo y los costos.');
        $this->usage->overview($operator);
    }

    public function testMissingUsageAndFailureDoNotInventCost(): void
    {
        $this->provider->method('sendMessage')->willReturn(new AIResponse('ok'));
        $this->provider->method('sendMessageStreaming')->willThrowException(new RuntimeException('falló'));
        $this->usage->run($this->actor, 3, fn ($p) => $p->sendMessage([]));
        try {
            $this->usage->run($this->actor, 3, fn ($p) => $p->sendMessageStreaming([]));
            self::fail();
        } catch (RuntimeException $e) {
            self::assertSame('falló', $e->getMessage());
        }
        $rows = $this->usage->overview($this->actor)['items'];
        self::assertSame(['error','ok'], array_column($rows, 'status'));
        self::assertSame([null,null], array_column($rows, 'cost'));
    }

    public function testLocalResponsesAndForeignConversation(): void
    {
        $this->usage->run($this->actor, 3, fn () => 'local');
        $item = $this->usage->overview($this->actor)['items'][0];
        self::assertSame('local', $item['provider']);
        self::assertSame(0, $item['tokens']);
        $this->expectException(RuntimeException::class);
        $this->usage->run($this->actor, 4, fn () => 'prohibido');
    }

    public function testFinalUsageChunkAndDecimalPrecision(): void
    {
        $buffer = new MiniMaxStreamBuffer(null);
        $buffer->append("data: {\"choices\":[],\"usage\":{\"total_tokens\":800}}\n\n");
        self::assertSame(800, $buffer->accumulatedTokens());
        $plan = new ProviderPlan($this->provider, 'demo', 'modelo', true, 'USD', '0.000001');
        self::assertSame('0.000000000001', $plan->cost(1));
        self::assertNull((new ProviderPlan($this->provider, 'demo', 'modelo', true, 'USD', null))->cost(10));
    }

    public function testOwnProfileNeverBorrowsGlobalCredentialsOrPricing(): void
    {
        $previous = $_ENV;
        try {
            $_ENV['ai.company.928372.provider'] = 'openai';
            $_ENV['ai.company.928372.model'] = 'ejemplo';
            $_ENV['ai.company.928372.apiKey'] = 'solo-prueba';
            $_ENV['ai.company.928372.currency'] = 'USD';
            $_ENV['ai.company.928372.costPerMillion'] = '';
            $_ENV['ai.costPerMillion'] = '123';
            $factory = new CompanyProviderFactory();
            $plan = $factory->forCompany(928372);
            self::assertTrue($plan->ownKey);
            self::assertSame('ejemplo', $plan->model);
            self::assertNull($plan->cost(77));
            $_ENV['ai.company.928372.apiKey'] = '';
            $this->expectException(\App\Domain\Chatbot\ChatError::class);
            $factory->forCompany(928372);
        } finally {
            $_ENV = $previous;
        }
    }
}
