<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Forms\Components;

use Closure;
use Illuminate\Support\Str;

class IpAllowlistInput extends LineListInput
{
    protected bool $wildcardAllowed = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rules([
            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                $entries = static::parse($value);

                if (in_array('*', $entries, true)) {
                    if (! $this->wildcardAllowed) {
                        $fail(__('filament-kit::kit.validation.ip_allowlist_invalid', ['value' => '*']));

                        return;
                    }
                    if (count($entries) > 1) {
                        $fail(__('filament-kit::kit.validation.ip_allowlist_wildcard_mixed'));
                    }

                    return;
                }

                foreach ($entries as $entry) {
                    if (! static::isValidEntry($entry)) {
                        $fail(__('filament-kit::kit.validation.ip_allowlist_invalid', ['value' => $entry]));
                    }
                }
            },
        ]);
    }

    public function allowWildcard(bool $allow = true): static
    {
        $this->wildcardAllowed = $allow;

        return $this;
    }

    public static function isValidEntry(string $entry): bool
    {
        if (! Str::contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$address, $prefix] = explode('/', $entry, 2);
        if (filter_var($address, FILTER_VALIDATE_IP) === false || ! ctype_digit($prefix)) {
            return false;
        }

        $maxPrefix = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;

        return (int) $prefix >= 0 && (int) $prefix <= $maxPrefix;
    }
}
