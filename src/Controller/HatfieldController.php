<?php

declare(strict_types=1);

namespace App\Controller;

use App\Chat\Attachments;
use App\Chat\ChartFiles;
use App\Chat\ChatSearch;
use App\Chat\ReasoningEffort;
use App\Entity\HatfieldChat;
use App\Entity\User;
use App\Hatfield\ConversationSearch;
use App\Mcp\ChartTools;
use App\Message\CancelHatfield;
use App\Message\DeleteHatfield;
use App\Message\LeaveHatfield;
use App\Message\LoadHatfield;
use App\Message\PromptHatfield;
use App\MessageHandler\HatfieldHandler;
use App\Repository\HatfieldChatRepository;
use App\Security\FinanceRecordVoter;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\Turbo\TurboBundle;

#[IsGranted(FinanceRecordVoter::ACCESS)]
final class HatfieldController extends AbstractController
{
    public const string NEW_ROUTE = 'admin_chat';
    public const string CHAT_ROUTE = 'admin_chat_show';
    public const string PROMPT_ROUTE = 'app_chat_prompt';
    public const string LOAD_ROUTE = 'app_chat_load';
    public const string CANCEL_ROUTE = 'app_chat_cancel';
    public const string LEAVE_ROUTE = 'app_chat_leave';
    public const string FAVOURITE_ROUTE = 'app_chat_favourite';
    public const string DELETE_ROUTE = 'app_chat_delete';
    public const string SEARCH_ROUTE = 'app_chat_search';
    public const string CHART_ROUTE = 'app_chat_chart';
    public const string REPORT_ROUTE = 'app_chat_report';
    public const string IMAGE_ROUTE = 'app_chat_image';
    public const string CSRF = 'chat';
    public const string QUESTION = 'question';
    public const string FILES = 'files';
    public const string IMAGES = 'images';
    public const string EFFORT = 'effort';
    public const string FAVOURITE = 'favourite';

    private const int TITLE_LENGTH = 80;
    private const int SEARCH_LIMIT = 20;

    public function __construct(private readonly HatfieldChatRepository $chats, private readonly MessageBusInterface $bus)
    {
    }

    /** The page gets its ID before the first message, so the reply can stream into it without a redirect. */
    #[AdminRoute('/chat', name: 'chat', options: ['methods' => [Request::METHOD_GET]])]
    public function new(): Response
    {
        return $this->redirectToRoute(self::CHAT_ROUTE, ['id' => Uuid::v7()->toRfc4122()]);
    }

    #[AdminRoute('/chat/{id}', name: 'chat_show', options: ['methods' => [Request::METHOD_GET], 'requirements' => ['id' => Requirement::UUID_V7]])]
    public function show(string $id, #[CurrentUser] User $user, Attachments $attachments): Response
    {
        $chat = $this->find($id, $user);

        return $this->render('hatfield/index.html.twig', ['chat_id' => $id, 'next_image' => $attachments->nextImage($id), 'state' => null === $chat ? HatfieldHandler::READY : HatfieldHandler::LOADING]);
    }

    #[Route('/home/chat/{id}/prompt', name: self::PROMPT_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF)]
    public function prompt(string $id, Request $request, #[CurrentUser] User $user, EntityManagerInterface $entityManager, Attachments $attachments): Response
    {
        $question = trim($request->getPayload()->getString(self::QUESTION));
        $effort = $request->getPayload()->getEnum(self::EFFORT, ReasoningEffort::class);
        if (null === $effort) {
            throw new UnprocessableEntityHttpException('Choose a supported reasoning level.');
        }
        // The browser sends an empty part when no file is chosen.
        $files = array_filter($request->files->all(self::FILES), static fn (mixed $file): bool => $file instanceof UploadedFile);
        if ('' !== $question || [] !== $files) {
            $created = null === $this->find($id, $user);
            try {
                $question = $attachments->save($id, $question, $files, array_filter($request->files->all(self::IMAGES), static fn (mixed $file): bool => $file instanceof UploadedFile));
            } catch (\DomainException $error) {
                // A failed submission leaves the text and the files in the message box.
                return $this->turboStream('hatfield/update.stream.html.twig', ['chat_id' => $id, 'notice' => $error->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if ($created) {
                $entityManager->persist(new HatfieldChat($id, $user, mb_strimwidth(Attachments::plain($question), 0, self::TITLE_LENGTH, '…')));
                $entityManager->flush();
            }
            $this->bus->dispatch(new PromptHatfield($id, (int) $user->getId(), $question, $effort));
            if ($created) {
                return $this->turboStream('hatfield/created.stream.html.twig', ['retained' => $this->chats->navigationSelection($user, $id), 'selected' => $id]);
            }
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** Asks the worker to show the conversation; the answer arrives as a live update. */
    #[Route('/home/chat/{id}/load', name: self::LOAD_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_GET])]
    public function load(string $id, #[CurrentUser] User $user): Response
    {
        if (null !== $this->find($id, $user)) {
            $this->bus->dispatch(new LoadHatfield($id, (int) $user->getId()));
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/home/chat/{id}/cancel', name: self::CANCEL_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF)]
    public function cancel(string $id, #[CurrentUser] User $user): Response
    {
        $this->find($id, $user) ?? throw $this->createNotFoundException();
        $this->bus->dispatch(new CancelHatfield($id, (int) $user->getId()));

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /** The page sends this when it goes away, also for a chat without a message. */
    #[Route('/home/chat/{id}/leave', name: self::LEAVE_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF)]
    public function leave(string $id, #[CurrentUser] User $user): Response
    {
        if (null !== $this->find($id, $user)) {
            $this->bus->dispatch(new LeaveHatfield($id, (int) $user->getId()));
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/home/chat/{id}/favourite', name: self::FAVOURITE_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF)]
    public function favourite(string $id, Request $request, #[CurrentUser] User $user, EntityManagerInterface $entityManager): Response
    {
        $chat = $this->find($id, $user) ?? throw $this->createNotFoundException();
        $chat->favourite = $request->getPayload()->getBoolean(self::FAVOURITE);
        $entityManager->flush();

        return $this->redirectToRoute(self::CHAT_ROUTE, ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** Hatfield deletes the conversation first; the worker then removes the chat and its row in every open page. */
    #[Route('/home/chat/{id}/delete', name: self::DELETE_ROUTE, requirements: ['id' => Requirement::UUID_V7], methods: [Request::METHOD_POST])]
    #[IsCsrfTokenValid(self::CSRF)]
    public function delete(string $id, #[CurrentUser] User $user): Response
    {
        $this->find($id, $user) ?? throw $this->createNotFoundException();
        $this->bus->dispatch(new DeleteHatfield($id, (int) $user->getId()));

        return $this->turboStream('hatfield/deleting.stream.html.twig', ['chat_id' => $id]);
    }

    #[Route('/home/chat/search', name: self::SEARCH_ROUTE, methods: [Request::METHOD_GET])]
    public function search(ConversationSearch $conversations, #[CurrentUser] User $user, #[MapQueryString(validationFailedStatusCode: Response::HTTP_UNPROCESSABLE_ENTITY)] ChatSearch $search = new ChatSearch()): Response
    {
        $response = $this->render('chat/search_results.html.twig', ['query' => trim($search->q), 'results' => $conversations->search($user, $search->q, self::SEARCH_LIMIT), 'limit' => self::SEARCH_LIMIT]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/home/chat/chart/{file}', name: self::CHART_ROUTE, requirements: ['file' => '[0-9a-f-]{36}\.html'], methods: [Request::METHOD_GET])]
    public function chart(string $file, #[CurrentUser] User $user, ChartFiles $files): StreamedResponse
    {
        return $files->response(ChartTools::directory($user), $file);
    }

    #[Route('/home/chat/report/{file}', name: self::REPORT_ROUTE, requirements: ['file' => '[0-9a-f-]{36}\.pdf'], methods: [Request::METHOD_GET])]
    public function report(string $file, #[CurrentUser] User $user, ChartFiles $files): StreamedResponse
    {
        return $files->download(ChartTools::directory($user), $file);
    }

    #[Route('/home/chat/{id}/image/{file}', name: self::IMAGE_ROUTE, requirements: ['id' => Requirement::UUID_V7, 'file' => 'pasted-image-\d+\.(jpg|png|gif|webp)'], methods: [Request::METHOD_GET])]
    public function image(string $id, string $file, #[CurrentUser] User $user, Attachments $attachments): Response
    {
        $this->find($id, $user) ?? throw $this->createNotFoundException();

        return $attachments->image($id, $file);
    }

    /** @param array<string, mixed> $variables */
    private function turboStream(string $template, array $variables, int $status = Response::HTTP_OK): Response
    {
        return $this->render($template, $variables, new Response(status: $status, headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE]));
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
