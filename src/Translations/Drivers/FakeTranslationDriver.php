<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Drivers;

use Closure;
use Sunmingyang\FilamentKit\Translations\Contracts\TranslationDriver;

/**
 * Deterministic in-memory driver for unit & feature tests (instance-scoped; zero static state).
 */
final class FakeTranslationDriver implements TranslationDriver
{
    /** @var array<int, array{texts: array<int, string>, from: string, to: string}> */
    private array $recordedBatches = [];

    /**
     * @param  array<string, array<string, string>>  $dictionary  Map of [targetLocale => [protectedSource => translated]]
     * @param  (Closure(string $text, string $from, string $to): string)|null  $translator
     */
    public function __construct(
        private readonly array $dictionary = [],
        private readonly ?Closure $translator = null,
    ) {}

    public function name(): string
    {
        return 'fake';
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<int, string>
     */
    public function translateBatch(array $texts, string $from, string $to): array
    {
        $items = array_values($texts);
        $this->recordedBatches[] = [
            'texts' => $items,
            'from' => $from,
            'to' => $to,
        ];

        $results = [];
        foreach ($items as $item) {
            if (isset($this->dictionary[$to][$item])) {
                $results[] = $this->dictionary[$to][$item];

                continue;
            }

            if ($this->translator !== null) {
                $results[] = ($this->translator)($item, $from, $to);

                continue;
            }

            $results[] = "[{$to}] {$item}";
        }

        return $results;
    }

    public function batchCallCount(): int
    {
        return count($this->recordedBatches);
    }

    /**
     * @return array<int, array{texts: array<int, string>, from: string, to: string}>
     */
    public function recordedBatches(): array
    {
        return $this->recordedBatches;
    }
}
