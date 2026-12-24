<?php

declare(strict_types=1);

namespace App\Chat;

/** The levels the local model supports. */
enum ReasoningEffort: string
{
    case None = 'none';
    case Low = 'low';
    case High = 'high';
    case ExtraHigh = 'xhigh';

    /** Hatfield Cyberpunk theme's thinking-level palette. */
    public function color(): string
    {
        return match ($this) {
            self::None => '#4a5568',
            self::Low => '#00ffff',
            self::High => '#ff3366',
            self::ExtraHigh => '#ff0000',
        };
    }
}
