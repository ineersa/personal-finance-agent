<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HatfieldChat;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<HatfieldChat> */
final class HatfieldChatRepository extends ServiceEntityRepository
{
    private const int RECENT = 20;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HatfieldChat::class);
    }

    public function owned(User $owner, string $id): ?HatfieldChat
    {
        return $this->findOneBy(['user' => $owner, 'id' => $id]);
    }

    /** Works for a detached chat too: a reply outlives the message that started it. */
    public function link(HatfieldChat $chat): void
    {
        $this->createQueryBuilder('chat')->update()->set('chat.sessionId', ':session')->where('chat.id = :id')
            ->setParameter('session', $chat->sessionId)->setParameter('id', $chat->id)->getQuery()->execute();
    }

    /** @return list<HatfieldChat> */
    public function recent(User $owner): array
    {
        return $this->findBy(['user' => $owner], ['id' => 'DESC'], self::RECENT);
    }
}
