<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Forms\Components;

use Closure;
use Filament\Forms\Components\Textarea;

/**
 * 「一行一条」多行文本列表输入框（替代会静默丢弃未回车项的 TagsInput）。
 */
class LineListInput extends Textarea
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->rows(3);
        $this->formatStateUsing(static fn (mixed $state): string => is_array($state) ? implode("\n", $state) : (is_string($state) ? $state : ''));
        $this->dehydrateStateUsing(static fn (mixed $state): array => static::parse($state));
    }

    /**
     * @param  Closure(string $entry): bool  $validator
     * @param  Closure(string $entry): string  $message
     */
    public function entryRule(Closure $validator, Closure $message): static
    {
        $this->rules([
            static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($validator, $message): void {
                foreach (static::parse($value) as $entry) {
                    if ($validator($entry) === false) {
                        $fail($message($entry));
                    }
                }
            },
        ]);

        return $this;
    }

    /** @return array<int, string> */
    public static function parse(mixed $state): array
    {
        if (is_array($state)) {
            $lines = $state;
        } elseif (is_string($state)) {
            $lines = preg_split('/[\r\n,;]+/', $state) ?: [];
        } else {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $line): string => trim((string) $line), $lines),
            static fn (string $line): bool => $line !== '',
        )));
    }
}
