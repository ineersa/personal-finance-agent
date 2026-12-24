<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HatfieldChat;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<HatfieldChat> */
final class HatfieldChatRepository extends ServiceEntityRepository
{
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

    public function sessionId(HatfieldChat $chat): ?string
    {
        return $this->createQueryBuilder('chat')->select('chat.sessionId')->where('chat.id = :id')->setParameter('id', $chat->id)->getQuery()->getOneOrNullResult()['sessionId'] ?? null;
    }

    public function remove(HatfieldChat $chat): void
    {
        $this->createQueryBuilder('chat')->delete()->where('chat.id = :id')->setParameter('id', $chat->id)->getQuery()->execute();
    }

    /** @return array{id: string, label: string, favourite: bool}|null */
    public function navigationSelection(User $owner, string $id): ?array
    {
        return $this->createQueryBuilder('c')->select('c.id, c.title AS label, c.favourite')
            ->where('c.user = :owner AND c.id = :id')->setParameter('owner', $owner)->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);
    }

    /** @return list<array{id: string, label: string, favourite: bool}> */
    public function navigation(User $owner, bool $favourite, string $before, int $limit): array
    {
        $query = $this->createQueryBuilder('c')
            ->select('c.id, c.title AS label, c.favourite')
            ->where('c.user = :owner AND c.favourite = :favourite')
            ->setParameter('owner', $owner)->setParameter('favourite', $favourite)
            ->orderBy('c.id', 'DESC')->setMaxResults($limit);
        if ('' !== $before) {
            $query->andWhere('c.id < :before')->setParameter('before', $before);
        }

        return $query->getQuery()->getArrayResult();
    }
}
