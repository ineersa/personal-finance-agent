<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Chat\ChatTopic;
use App\Entity\HatfieldChat;
use App\Hatfield\Hatfield;
use App\Hatfield\SessionBusy;
use App\Mcp\ChartTools;
use App\Message\CancelHatfield;
use App\Message\LoadHatfield;
use App\Message\PromptHatfield;
use App\Repository\HatfieldChatRepository;
use App\Repository\UserRepository;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UserMessageChunk;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Shows what Hatfield sends; nothing of a conversation is stored here.
 *
 * @phpstan-type Item array{kind: string, text: string, title: string, status: string, input: mixed, chart: ?array{file: string, title: string}}
 */
final readonly class HatfieldHandler
{
    public const string USER = 'user';
    public const string ASSISTANT = 'assistant';
    public const string TOOL = 'tool';
    public const string LOADING = 'loading';
    public const string READY = 'ready';
    public const string REPLYING = 'replying';

    private const float UPDATE_INTERVAL = 0.05;

    public function __construct(private Hatfield $hatfield, private HatfieldChatRepository $chats, private UserRepository $users, private HubInterface $hub, private ChatTopic $topic, private Environment $twig, private LoggerInterface $logger)
    {
    }

    #[AsMessageHandler(fromTransport: Hatfield::TRANSPORT)]
    public function prompt(PromptHatfield $message): void
    {
        $chat = $this->chat($message);
        if (null === $chat) {
            return;
        }
        if ($this->hatfield->isReplying($chat)) {
            $this->publish($chat, ['notice' => 'Still replying. Your message was not sent.']);

            return;
        }
        $prefix = Uuid::v7()->toRfc4122().'-';
        $question = $this->item(self::USER, $message->question);
        $this->publish($chat, ['items' => [$prefix.'question' => $question], 'status' => 'Starting…', 'state' => self::REPLYING, 'notice' => '']);

        $items = [];
        $shown = [];
        $waiting = null;
        $status = null;
        $lastUpdate = 0.0;
        /** @param Item $item */
        $show = function (string $key, array $item) use ($chat, $prefix, &$shown, &$waiting): void {
            // Appending an ID that is already last replaces it, also in a page that was reloaded mid-reply.
            $this->publish($chat, ['items' => [$prefix.$key => $item], 'replace' => self::TOOL === $item['kind'] && isset($shown[$key])]);
            $shown[$key] = true;
            $waiting = null;
        };
        $notice = '';
        try {
            $reason = $this->hatfield->prompt($chat, $message->question, $message->effort, function (SessionUpdate $update) use ($chat, $show, &$items, &$waiting, &$status, &$lastUpdate): void {
                $key = $this->apply($items, $update);
                $stage = match (true) {
                    $update instanceof AgentThoughtChunk => 'Thinking…',
                    $update instanceof AgentMessageChunk => 'Writing…',
                    $update instanceof ToolCall => 'Working…',
                    default => $status,
                };
                if ($stage !== $status) {
                    $status = $stage;
                    $this->publish($chat, ['status' => $status]);
                }
                if (null === $key) {
                    return;
                }
                if (null !== $waiting && $waiting !== $key) {
                    $show($waiting, $items[$waiting]);
                }
                if (self::TOOL !== $items[$key]['kind'] && microtime(true) - $lastUpdate < self::UPDATE_INTERVAL) {
                    $waiting = $key;

                    return;
                }
                $show($key, $items[$key]);
                $lastUpdate = microtime(true);
            });
            $notice = match ($reason) {
                StopReason::EndTurn => '',
                StopReason::Cancelled => 'Stopped.',
                default => 'The reply ended early.',
            };
        } catch (SessionBusy) {
            $notice = 'The conversation was still loading. Your message was not sent.';
        } catch (\Throwable $error) {
            $this->failed($chat, $error);
            $notice = 'The reply could not be completed.';
        }
        if (null !== $waiting) {
            $show($waiting, $items[$waiting]);
        }
        foreach ($items as $key => $item) {
            if (self::TOOL === $item['kind'] && !\in_array($item['status'], [ToolCallStatus::Completed->value, ToolCallStatus::Failed->value], true)) {
                $show($key, ['status' => ToolCallStatus::Failed->value] + $item);
            }
        }
        $this->publish($chat, ['status' => '', 'state' => self::READY, 'notice' => $notice, 'finished' => true]);
    }

    #[AsMessageHandler(fromTransport: Hatfield::TRANSPORT)]
    public function load(LoadHatfield $message): void
    {
        $chat = $this->chat($message);
        if (null === $chat) {
            return;
        }
        $items = [];
        try {
            $effort = $this->hatfield->load($chat, function (SessionUpdate $update) use (&$items): void { $this->apply($items, $update); });
        } catch (SessionBusy) {
            // A load that is already running shows its result in every open page of this chat.
            if ($this->hatfield->isReplying($chat)) {
                $this->publish($chat, ['state' => self::REPLYING, 'partial' => true]);
            }

            return;
        } catch (\Throwable $error) {
            $this->failed($chat, $error);
            $this->publish($chat, ['status' => '', 'notice' => 'The conversation could not be loaded. Reload the page to try again.']);

            return;
        }
        $this->publish($chat, ['items' => $items, 'reset' => true, 'effort' => $effort, 'status' => '', 'state' => self::READY]);
    }

    #[AsMessageHandler(fromTransport: Hatfield::TRANSPORT)]
    public function cancel(CancelHatfield $message): void
    {
        $chat = $this->chat($message);
        if (null !== $chat) {
            $this->hatfield->cancel($chat);
        }
    }

    private function chat(PromptHatfield|LoadHatfield|CancelHatfield $message): ?HatfieldChat
    {
        $owner = $this->users->find($message->ownerId);

        return null === $owner ? null : $this->chats->owned($owner, $message->chatId);
    }

    /**
     * @param array<string, Item> $items
     *
     * @return ?string the key of the item that changed
     */
    private function apply(array &$items, SessionUpdate $update): ?string
    {
        if ($update instanceof UserMessageChunk || $update instanceof AgentMessageChunk) {
            $kind = $update instanceof UserMessageChunk ? self::USER : self::ASSISTANT;
            $key = array_key_last($items);
            if (null === $key || self::USER === $kind || $items[$key]['kind'] !== $kind) {
                $key = 'message-'.\count($items);
                $items[$key] = $this->item($kind);
            }
            $items[$key]['text'] .= $update->content instanceof Text ? $update->content->text : '';

            return $key;
        }
        if (!$update instanceof ToolCall && !$update instanceof ToolCallUpdate) {
            return null;
        }
        $key = $update->toolCallId;
        $items[$key] ??= $this->item(self::TOOL);
        if (\is_string($update->title)) {
            $items[$key]['title'] = $update->title;
        }
        if (null !== $update->status) {
            $items[$key]['status'] = $update->status instanceof ToolCallStatus ? $update->status->value : (string) json_encode($update->status);
        }
        $items[$key]['input'] = $update->rawInput ?? $items[$key]['input'];
        if (\is_array($update->content)) {
            $items[$key]['text'] = implode("\n", array_map(static fn (mixed $content): string => $content instanceof Content && $content->content instanceof Text ? $content->content->text : '', $update->content));
        }
        if (Hatfield::MCP_SERVER.'_'.ChartTools::NAME === $items[$key]['title'] && ToolCallStatus::Completed->value === $items[$key]['status']) {
            $chart = json_decode($items[$key]['text'], true);
            if (\is_array($chart) && \is_string($chart[ChartTools::FILE] ?? null) && \is_string($chart[ChartTools::TITLE] ?? null) && Uuid::isValid(basename($chart[ChartTools::FILE], '.html'))) {
                $items[$key]['chart'] = ['file' => $chart[ChartTools::FILE], 'title' => $chart[ChartTools::TITLE]];
            }
        }

        return $key;
    }

    /** @return Item */
    private function item(string $kind, string $text = ''): array
    {
        return ['kind' => $kind, 'text' => $text, 'title' => '', 'status' => '', 'input' => null, 'chart' => null];
    }

    private function failed(HatfieldChat $chat, \Throwable $error): void
    {
        // Messages can quote the conversation; the class and code are enough to find it in Hatfield's private log.
        $this->logger->error('Hatfield action failed.', ['chat_id' => $chat->id, 'exception' => $error::class, 'code' => $error->getCode()]);
    }

    /** @param array<string, mixed> $variables */
    private function publish(HatfieldChat $chat, array $variables): void
    {
        try {
            $this->hub->publish(new Update($this->topic->forUser($chat->user), $this->twig->render('hatfield/update.stream.html.twig', ['chat_id' => $chat->id, ...$variables]), true));
        } catch (\Throwable $error) {
            $this->logger->warning('Hatfield live update unavailable.', ['chat_id' => $chat->id, 'exception' => $error::class]);
        }
    }
}
