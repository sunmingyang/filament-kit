<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Listeners;

use Illuminate\Contracts\Container\Container;
use Illuminate\Translation\Translator;

/**
 * 清空 Octane 常驻进程中 Translator 单例的内存分组缓存（$loaded）。
 *
 * Laravel Octane 内置的 FlushTranslatorCache 仅调用 flushParsedKeys()，
 * 不会清理 Translator::$loaded；而若将 'translator' 放入 octane.flush 重建容器实例，
 * 会重复触发 afterResolving('translator', ...) 导致 FileLoader::$jsonPaths 线性膨胀，
 * 且已捕获旧 Translator 引用的单例（如 validator）也无法感知新实例。
 * 在请求/任务/Tick 边界原地调用 setLoaded([]) 可彻底消除陈旧译文并保持零副作用。
 */
class FlushTranslatorLoadedLines
{
    public function handle(object $event): void
    {
        $container = $event->sandbox ?? $event->app ?? null;

        if (! $container instanceof Container || ! $container->resolved('translator')) {
            return;
        }

        $translator = $container->make('translator');

        if ($translator instanceof Translator || method_exists($translator, 'setLoaded')) {
            $translator->setLoaded([]);
        }
    }
}
