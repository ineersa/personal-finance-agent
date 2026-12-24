<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\HatfieldChatRepository;
use Doctrine\ORM\Mapping as ORM;

/** Links an owner to a Hatfield session. Hatfield owns the conversation itself. */
#[ORM\Entity(repositoryClass: HatfieldChatRepository::class)]
class HatfieldChat
{
    #[ORM\Column(nullable: true)]
    public ?string $sessionId = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $favourite = false;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 36)]
        public readonly string $id,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly User $user,
        #[ORM\Column]
        public readonly string $title,
    ) {
    }
}
