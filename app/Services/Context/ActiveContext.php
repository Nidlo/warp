<?php

declare(strict_types=1);

namespace App\Services\Context;

use App\Enums\ContextKind;
use App\Models\Organization;

/**
 * The context the signed-in user is acting in for this request: as a
 * client, as a designer, or inside one atelier. Resolved and checked once
 * per request by ResolveActiveContext; resolvers read it from the
 * container and never from request input.
 */
final readonly class ActiveContext
{
    public function __construct(
        public ContextKind $kind,
        public ?Organization $atelier = null,
    ) {}

    public function isAtelier(): bool
    {
        return $this->kind === ContextKind::Atelier;
    }

    /** The wire form: `client`, `designer` or `organization:<uuid>`. */
    public function value(): string
    {
        return $this->atelier !== null
            ? $this->kind->value.':'.$this->atelier->id
            : $this->kind->value;
    }
}
