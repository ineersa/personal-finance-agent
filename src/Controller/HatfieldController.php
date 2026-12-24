<?php

declare(strict_types=1);

namespace App\Controller;

use App\Chat\ChartFiles;
use App\Chat\ChatModel;
use App\Chat\ReasoningEffort;
use App\Entity\HatfieldChat;
use App\Entity\User;
use App\Mcp\ChartTools;
use App\Message\CancelHatfield;
use App\Message\LoadHatfield;
use App\Message\PromptHatfield;
use App\MessageHandler\HatfieldHandler;
use App\Repository\HatfieldChatRepository;
use App\Security\FinanceRecordVoter;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[IsGranted(FinanceRecordVoter::ACCESS)]
final class HatfieldController extends AbstractController
{
    public const string NEW_ROUTE = 'admin_hatfield';
    public const string CHAT_ROUTE = 'admin_hatfield_chat';
    public const string PROMPT_ROUTE = 'app_hatfield_prompt';
    public const string LOAD_ROUTE = 'app_hatfield_load';
    public const string CANCEL_ROUTE = 'app_hatfield_cancel';
    public const string CHART_ROUTE = 'app_hatfield_chart';
    public const string CSRF = 'hatfield';
    public const string QUESTION = 'question';
    public const string EFFORT = 'effort';

    private const int TITLE_LENGTH = 80;

    public function __construct(private readonly HatfieldChatRepository $chats, private readonly MessageBusInterface $bus, #[Autowire('%env(LOCAL_MODEL_NAME)%')] private readonly string $localModel)
    {
    }

    /** The page gets its ID before the first message, so the reply can stream into it without a redirect. */
    #[AdminRoute('/hatfield', name: 'hatfield', options: ['methods' => [Request::METHOD_GET]])]
    public function new(): Response
    {
        return $this->redirectToRoute(self::CHAT_ROUTE, ['id' => Uuid::v7()->toRfc4122()]);
    }

    #[AdminRoute('/hatfield/{id}', name: 'hatfield_chat', options: ['methods' => [Request::METHOD_GET], 'requirements' => ['id' => Requirement::UUID_V7]])]
    public function show(string $id, #[CurrentUser] User $user): Response
    {
        if ('' === $this->localModel) {
            throw $this->createNotFoundException('Configure a local model first.');
        }
        $chat = $this->find($id, $user);

        return $this->render('hatfield/index.html.twig', ['chat_id' => $id, 'recent' => $this->chats->recent($user), 'state' => null === $chat ? HatfieldHandler::READY : HatfieldHandler::LOADING]);
    }

    #[Route('/home/hatfield/{id}/prompt', name: self::PROMPT_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF)]
    public function prompt(string $id, Request $request, #[CurrentUser] User $user, EntityManagerInterface $entityManager): Response
    {
        $question = trim($request->getPayload()->getString(self::QUESTION));
        $effort = $request->getPayload()->getEnum(self::EFFORT, ReasoningEffort::class);
        if (null === $effort || !\in_array($effort, ChatModel::Local->efforts(), true)) {
            throw new UnprocessableEntityHttpException('Choose a supported reasoning level.');
        }
        if ('' !== $question) {
            if (null === $this->find($id, $user)) {
                $entityManager->persist(new HatfieldChat($id, $user, mb_strimwidth($question, 0, self::TITLE_LENGTH, '…')));
                $entityManager->flush();
            }
            $this->bus->dispatch(new PromptHatfield($id, (int) $user->getId(), $question, $effort));
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** Asks the worker to show the conversation; the answer arrives as a live update. */
    #[Route('/home/hatfield/{id}/load', name: self::LOAD_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_GET])]
    public function load(string $id, #[CurrentUser] User $user): Response
    {
        if (null !== $this->find($id, $user)) {
            $this->bus->dispatch(new LoadHatfield($id, (int) $user->getId()));
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/home/hatfield/{id}/cancel', name: self::CANCEL_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF)]
    public function cancel(string $id, #[CurrentUser] User $user): Response
    {
        $this->find($id, $user) ?? throw $this->createNotFoundException();
        $this->bus->dispatch(new CancelHatfield($id, (int) $user->getId()));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/home/hatfield/chart/{file}', name: self::CHART_ROUTE, requirements: ['file' => '[0-9a-f-]{36}\.html'], methods: [Request::METHOD_GET])]
    public function chart(string $file, #[CurrentUser] User $user, ChartFiles $files): StreamedResponse
    {
        return $files->response(ChartTools::directory($user), $file);
    }

    /** A free ID is a new chat; one that belongs to somebody else does not exist for this user. */
    private function find(string $id, User $user): ?HatfieldChat
    {
        $chat = $this->chats->find($id);
        if (null !== $chat && $chat->user !== $user) {
            throw $this->createNotFoundException();
        }

        return $chat;
    }
}
