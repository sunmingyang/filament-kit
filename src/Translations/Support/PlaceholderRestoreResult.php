<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Support;

final readonly class PlaceholderRestoreResult
{
    /**
     * @param  array<int, string>  $errors
     */
    public function __construct(
        public bool $ok,
        public ?string $text,
        public array $errors = [],
    ) {}
}
