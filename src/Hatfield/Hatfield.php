<?php

declare(strict_types=1);

namespace App\Hatfield;

use Amp\DeferredCancellation;
use Amp\TimeoutCancellation;
use App\Chat\InitialContext;
use App\Entity\HatfieldChat;
use App\Entity\User;
use App\Finance\Sql\TenantSqlTool;
use App\Mcp\ChartTools;
use App\Security\FinanceTokenHandler;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AcpSdk\Client\Client;
use Ineersa\AcpSdk\Client\ClientConnection;
use Ineersa\AcpSdk\Schema\CancelNotification;
use Ineersa\AcpSdk\Schema\ClientCapabilities;
use Ineersa\AcpSdk\Schema\ContentBlock\Text;
use Ineersa\AcpSdk\Schema\HttpHeader;
use Ineersa\AcpSdk\Schema\InitializeRequest;
use Ineersa\AcpSdk\Schema\LoadSessionRequest;
use Ineersa\AcpSdk\Schema\McpServer\Http;
use Ineersa\AcpSdk\Schema\NewSessionRequest;
use Ineersa\AcpSdk\Schema\PromptRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionOutcome\Cancelled;
use Ineersa\AcpSdk\Schema\RequestPermissionRequest;
use Ineersa\AcpSdk\Schema\RequestPermissionResponse;
use Ineersa\AcpSdk\Schema\SessionNotification;
use Ineersa\AcpSdk\Schema\SessionUpdate;
use Ineersa\AcpSdk\Schema\SessionUpdate\ToolCallUpdate;
use Ineersa\AcpSdk\Schema\StopReason;
use Ineersa\AcpSdk\Schema\SystemPrompt;
use Ineersa\AcpSdk\Schema\SystemPromptMode;
use Ineersa\AcpSdk\Schema\ToolCallContent\Content;
use Ineersa\AcpSdk\Schema\ToolCallStatus;
use Ineersa\AcpSdk\Transport\ProcessTransport;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Message\Template;
use Symfony\AI\Platform\Message\TemplateRenderer\StringTemplateRenderer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

use function Amp\async;

/**
 * Owns the `hatfield acp` process. Hatfield v0.5.1 can neither close a session nor load one that is open, so every
 * action starts its own process for now. ineersa/agent-core#1238 lets one process stay open; only this class changes.
 */
final class Hatfield
{
    public const string TRANSPORT = 'hatfield';
    public const string MCP_SERVER = 'finance';

    /** Every tool built into v0.5.1. A newer version can add tools: compare this list at each upgrade (ADR 0040). */
    private const array EXCLUDED_TOOLS = ['agent_cancel', 'agent_resume', 'agent_retrieve', 'agent_steer', 'ask_human', 'bash', 'bg_status', 'edit', 'hatfield_docs', 'read', 'session_store', 'subagent', 'view_image', 'write'];
    private const string PHAR = '/usr/local/lib/hatfield.phar';
    private const string HOME = '/hatfield/home';
    private const string PROJECT = '/hatfield/project';
    private const string MCP_URL = 'http://php:8080/mcp';
    private const string SQL_TOOL = self::MCP_SERVER.'_read_sql';
    private const string PROVIDER = 'local';
    private const int START_TIMEOUT = 60;
    /** Hatfield can need five seconds to stop a consumer that is still starting. */
    private const float EXIT_GRACE = 15.0;

    /** @var array<string, ?DeferredCancellation> the running action per chat; null while it only loads */
    private array $running = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly FinanceTokenHandler $tokens,
        private readonly InitialContext $context,
        private readonly StringTemplateRenderer $templates,
        private readonly Filesystem $filesystem,
        #[Autowire('%kernel.project_dir%')] private readonly string $root,
        #[Autowire('%env(LOCAL_MODEL_URL)%')] private readonly string $modelUrl,
        #[Autowire('%env(LOCAL_MODEL_NAME)%')] private readonly string $modelName,
    ) {
    }

    public function isReplying(HatfieldChat $chat): bool
    {
        return isset($this->running[$chat->id]);
    }

    /** @param \Closure(SessionUpdate): void $onUpdate receives the whole conversation */
    public function load(HatfieldChat $chat, \Closure $onUpdate): void
    {
        $this->run($chat, null, function (ClientConnection $connection, \Closure $listen) use ($chat, $onUpdate): void {
            if (null !== $chat->sessionId) {
                $listen($onUpdate);
                $this->open($connection, $chat);
            }
        });
    }

    /** @param \Closure(SessionUpdate): void $onUpdate receives this reply only */
    public function prompt(HatfieldChat $chat, string $question, \Closure $onUpdate): StopReason|string
    {
        $stop = new DeferredCancellation();

        return $this->run($chat, $stop, function (ClientConnection $connection, \Closure $listen) use ($chat, $question, $onUpdate, $stop): StopReason|string {
            $session = $this->open($connection, $chat);
            if ($stop->isCancelled()) {
                return StopReason::Cancelled;
            }
            // Also called when $stop is destroyed after the reply, when the connection is already closed.
            $stop->getCancellation()->subscribe(static fn () => async(static fn () => $connection->cancel(new CancelNotification($session)))->ignore());
            $listen($onUpdate);

            return $connection->prompt(new PromptRequest($session, [new Text($question)]))->await()->stopReason;
        });
    }

    public function cancel(HatfieldChat $chat): void
    {
        ($this->running[$chat->id] ?? null)?->cancel();
    }

    /**
     * @template T
     *
     * @param \Closure(ClientConnection, \Closure): T $action
     *
     * @return T
     */
    private function run(HatfieldChat $chat, ?DeferredCancellation $stop, \Closure $action): mixed
    {
        if (\array_key_exists($chat->id, $this->running)) {
            throw new SessionBusy();
        }
        $this->running[$chat->id] = $stop;
        try {
            $this->configure();
            // Its stderr can quote the conversation; Hatfield keeps its own log in its private home.
            $transport = ProcessTransport::start(['php', self::PHAR, 'acp', '--cwd='.self::PROJECT, '--tools-excluded='.implode(',', self::EXCLUDED_TOOLS)], self::PROJECT, ['HOME' => self::HOME], new NullLogger(), self::EXIT_GRACE);
            try {
                $client = new class extends Client {
                    /** @var ?\Closure(SessionUpdate): void */
                    public ?\Closure $onUpdate = null;

                    public function sessionUpdate(SessionNotification $notification): void
                    {
                        if (null !== $this->onUpdate) {
                            ($this->onUpdate)($notification->update);
                        }
                    }

                    public function requestPermission(RequestPermissionRequest $request, \Amp\Cancellation $cancellation): RequestPermissionResponse
                    {
                        // No finance tool asks; anything that does is refused, and its card says so.
                        if (null !== $this->onUpdate) {
                            ($this->onUpdate)(new ToolCallUpdate($request->toolCall->toolCallId, status: ToolCallStatus::Failed, title: $request->toolCall->title, content: [new Content(new Text('Permission was requested and refused.'))]));
                        }

                        return new RequestPermissionResponse(new Cancelled());
                    }
                };
                $connection = new ClientConnection(static fn (): Client => $client, $transport);
                async($connection->run(...))->ignore();
                $connection->initialize(new InitializeRequest(1, new ClientCapabilities()), new TimeoutCancellation(self::START_TIMEOUT))->await();

                return $action($connection, static function (\Closure $onUpdate) use ($client): void { $client->onUpdate = $onUpdate; });
            } finally {
                $transport->close();
                $transport->exitCode()->await();
            }
        } finally {
            unset($this->running[$chat->id]);
        }
    }

    private function open(ClientConnection $connection, HatfieldChat $chat): string
    {
        $servers = [new Http(self::MCP_SERVER, self::MCP_URL, [new HttpHeader('Authorization', 'Bearer '.$this->tokens->tokenFor($chat->user))])];
        $prompt = new SystemPrompt(SystemPromptMode::Append, [new Text($this->instructions($chat->user))]);
        $timeout = new TimeoutCancellation(self::START_TIMEOUT);
        if (null === $chat->sessionId) {
            $chat->sessionId = $connection->newSession(new NewSessionRequest(self::PROJECT, $servers, systemPrompt: $prompt), $timeout)->await()->sessionId;
            $this->entityManager->flush();
        } else {
            $connection->loadSession(new LoadSessionRequest($servers, self::PROJECT, $chat->sessionId, systemPrompt: $prompt), $timeout)->await();
        }

        return $chat->sessionId;
    }

    /** The instructions and data context of the existing chat, with the names the MCP server uses. */
    private function instructions(User $owner): string
    {
        $chart = self::MCP_SERVER.'_'.ChartTools::NAME;
        $prompt = $this->templates->render(Template::string($this->filesystem->readFile($this->root.'/prompts/chat.txt')), [
            'finance_name' => TenantSqlTool::QUERY_NAME,
            'finance_tool' => TenantSqlTool::PROMPT_LINE,
            'finance_guidelines' => TenantSqlTool::GUIDELINES,
            'chart_tool' => $chart.' — the only chart tool',
            'chart_guidelines' => 'Tool '.$chart.': '.ChartTools::GUIDELINES,
            'current_date' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'),
            'reporting_currency' => $owner->getReportingCurrency()->value,
        ]);

        return str_replace(TenantSqlTool::QUERY_NAME, self::SQL_TOOL, $prompt."\n\n".$this->context->forOwner($owner));
    }

    private function configure(): void
    {
        $this->filesystem->mkdir([self::PROJECT, self::HOME.'/.hatfield'], 0700);
        $this->filesystem->copy($this->root.'/prompts/hatfield.txt', self::HOME.'/.hatfield/SYSTEM.md', true);
        $this->filesystem->dumpFile(self::HOME.'/.hatfield/settings.yaml', Yaml::dump([
            'ai' => [
                'default_model' => self::PROVIDER.'/'.$this->modelName,
                'default_reasoning' => 'low',
                'providers' => [self::PROVIDER => [
                    'type' => 'generic',
                    'enabled' => true,
                    'base_url' => $this->modelUrl,
                    'supports_completions' => true,
                    'models' => [$this->modelName => [
                        'name' => 'Local',
                        'context_window' => 262144,
                        'input' => ['text'],
                        'tool_calling' => true,
                        'reasoning' => true,
                        // Without a map Hatfield sends no reasoning_effort at all.
                        'thinking_level_map' => ['off' => 'none', 'low' => 'low', 'high' => 'high'],
                    ]],
                ]],
            ],
            'agents' => ['enabled' => false],
            'extensions' => ['auto_update' => false],
        ], 8));
    }
}
