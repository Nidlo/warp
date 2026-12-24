<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use App\Services\Context\ActiveContext;
use App\Services\Context\ActiveContextResolver;
use Illuminate\Support\Facades\Auth;

final readonly class MyContexts
{
    public function __construct(private ActiveContextResolver $resolver) {}

    /**
     * @return list<array{kind: string, id: string|null, name: string, logoUrl: string|null}>
     */
    public function __invoke(): array
    {
        /** @var User $user */
        $user = Auth::user();

        return array_map(fn (ActiveContext $context): array => [
            'kind' => $context->kind->value,
            'id' => $context->atelier?->id,
            'name' => $context->atelier !== null ? $context->atelier->name : ucfirst($context->kind->value),
            'logoUrl' => $context->atelier?->logo_url,
        ], $this->resolver->available($user));
    }
}
