<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Which side of a blueprint draft an actor is. A draft always has exactly
 * one Client and one Designer; this names the role for turn-taking and
 * authorization (NOT the capabilities model's relational role - it's the
 * actor's position in THIS draft).
 */
enum DraftParty: string
{
    case Client = 'client';
    case Designer = 'designer';

    public function opposite(): self
    {
        return match ($this) {
            self::Client => self::Designer,
            self::Designer => self::Client,
        };
    }
}
