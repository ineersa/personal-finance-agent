<?php

declare(strict_types=1);

namespace App\Hatfield;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Amp\Sync\LocalKeyedMutex;
use Amp\Sync\LocalSemaphore;
use Amp\TimeoutCancellation;
use App\Chat\ReasoningEffort;
use App\Entity\HatfieldChat;
use App\Repository\HatfieldChatRepository;
use App\Security\FinanceTokenHandler;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ClientSessionCapabilities;
use Ineersa\AcpSdk\Schema\CloseSessionRequest;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\DeleteSessionRequest;
use Ineersa\AcpSdk\Schema\HttpHeader;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\McpServer\Http;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\NoticeCapabilities;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionConfigOption\Select;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\SetSessionConfigOptionRequest\ValueId;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Transport\StreamTransport;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\Socket\connect;

/**
 * Owns the connection to `hatfield acp`, which runs in its own container: one process for all chats. It starts with the
 * first action and ends with the connection; the next action connects again.
 */
final class Hatfield
{
    public const string TRANSPORT = 'hatfield';
    public const string MCP_SERVER = 'finance';
    public const ReasoningEffort DEFAULT_EFFORT = ReasoningEffort::High;

    private const string PROJECT = '/hatfield/project';
    /** Reached through hatfield-proxy, the only way out of Hatfield's network. */
    private const string MCP_URL = 'http://hatfield-proxy:8080/mcp';
    /** Hatfield's own limit is 30 seconds, and an import can take longer. A version that does not know the key ignores it. */
    private const string MCP_TIMEOUT_KEY = 'hatfield.timeoutMs';
    private const int MCP_TIMEOUT_MS = 600_000;
    private const string SOCKET = 'unix:///run/hatfield/acp.sock';
    private const string EFFORT_OPTION = 'effort';
    /** Hatfield's name for no reasoning. */
    private const string EFFORT_OFF = 'off';
    private const int TIMEOUT = 60;
    /** A reload or a quick return keeps the session, and with it the background commands that it runs. */
    private const int CLOSE_AFTER_SECONDS = 30;
    /** An open session takes about 425 MB in Hatfield, which has 4 GB for these and up to five replies. The oldest is closed, also when a page still shows it. */
    private const int MAX_UNUSED = 4;
    /** With the unused ones this stays below the memory limit of Hatfield's container; more replies wait. */
    private const int MAX_REPLYING = 5;

    /** @var ?Future<ClientConnection> shared by actions that start at the same time */
    private ?Future $connection = null;
    /** @var array<string, string> the instructions of each open session, per chat */
    private array $open = [];
    /** @var array<string, HatfieldChat> open chats without a reply, oldest first */
    private array $unused = [];
    /** @var array<string, string> the timer that closes each chat whose page was left */
    private array $left = [];
    /** @var array<string, DeferredCancellation> the running reply, per chat */
    private array $running = [];
    /** @var array<string, \Closure(SessionUpdate): void> per session, also after the reply: Hatfield continues by itself when a background command ends */
    private array $replies = [];
    /** @var array<string, \Closure(SessionUpdate): void> per session; a load repeats the conversation, also during a reply */
    private array $loads = [];
    /** Opening, loading and closing the same chat take turns. */
    private readonly LocalKeyedMutex $locks;
    private readonly LocalSemaphore $slots;

    public function __construct(private readonly HatfieldChatRepository $chats, private readonly FinanceTokenHandler $tokens)
    {
        $this->locks = new LocalKeyedMutex();
        $this->slots = new LocalSemaphore(self::MAX_REPLYING);
    }

    public function isReplying(HatfieldChat $chat): bool
    {
        return isset($this->running[$chat->id]);
    }

    /**
     * @param \Closure(SessionUpdate): void $onUpdate receives the stored conversation, and then what comes without a question
     *
     * @return ReasoningEffort the level Hatfield keeps with the session
     */
    public function load(HatfieldChat $chat, \Closure $onUpdate): ReasoningEffort
    {
        if (null === $chat->sessionId) {
            return self::DEFAULT_EFFORT;
        }
        $this->use($chat);
        $lock = $this->locks->acquire($chat->id);
        $this->loads[$chat->sessionId] = $onUpdate;
        try {
            foreach ($this->open($chat, true) as $option) {
                if ($option instanceof Select && self::EFFORT_OPTION === $option->id) {
                    return self::EFFORT_OFF === $option->currentValue ? ReasoningEffort::None : ReasoningEffort::from($option->currentValue);
                }
            }

            return self::DEFAULT_EFFORT;
        } finally {
            unset($this->loads[$chat->sessionId]);
            if (!$this->isReplying($chat)) {
                $this->replies[$chat->sessionId] = $onUpdate;
            }
            $this->keep($chat);
            $lock->release();
        }
    }

    /** @param \Closure(SessionUpdate): void $onUpdate receives this reply, and then what comes without a question */
    public function prompt(HatfieldChat $chat, string $question, ReasoningEffort $effort, \Closure $onUpdate): StopReason
    {
        if ($this->isReplying($chat)) {
            throw new SessionBusy();
        }
        $stop = $this->running[$chat->id] = new DeferredCancellation();
        $this->use($chat);
        $slot = $subscription = null;
        try {
            try {
                $slot = async($this->slots->acquire(...))->await($stop->getCancellation());
            } catch (CancelledException) {
                return StopReason::Cancelled;
            }
            $lock = $this->locks->acquire($chat->id);
            try {
                if ($stop->getCancellation()->isRequested()) {
                    return StopReason::Cancelled; // The chat may be deleted by now.
                }
                $this->open($chat, false);
                $connection = $this->connection();
                $session = (string) $chat->sessionId;
                $connection->setSessionConfigOption(new ValueId($session, self::EFFORT_OPTION, self::level($effort)), new TimeoutCancellation(self::TIMEOUT))->await();
                if ($stop->isCancelled()) {
                    return StopReason::Cancelled;
                }
                $this->replies[$session] = $onUpdate;
            } finally {
                $lock->release();
            }
            $subscription = $stop->getCancellation()->subscribe(static fn () => async(static fn () => $connection->cancel(new CancelNotification($session)))->ignore());
            $reason = $connection->prompt(new PromptRequest($session, [new Text($question)]))->await()->stopReason;

            return $reason instanceof StopReason ? $reason : StopReason::Refusal;
        } catch (\Throwable $error) {
            // Hatfield takes no more questions in a session that failed until it is loaded again.
            unset($this->open[$chat->id]);

            throw $error;
        } finally {
            if (null !== $subscription) {
                // Destroying $stop cancels it, which would stop the next reply.
                $stop->getCancellation()->unsubscribe($subscription);
            }
            unset($this->running[$chat->id]);
            $this->keep($chat);
            $slot?->release();
        }
    }

    public function cancel(HatfieldChat $chat): void
    {
        ($this->running[$chat->id] ?? null)?->cancel();
    }

    /** The page that showed the chat was left. A running reply ends first. */
    public function leave(HatfieldChat $chat): void
    {
        EventLoop::cancel($this->left[$chat->id] ?? '');
        $this->left[$chat->id] = EventLoop::unreference(EventLoop::delay(self::CLOSE_AFTER_SECONDS, fn () => $this->close($chat)));
    }

    /** Cancel a running reply first. Deleting a deleted session succeeds, so this can be repeated. */
    public function delete(HatfieldChat $chat): void
    {
        $lock = $this->locks->acquire($chat->id);
        try {
            $this->use($chat);
            // The first reply can have created the session since this chat was read.
            $chat->sessionId ??= $this->chats->sessionId($chat);
            if (null !== $chat->sessionId) {
                unset($this->open[$chat->id], $this->replies[$chat->sessionId]);
                $this->connection()->deleteSession(new DeleteSessionRequest($chat->sessionId), new TimeoutCancellation(self::TIMEOUT))->await();
            }
        } finally {
            $lock->release();
        }
    }

    private function connection(): ClientConnection
    {
        return ($this->connection ??= async($this->connect(...)))->await();
    }

    private function connect(): ClientConnection
    {
        $ended = null;
        try {
            $socket = connect(self::SOCKET, cancellation: new TimeoutCancellation(self::TIMEOUT));
            $client = new class($this->updated(...)) extends Client {
                /** @param \Closure(string, SessionUpdate): void $onUpdate */
                public function __construct(private readonly \Closure $onUpdate)
                {
                }

                public function sessionUpdate(SessionNotification $notification): void
                {
                    ($this->onUpdate)($notification->sessionId, $notification->update);
                }

                public function requestPermission(RequestPermissionRequest $request, \Amp\Cancellation $cancellation): RequestPermissionResponse
                {
                    // No finance tool asks; anything that does is refused, and its card says so.
                    ($this->onUpdate)($request->sessionId, new ToolCallUpdate($request->toolCall->toolCallId, status: ToolCallStatus::Failed, title: $request->toolCall->title, content: [new Content(new Text('Permission was requested and refused.'))]));

                    return new RequestPermissionResponse(new Cancelled());
                }
            };
            $connection = new ClientConnection(static fn (): Client => $client, new StreamTransport($socket, $socket));
            $ended = async(function () use ($connection): void {
                try {
                    $connection->run();
                } finally {
                    $this->connection = null;
                    $this->open = $this->replies = [];
                }
            })->ignore();
            $connection->initialize(new InitializeRequest(1, new ClientCapabilities(session: new ClientSessionCapabilities(notices: new NoticeCapabilities()))), new TimeoutCancellation(self::TIMEOUT))->await();

            return $connection;
        } catch (\Throwable $error) {
            if (isset($connection)) {
                $connection->close();
                $ended?->await();
            }
            $this->connection = null;

            throw $error;
        }
    }

    private function updated(string $session, SessionUpdate $update): void
    {
        $listener = $this->loads[$session] ?? $this->replies[$session] ?? null;
        if (null !== $listener) {
            $listener($update);
        }
    }

    /** @return array<mixed> the session's options, when it was created or loaded */
    private function open(HatfieldChat $chat, bool $load): array
    {
        $connection = $this->connection();
        $timeout = new TimeoutCancellation(self::TIMEOUT);
        $instructions = 'Today is '.gmdate('Y-m-d').' (UTC). Default reporting currency: '.$chat->user->getReportingCurrency()->value.'.';
        if (($this->open[$chat->id] ?? $instructions) !== $instructions && (!$load || !$this->isReplying($chat))) {
            // An open session keeps its instructions: reopen it on a new day or with another currency.
            $connection->closeSession(new CloseSessionRequest((string) $chat->sessionId), $timeout)->await();
            unset($this->open[$chat->id]);
        }
        if (isset($this->open[$chat->id]) && !$load) {
            return [];
        }
        $servers = [new Http(self::MCP_SERVER, self::MCP_URL, [new HttpHeader('Authorization', 'Bearer '.$this->tokens->tokenFor($chat->user))], [self::MCP_TIMEOUT_KEY => self::MCP_TIMEOUT_MS])];
        $prompt = new SystemPrompt(SystemPromptMode::Append, [new Text($this->open[$chat->id] ?? $instructions)]);
        if (null === $chat->sessionId) {
            $response = $connection->newSession(new NewSessionRequest(self::PROJECT, $servers, systemPrompt: $prompt), $timeout)->await();
            $chat->sessionId = $response->sessionId;
            $this->chats->link($chat);
        } else {
            $response = $connection->loadSession(new LoadSessionRequest($servers, self::PROJECT, $chat->sessionId, systemPrompt: $prompt), $timeout)->await();
        }
        $this->open[$chat->id] ??= $instructions;

        return \is_array($response->configOptions) ? $response->configOptions : [];
    }

    private function use(HatfieldChat $chat): void
    {
        EventLoop::cancel($this->left[$chat->id] ?? '');
        unset($this->left[$chat->id], $this->unused[$chat->id]);
    }

    private function keep(HatfieldChat $chat): void
    {
        if ($this->isReplying($chat)) {
            return; // The end of the reply comes back here.
        }
        unset($this->unused[$chat->id]);
        $this->unused[$chat->id] = $chat;
        if (isset($this->left[$chat->id])) {
            $this->leave($chat);
        }
        foreach (\array_slice($this->unused, 0, -self::MAX_UNUSED) as $oldest) {
            async(fn () => $this->close($oldest))->ignore();
        }
    }

    private function close(HatfieldChat $chat): void
    {
        $lock = $this->locks->acquire($chat->id);
        try {
            if (!isset($this->unused[$chat->id])) {
                return; // Used again since then.
            }
            $this->use($chat);
            if (isset($this->open[$chat->id])) {
                unset($this->open[$chat->id], $this->replies[$chat->sessionId ?? '']);
                $this->connection()->closeSession(new CloseSessionRequest((string) $chat->sessionId), new TimeoutCancellation(self::TIMEOUT))->await();
            }
        } catch (\Throwable) {
            // Closing only frees memory; the next action opens the session again.
        } finally {
            $lock->release();
        }
    }

    private static function level(ReasoningEffort $effort): string
    {
        return ReasoningEffort::None === $effort ? self::EFFORT_OFF : $effort->value;
    }
}
