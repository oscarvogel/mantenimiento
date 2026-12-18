<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\AI\CompanyAiAccess;
use App\Application\Chatbot\Command\StartConversationCommand;
use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ChatError;
use App\Infrastructure\Identity\SessionActorContext;
use App\Presentation\ChatbotInput;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use Throwable;

final class Chatbot extends BaseController
{
    private function actor(): ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null) {
            throw new DomainException('No existe un contexto autenticado válido.');
        }

        return $actor;
    }

    private function aiActor(): ActorContext
    {
        $actor = $this->actor();
        if ($actor->isSuperAdmin() || ! $actor->hasPermission('chatbot.usar')) {
            throw ConfirmationError::denied();
        }
        (new CompanyAiAccess(db_connect()))->assertEnabledForCompany($actor->companyId());

        return $actor;
    }

    private function jsonError(Throwable $e, int $status = 422): ResponseInterface
    {
        return $this->response->setStatusCode($status)->setJSON([
            'error' => $e->getMessage(),
            'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
        ]);
    }

    private function jsonOk(array $data): ResponseInterface
    {
        return $this->response->setJSON($data + [
            'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
        ]);
    }

    public function index(): string|ResponseInterface
    {
        try {
            $actor = $this->aiActor();
        } catch (DomainException $e) {
            return $this->response->setStatusCode(403)->setBody($e->getMessage());
        }

        return $this->renderApp(
            actor: $actor,
            activeNavigation: 'chatbot',
            page: 'chatbot',
            title: 'Asistente IA',
            data: [],
        );
    }

    public function briefing(): ResponseInterface
    {
        try {
            $actor = $this->aiActor();

            if (! $actor->hasPermission('notificaciones.ver')) {
                return $this->jsonOk([
                    'briefing' => [
                        'available' => false,
                        'hasAttention' => false,
                        'level' => 'ok',
                        'headline' => 'Asistente disponible',
                        'unread' => 0,
                        'counts' => ['critical' => 0, 'warning' => 0, 'info' => 0],
                        'items' => [],
                        'moreCount' => 0,
                        'suggestions' => ['Ver estado de preventivos', 'Ver órdenes abiertas'],
                    ],
                ]);
            }

            $briefing = service('proactiveAssistantBriefing')->execute($actor);

            return $this->jsonOk(['briefing' => ['available' => true] + $briefing]);
        } catch (DomainException $e) {
            return $this->jsonError($e, $e->getMessage() === CompanyAiAccess::DISABLED_MESSAGE ? 403 : 422);
        } catch (Throwable $e) {
            log_message('error', 'Chatbot briefing error: ' . $e->getMessage());
            return $this->jsonError(new \RuntimeException('No se pudo obtener el resumen operativo.'), 500);
        }
    }

    /** Valida antes de llamar al proveedor o emitir el primer fragmento SSE. */
    private function postAction(callable $action): ?ResponseInterface
    {
        try {
            $actor = $this->aiActor();
            if (! service('chatRequestLimiter')->allow($actor)) {
                $this->response->setHeader('Retry-After', '60');
                return $this->jsonError(ChatError::rateLimited(), 429);
            }
            if ((int) $this->request->getHeaderLine('Content-Length') > 32768
                || $this->request->getFiles() !== []
                || str_contains(strtolower($this->request->getHeaderLine('Content-Type')), 'json')) {
                throw new DomainException('Enviá únicamente los campos del formulario.');
            }

            $post = $this->request->getPost();
            unset($post[csrf_token()]);
            return $action($actor, $post);
        } catch (ConfirmationError $e) {
            return $this->jsonError($e, $e->getCode());
        } catch (DomainException $e) {
            return $this->jsonError($e, $e->getMessage() === CompanyAiAccess::DISABLED_MESSAGE ? 403 : 422);
        } catch (ChatError $e) {
            return $this->jsonError($e);
        } catch (Throwable $e) {
            log_message('error', 'Chatbot: ' . $e::class);
            return $this->jsonError(new \RuntimeException('Error interno del asistente.'), 500);
        }
    }

    public function startConversation(): ResponseInterface
    {
        return $this->postAction(function (ActorContext $actor, array $post) {
            if ($post !== []) {
                throw new DomainException('No se admiten campos al iniciar una conversación.');
            }
            $result = service('startConversation')->execute($actor, new StartConversationCommand());
            return $this->jsonOk([
                'conversation' => [
                    'id' => $result->conversation->id,
                    'empresaId' => $result->conversation->empresaId,
                    'titulo' => $result->conversation->titulo,
                ],
            ]);
        });
    }

    public function sendMessage(): ResponseInterface
    {
        return $this->postAction(function (ActorContext $actor, array $post) {
            $command = ChatbotInput::message($post);
            $result = service('processMessage')->execute($actor, $command);
            return $this->jsonOk([
                'messages' => array_map(static fn ($m) => [
                    'id' => $m->id,
                    'role' => $m->role,
                    'content' => $m->content,
                ], $result->messages),
                'pendingToolCalls' => $result->pendingToolCalls,
            ]);
        });
    }

    public function confirmTool(): ResponseInterface
    {
        return $this->postAction(function (ActorContext $actor, array $post) {
            [$id, $action] = ChatbotInput::decision($post);
            return $this->jsonOk(service('chatConfirmation')->decide($actor, $id, $action));
        });
    }

    public function history(): ResponseInterface
    {
        try {
            $actor = $this->aiActor();
            $conversationId = (int) $this->request->getGet('conversationId');
            $offset = (int) ($this->request->getGet('offset') ?? 0);
            $limit = (int) ($this->request->getGet('limit') ?? 50);

            $database = db_connect();
            $convRepo = new \App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository($database);
            $companyId = $actor->companyId();
            if ($companyId === null) {
                return $this->jsonError(new DomainException('Sin empresa asociada.'), 422);
            }

            $conversation = $convRepo->findOwned($conversationId, $actor->userId(), $companyId);
            if ($conversation === null) {
                return $this->jsonError(ChatError::conversationAccessDenied(), 404);
            }

            $msgRepo = new \App\Infrastructure\Chatbot\Persistence\CodeIgniterMessageRepository($database);
            $messages = $msgRepo->findForConversation($conversationId, max(1, min(100, $limit)), max(0, $offset));
            $data = array_map(fn($m) => [
                'id' => $m->id,
                'role' => $m->role,
                'content' => $m->content,
                'createdAt' => $m->createdAt->format('c'),
            ], $messages);

            return $this->jsonOk(['messages' => $data]);
        } catch (DomainException $e) {
            return $this->jsonError($e, $e->getMessage() === CompanyAiAccess::DISABLED_MESSAGE ? 403 : 422);
        } catch (Throwable $e) {
            return $this->jsonError(new \RuntimeException('No se pudo leer la conversación.'), 500);
        }
    }

    public function sendMessageStream(): ?ResponseInterface
    {
        return $this->postAction(function (ActorContext $actor, array $post) {
            $command = ChatbotInput::message($post);
            $sse = new \App\Infrastructure\Chatbot\SSE\StreamingResponse($this->response);
            $sse->sendHeaders();
            try {
                $result = service('processMessage')->execute($actor, $command, $sse->sendChunk(...));
                if ($result->pendingToolCalls !== []) {
                    $sse->sendPendingTools($result->pendingToolCalls);
                }
                $finalContent = '';
                foreach ($result->messages as $message) {
                    if ($message->role === 'assistant') {
                        $finalContent = $message->content;
                    }
                }
                if ($finalContent !== '') {
                    $sse->sendFinal($finalContent);
                }
            } catch (ChatError $e) {
                $sse->sendError($e->getMessage());
            } catch (Throwable $e) {
                log_message('error', 'Chatbot SSE: ' . $e::class);
                $sse->sendError('Error interno del asistente.');
            }
            $sse->sendDone();
            return null;
        });
    }
}
