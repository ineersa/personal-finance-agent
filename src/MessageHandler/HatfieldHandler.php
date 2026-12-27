<?php

declare(strict_types=1);

namespace App\MessageHandler;

use Amp\Sync\LocalMutex;
use App\Chat\Attachments;
use App\Chat\ChartFiles;
use App\Chat\ChatTopic;
use App\Entity\HatfieldChat;
use App\Hatfield\Hatfield;
use App\Hatfield\SessionBusy;
use App\Mcp\ChartTools;
use App\Mcp\ReportTools;
use App\Message\CancelHatfield;
use App\Message\DeleteHatfield;
use App\Message\LeaveHatfield;
use App\Message\LoadHatfield;
use App\Message\PromptHatfield;
use App\Repository\HatfieldChatRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentMessageChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\AgentThoughtChunk;
use Ineersa\AcpSdk\Schema\SessionUpdate\Notice;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCall;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\UsageUpdate;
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

use function Amp\async;
use function Amp\delay;

/**
 * Shows what Hatfield sends; nothing of a conversation is stored here.
 *
 * @phpstan-type Item array{kind: string, text: string, title: string, status: string, input: mixed, chart: ?array{file: string, title: string}, report: ?array{file: string, title: string, bytes: int}}
 */
final readonly class HatfieldHandler
{
    public const string USER = 'user';
    public const string ASSISTANT = 'assistant';
    public const string THINKING = 'thinking';
    public const string TOOL = 'tool';
    public const string NOTICE = 'notice';
    public const string LOADING = 'loading';
    public const string READY = 'ready';
    public const string REPLYING = 'replying';

    private const float UPDATE_INTERVAL = 0.05;

    public function __construct(private Hatfield $hatfield, private HatfieldChatRepository $chats, private UserRepository $users, private EntityManagerInterface $entityManager, private HubInterface $hub, private ChatTopic $topic, private ChartFiles $charts, private Attachments $attachments, private Environment $twig, private LoggerInterface $logger)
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
        // Replying outside the handler acknowledges the message at once: a killed worker loses the reply but never asks
        // again, which could change records twice, and long replies do not keep Stop waiting in the queue.
        // From here on nothing may use a managed entity: the worker clears Doctrine between messages.
        async(fn () => $this->reply($chat, $message, $prefix))->ignore();
    }

    #[AsMessageHandler(fromTransport: Hatfield::TRANSPORT)]
    public function load(LoadHatfield $message): void
    {
        $chat = $this->chat($message);
        if (null === $chat) {
            return;
        }
        if (!$this->hatfield->isReplying($chat)) {
            // Also in pages that already show the chat: their Send waits for this too.
            $this->publish($chat, ['state' => self::LOADING]);
        }
        $items = [];
        $usage = null;
        /** @var ?\Closure(SessionUpdate): void $follow */
        $follow = null;
        try {
            $effort = $this->hatfield->load($chat, function (SessionUpdate $update) use ($chat, &$usage, &$items, &$follow): void {
                if ($this->showUsage($chat, $update, $usage)) {
                    return;
                }
                if (null !== $follow) {
                    $follow($update);

                    return;
                }
                if ($update instanceof AgentMessageChunk) {
                    // A stored message comes in one piece, and two can follow each other.
                    $items['message-'.\count($items)] = $this->item(self::ASSISTANT);
                }
                $this->apply($items, $update);
            });
        } catch (\Throwable $error) {
            $this->failed($chat, $error);
            $this->publish($chat, ['status' => '', 'notice' => 'The conversation could not be loaded. Reload the page to try again.']);

            return;
        }
        $replying = $this->hatfield->isReplying($chat);
        $this->publish($chat, ['items' => $items, 'reset' => !$replying || [] !== $items, 'effort' => $effort, 'status' => $replying ? 'Still replying…' : '', 'state' => $replying ? self::REPLYING : self::READY, 'partial' => $replying]);
        $follow = $this->follow($chat, $items);
    }

    #[AsMessageHandler(fromTransport: Hatfield::TRANSPORT)]
    public function cancel(CancelHatfield $message): void
    {
        $chat = $this->chat($message);
        if (null === $chat) {
            return;
        }
        if ($this->hatfield->isReplying($chat)) {
            $this->hatfield->cancel($chat);
        } else {
            // The worker was restarted during the reply: show what is left of it, so that the page can send again.
            $this->load(new LoadHatfield($message->chatId, $message->ownerId));
        }
    }

    #[AsMessageHandler(fromTransport: Hatfield::TRANSPORT)]
    public function leave(LeaveHatfield $message): void
    {
        $chat = $this->chat($message);
        if (null !== $chat) {
            $this->hatfield->leave($chat);
        }
    }

    #[AsMessageHandler(fromTransport: Hatfield::TRANSPORT)]
    public function delete(DeleteHatfield $message): void
    {
        $chat = $this->chat($message);
        if (null === $chat) {
            return;
        }
        $this->hatfield->cancel($chat);
        $items = [];
        try {
            // Only the conversation knows its charts and reports.
            $this->hatfield->load($chat, function (SessionUpdate $update) use (&$items): void { $this->apply($items, $update); });
        } catch (\Throwable $error) {
            // A conversation that is damaged or gone must still be deletable.
            $this->failed($chat, $error);
        }
        try {
            $this->hatfield->delete($chat);
            $this->charts->remove(ChartTools::directory($chat->user), array_values(array_filter(array_map(static fn (array $item): ?string => $item['chart']['file'] ?? $item['report']['file'] ?? null, $items), is_string(...))));
            $this->attachments->remove($chat->id);
            $this->chats->remove($chat);
        } catch (\Throwable $error) {
            $this->failed($chat, $error);
            $this->publish($chat, ['deleted' => false]);

            return;
        }
        $this->publish($chat, ['deleted' => true]);
    }

    private function reply(HatfieldChat $chat, PromptHatfield $message, string $prefix): void
    {
        $items = [];
        $shown = [];
        $waiting = null;
        $status = null;
        $usage = null;
        /** @var ?\Closure(SessionUpdate): void $follow */
        $follow = null;
        $lastUpdate = 0.0;
        // The SDK handles updates at the same time; the page must get them one by one and in order.
        $publishing = new LocalMutex();
        /** @param Item $item */
        $show = function (string $key, array $item) use ($chat, $prefix, &$shown, &$waiting): void {
            // Appending an ID that is already last replaces it. A tool call has the same ID in a page reloaded mid-reply.
            $this->publish($chat, ['items' => [(self::TOOL === $item['kind'] ? '' : $prefix).$key => $item], 'replace' => self::ASSISTANT !== $item['kind'] && isset($shown[$key])]);
            $shown[$key] = true;
            $waiting = null;
        };
        $notice = '';
        try {
            $reason = $this->hatfield->prompt($chat, $message->question, $message->effort, function (SessionUpdate $update) use ($chat, $show, $publishing, &$usage, &$items, &$waiting, &$status, &$lastUpdate, &$follow): void {
                if ($this->showUsage($chat, $update, $usage)) {
                    return;
                }
                if (null !== $follow) {
                    $follow($update);

                    return;
                }
                if ($update instanceof UserMessageChunk) {
                    return; // The question is shown already.
                }
                $key = $this->apply($items, $update);
                $lock = $publishing->acquire();
                try {
                    $stage = match (true) {
                        $update instanceof AgentThoughtChunk => 'Thinking…',
                        $update instanceof AgentMessageChunk => 'Writing…',
                        $update instanceof ToolCall => 'Working…',
                        $update instanceof Notice => 'Trying again…', // Hatfield repeats a request the model did not answer.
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
                } finally {
                    $lock->release();
                }
            });
            $notice = match ($reason) {
                StopReason::EndTurn => '',
                StopReason::Cancelled => 'Stopped.',
                default => 'The reply ended early.',
            };
        } catch (SessionBusy) {
            $notice = 'Still replying. Your message was not sent.';
        } catch (\Throwable $error) {
            $this->failed($chat, $error);
            $notice = 'The reply could not be completed.';
        }
        $publishing->acquire()->release();
        $follow = $this->follow($chat, $items, $prefix);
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

    /**
     * Shows what Hatfield sends without a question, when a background command has ended. Nothing says when that is over,
     * so the page can send meanwhile, and the last piece is shown without waiting for another one.
     *
     * @param array<string, Item> $items the messages that the page shows already
     *
     * @return \Closure(SessionUpdate): void
     */
    private function follow(HatfieldChat $chat, array &$items, string $prefix = ''): \Closure
    {
        $shown = array_fill_keys(array_keys($items), true);
        $complete = array_key_last($items);
        $changed = [];
        $publishing = false;

        return function (SessionUpdate $update) use ($chat, $prefix, $complete, &$items, &$shown, &$changed, &$publishing): void {
            if ($update instanceof AgentMessageChunk && array_key_last($items) === $complete) {
                $items['message-'.\count($items)] = $this->item(self::ASSISTANT);
            }
            $key = $this->apply($items, $update);
            if ($update instanceof Notice) {
                $key = 'message-'.\count($items);
                $items[$key] = $this->item(self::NOTICE, $update->title);
            }
            if (null === $key) {
                return;
            }
            $changed[$key] = true;
            if ($publishing) {
                return;
            }
            $publishing = true;
            async(function () use ($chat, $prefix, &$items, &$shown, &$changed, &$publishing): void {
                try {
                    while ([] !== $changed) {
                        delay(self::UPDATE_INTERVAL);
                        $keys = array_keys($changed);
                        $changed = [];
                        foreach ($keys as $key) {
                            $this->publish($chat, ['items' => [(self::TOOL === $items[$key]['kind'] ? '' : $prefix).$key => $items[$key]], 'replace' => isset($shown[$key]), 'partial' => !isset($shown[$key])]);
                            $shown[$key] = true;
                        }
                    }
                } finally {
                    $publishing = false;
                }
            })->ignore();
        };
    }

    /** @return bool whether the update was about the context, which is no part of the conversation */
    private function showUsage(HatfieldChat $chat, SessionUpdate $update, ?UsageUpdate &$shown): bool
    {
        if (!$update instanceof UsageUpdate) {
            return false;
        }
        if ($update->used !== $shown?->used || $update->size !== $shown->size) {
            $shown = $update;
            $this->publish($chat, ['usage' => $update]);
        }

        return true;
    }

    private function chat(PromptHatfield|LoadHatfield|CancelHatfield|LeaveHatfield|DeleteHatfield $message): ?HatfieldChat
    {
        $owner = $this->users->find($message->ownerId);

        if (null === $owner) {
            return null;
        }
        // Another running action can keep an older copy with the previous currency.
        $this->entityManager->refresh($owner);

        return $this->chats->owned($owner, $message->chatId);
    }

    /**
     * @param array<string, Item> $items
     *
     * @return ?string the key of the item that changed
     */
    private function apply(array &$items, SessionUpdate $update): ?string
    {
        if ($update instanceof UserMessageChunk || $update instanceof AgentMessageChunk || $update instanceof AgentThoughtChunk) {
            $kind = match (true) {
                $update instanceof UserMessageChunk => self::USER,
                $update instanceof AgentThoughtChunk => self::THINKING,
                default => self::ASSISTANT,
            };
            $text = $update->content instanceof Text ? $update->content->text : '';
            if (self::THINKING === $kind && '' === $text) {
                return null;
            }
            $key = array_key_last($items);
            if (null === $key || self::USER === $kind || $items[$key]['kind'] !== $kind) {
                $key = 'message-'.\count($items);
                $items[$key] = $this->item($kind);
            }
            $items[$key]['text'] .= $text;
            if (self::THINKING === $kind && '' === trim($items[$key]['text'])) {
                return null;
            }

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
        if (Hatfield::MCP_SERVER.'_'.ReportTools::NAME === $items[$key]['title'] && ToolCallStatus::Completed->value === $items[$key]['status']) {
            $report = json_decode($items[$key]['text'], true);
            if (\is_array($report) && \is_string($report[ReportTools::FILE] ?? null) && \is_string($report[ReportTools::TITLE] ?? null) && \is_int($report[ReportTools::BYTES] ?? null) && Uuid::isValid(basename($report[ReportTools::FILE], '.pdf'))) {
                $items[$key]['report'] = ['file' => $report[ReportTools::FILE], 'title' => $report[ReportTools::TITLE], 'bytes' => $report[ReportTools::BYTES]];
            }
        }

        return $key;
    }

    /** @return Item */
    private function item(string $kind, string $text = ''): array
    {
        return ['kind' => $kind, 'text' => $text, 'title' => '', 'status' => '', 'input' => null, 'chart' => null, 'report' => null];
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
