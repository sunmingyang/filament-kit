<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Sunmingyang\FilamentKit\Translations\Scanner\TranslationScanner;

final class ScanTranslationsCommand extends Command
{
    protected $signature = 'translations:scan {--fix : 将扫描发现的新词条入库（不覆盖已有译文）}';

    protected $description = '扫描 app/ 与 resources/views/ 中的 __() / trans() / @lang() 中文基底与翻译词条';

    public function handle(TranslationScanner $scanner): int
    {
        $fix = (bool) $this->option('fix');
        $report = $scanner->scan(fix: $fix);

        if ($report->locked) {
            $this->warn('另一个翻译扫描任务正在运行中，请稍后再试。');

            return self::FAILURE;
        }

        $this->info("共扫描识别 {$report->scannedCount} 个翻译词条。");

        if ($report->missingCount === 0 && $report->sourceUpdatedCount === 0) {
            $this->info('数据库词条已是最新，没有发现缺失词条。');

            return self::SUCCESS;
        }

        if ($report->missingItems !== []) {
            $this->warn("发现 {$report->missingCount} 个缺失词条：");
            $this->table(
                ['Namespace', 'Group', 'Key'],
                array_map(static fn (array $item): array => [
                    $item['namespace'],
                    Str::limit($item['group'], 24),
                    Str::limit($item['key'], 60),
                ], array_slice($report->missingItems, 0, 40)),
            );
        }

        if ($fix) {
            $this->info("已成功写入 {$report->insertedCount} 个新词条，同步 {$report->sourceUpdatedCount} 个原始快照（已有译文 100% 保留）。");
        } else {
            $this->comment('提示：添加 --fix 参数可将缺失词条写入数据库。');
        }

        return self::SUCCESS;
    }
}
