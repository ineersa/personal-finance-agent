<?php

declare(strict_types=1);

namespace App\Message;

final readonly class LeaveHatfield
{
    public function __construct(public string $chatId, public int $ownerId)
    {
    }
}
