<?php

declare(strict_types=1);

namespace App\Chat;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

#[Exclude]
final readonly class ChatSteer
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $conversation,
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $turn,
        #[Assert\NotBlank(normalizer: 'trim')]
        public string $text,
    ) {
    }
}
