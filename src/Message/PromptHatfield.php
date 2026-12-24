<?php

declare(strict_types=1);

namespace App\Message;

use App\Chat\ReasoningEffort;

final readonly class PromptHatfield
{
    public function __construct(public string $chatId, public int $ownerId, public string $question, public ReasoningEffort $effort)
    {
    }
}
