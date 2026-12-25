<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Translations\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Sunmingyang\FilamentKit\Translations\BatchTranslationService;
use Throwable;

final class TranslateTranslationsCommand extends Command
{
    protected $signature = 'translations:translate
        {--from= : 基底语种（默认取后台 Settings 配置，如 zh_CN）}
        {--to= : 目标语种列表，逗号分隔（如 en,ko,ja；默认取后台 Settings 配置）}
        {--driver= : 翻译驱动（google|openai|deepl|fake；默认取后台 Settings 配置）}
        {--only-missing : 仅翻译空白缺译词条}
        {--retranslate-stale : 一键增量重翻基底词已变更的过期机翻词条（及缺译词条）}
        {--force-human : 强制覆盖人工精修（origin=human）词条（默认受保护绝不覆盖）}
        {--chunk=40 : 单次批量提交条数（严禁 N+1 单条请求）}
        {--dry-run : 仅预览与校验占位符，不写入数据库}';

    protected $description = '基于中文基底一键批量自动翻译多语种词条（内置 Laravel 占位符防破坏护栏与人工精修防覆盖）';

    public function handle(BatchTranslationService $service): int
    {
        $fromOpt = trim((string) ($this->option('from') ?? ''));
        $toOpt = trim((string) ($this->option('to') ?? ''));
        $driverOpt = trim((string) ($this->option('driver') ?? ''));
        $chunk = max(1, (int) ($this->option('chunk') ?: 40));

        $toLocales = $toOpt !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $toOpt)), static fn (string $v): bool => $v !== ''))
            : null;

        try {
            $report = $service->translate(
                fromLocale: $fromOpt !== '' ? $fromOpt : null,
                toLocales: $toLocales,
                driverName: $driverOpt !== '' ? $driverOpt : null,
                onlyMissing: (bool) $this->option('only-missing'),
                retranslateStale: (bool) $this->option('retranslate-stale'),
                forceHuman: (bool) $this->option('force-human'),
                chunkSize: $chunk,
                dryRun: (bool) $this->option('dry-run'),
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($report->locked) {
            $this->warn('另一个自动翻译任务正在运行中，请稍后再试。');

            return self::FAILURE;
        }

        foreach ($report->warnings as $warning) {
            $this->warn($warning);
        }

        if ($report->dryRun && $report->previews !== []) {
            $this->table(
                ['Locale', 'Base', 'Translated (Dry Run)'],
                array_map(static fn (array $row): array => [
                    $row['locale'],
                    Str::limit($row['from_text'], 40),
                    Str::limit($row['to_text'], 50),
                ], array_slice($report->previews, 0, 30)),
            );
        }

        $modeLabel = $report->dryRun ? ' [DRY-RUN]' : '';
        $this->info(sprintf(
            '自动翻译完成%s（驱动: %s | %s -> %s | 批次请求: %d）：成功 %d 条，跳过人工精修 %d 条，跳过未变更 %d 条，占位符拦截 %d 条。',
            $modeLabel,
            $report->driver,
            $report->fromLocale,
            implode(',', $report->targetLocales),
            $report->batchRequestCount,
            $report->translatedCount,
            $report->skippedHumanCount,
            $report->skippedUpToDateCount,
            $report->placeholderFailureCount,
        ));

        return self::SUCCESS;
    }
}
