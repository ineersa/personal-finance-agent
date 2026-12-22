<?php

declare(strict_types=1);

namespace App\Chat;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\Toolbox\Event\BeforeToolRoundContinuation;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\UuidV7;

/** A bounded mailbox, not another conversation store. Native checkpoints prove application. */
final readonly class ChatSteering
{
    public const string ROUTE = 'app_chat_steer';
    public const string CSRF = 'chat-steer';
    public const string TURN_METADATA = 'finance_steering_turn';
    private const string PREFIX = 'steering.';
    private const int RETENTION_SECONDS = 300;

    public function __construct(
        #[Autowire(service: 'cache.chat_control')] private CacheItemPoolInterface $cache,
        private ChatControl $control,
        private MessageStoreInterface $store,
    ) {
    }

    public function request(string $conversation, string $turn, string $text): void
    {
        $state = $this->control->state($conversation);
        if (!$this->control->current($conversation, $turn) || ($state['stopping'] ?? false)) {
            throw new \DomainException('This response is no longer accepting steering. Your draft is retained.');
        }
        $pending = $this->state($conversation, $turn);
        if (null !== $pending && !$pending['applied']) {
            throw new \DomainException('One instruction is already waiting for the next tool round.');
        }
        $instruction = Message::ofUser($text);
        $instruction->getMetadata()->add(self::TURN_METADATA, $turn);
        $item = $this->cache->getItem($this->key($conversation, $turn));
        $item->set($instruction)->expiresAfter(self::RETENTION_SECONDS);
        if (!$this->cache->save($item)) {
            throw new \RuntimeException('Steering is temporarily unavailable. Your draft is retained.');
        }
    }

    /** @return array{id: string, text: string, applied: bool}|null */
    public function state(string $conversation, string $turn): ?array
    {
        $instruction = $this->instruction($conversation, $turn);
        if (null === $instruction) {
            return null;
        }
        $applied = false;
        foreach ($this->store->load(UuidV7::fromString($conversation)) as $message) {
            if ($message->getId()->equals($instruction->getId())) {
                $applied = true;
                break;
            }
        }

        return ['id' => $instruction->getId()->toRfc4122(), 'text' => $instruction->asText() ?? '', 'applied' => $applied];
    }

    public function apply(string $conversation, string $turn, BeforeToolRoundContinuation $event): void
    {
        if (!$this->control->current($conversation, $turn) || ($this->control->state($conversation)['stopping'] ?? false)) {
            return;
        }
        $instruction = $this->instruction($conversation, $turn);
        if (null === $instruction) {
            return;
        }
        $bag = $event->getMessageBag();
        foreach ($bag as $message) {
            if ($message->getId()->equals($instruction->getId())) {
                return;
            }
        }
        $event->setMessageBag($bag->with($instruction));
    }

    private function instruction(string $conversation, string $turn): ?UserMessage
    {
        $item = $this->cache->getItem($this->key($conversation, $turn));
        $instruction = $item->isHit() ? $item->get() : null;

        return $instruction instanceof UserMessage ? $instruction : null;
    }

    private function key(string $conversation, string $turn): string
    {
        return self::PREFIX.$conversation.'.'.$turn;
    }
}
