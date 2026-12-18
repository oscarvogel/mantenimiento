<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Persistence;

use App\Application\Chatbot\Usage\UsageStore;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;

final readonly class CodeIgniterUsageStore implements UsageStore
{
    public function __construct(private BaseConnection $db) {}

    public function start(int $company, int $user, int $conversation): int
    {
        $owner = $this->db->table('conversaciones')->where([
            'empresa_id' => $company, 'usuario_id' => $user, 'id' => $conversation,
        ])->countAllResults();
        if ($owner !== 1 || ! $this->db->table('chatbot_consumo')->insert([
            'empresa_id' => $company, 'usuario_id' => $user, 'conversation_id' => $conversation,
            'status' => 'pending', 'created_at' => gmdate('Y-m-d H:i:s'),
        ])) {
            throw new RuntimeException('No se pudo registrar la consulta.');
        }
        return (int) $this->db->insertID();
    }

    public function finish(int $company, int $user, int $id, array $result): void
    {
        if (! $this->db->table('chatbot_consumo')->where([
            'empresa_id' => $company, 'usuario_id' => $user, 'id' => $id, 'status' => 'pending',
        ])->update($result) || $this->db->affectedRows() !== 1) {
            throw new RuntimeException('No se pudo registrar el consumo.');
        }
    }

    public function recent(int $company, int $user): array
    {
        $items = $this->db->table('chatbot_consumo')
            ->select('created_at, provider, model, tokens, cost, currency, status, conversation_id, duration_ms, prompt_bytes, calls')
            ->where(['empresa_id' => $company, 'usuario_id' => $user])
            ->orderBy('id', 'DESC')->get(100)->getResultArray();
        foreach ($items as &$item) {
            foreach (['tokens', 'conversation_id', 'duration_ms', 'prompt_bytes', 'calls'] as $field) {
                if (isset($item[$field])) {
                    $item[$field] = (int) $item[$field];
                }
            }
            if (isset($item['cost'])) {
                $item['cost'] = (string) $item['cost'];
            }
        }
        return $items;
    }
}
