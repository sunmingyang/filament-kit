<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\TaskReceived;
use Laravel\Octane\Events\TickReceived;
use Sunmingyang\FilamentKit\Contracts\TranslationSettings;
use Sunmingyang\FilamentKit\FilamentKitServiceProvider;
use Sunmingyang\FilamentKit\Translations\DatabaseTranslationLoader;
use Sunmingyang\FilamentKit\Translations\Drivers\FakeTranslationDriver;
use Sunmingyang\FilamentKit\Translations\Models\LanguageLine;
use Sunmingyang\FilamentKit\Translations\Scanner\TranslationScanner;
use Sunmingyang\FilamentKit\Translations\Support\PlaceholderProtector;

final class TranslationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    public function test_database_loader_handles_json_base_lines_with_periods_vendor_namespaces_and_hot_cache_zero_sql(): void
    {
        LanguageLine::query()->create([
            'namespace' => '*',
            'group' => '*',
            'key' => '操作成功.请重新登录。',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '操作成功.请重新登录。'],
            'text' => [
                'zh_CN' => '操作成功.请重新登录。',
                'en' => 'Operation succeeded. Please sign in again.',
            ],
        ]);

        LanguageLine::query()->create([
            'namespace' => '*',
            'group' => '*',
            'key' => '共 :count 条告警',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '共 :count 条告警'],
            'text' => [
                'zh_CN' => '共 :count 条告警',
                'en' => ':count alerts in total',
            ],
        ]);

        LanguageLine::query()->create([
            'namespace' => 'filament-kit',
            'group' => 'kit',
            'key' => 'nav_search.trigger',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '搜索菜单'],
            'text' => [
                'zh_CN' => '全局导航检索',
                'en' => 'Quick Palette',
            ],
        ]);

        // Cold load populates Cache for (*, *) and (filament-kit, kit)
        app('translator')->setLoaded([]);
        $this->assertSame('Operation succeeded. Please sign in again.', __('操作成功.请重新登录。', [], 'en'));
        $this->assertSame('5 alerts in total', __('共 :count 条告警', ['count' => 5], 'en'));
        $this->assertSame('Quick Palette', __('filament-kit::kit.nav_search.trigger', [], 'en'));
        $this->assertSame('全局导航检索', __('filament-kit::kit.nav_search.trigger', [], 'zh_CN'));

        // Simulate a brand-new Octane request (translator flushed, cache warm): MUST execute 0 SQL!
        app()->forgetInstance('translator');
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->assertSame('Operation succeeded. Please sign in again.', __('操作成功.请重新登录。', [], 'en'));
        $this->assertSame('12 alerts in total', __('共 :count 条告警', ['count' => 12], 'en'));
        $this->assertSame('Quick Palette', __('filament-kit::kit.nav_search.trigger', [], 'en'));
        $this->assertCount(0, $queries);
    }

    public function test_placeholder_protector_freezes_restores_and_rejects_corrupted_placeholders(): void
    {
        $protector = new PlaceholderProtector;
        $protection = $protector->protect('用户 :name 在 :time 提交了 {0} 笔订单 (:count)');

        $this->assertStringNotContainsString(':name', $protection->protectedText);
        $this->assertStringNotContainsString('{0}', $protection->protectedText);
        $this->assertCount(4, $protection->tokens);

        $restoredOk = $protector->restore(
            "User {$this->tokenAt($protection, 0)} placed {$this->tokenAt($protection, 2)} orders ({$this->tokenAt($protection, 3)}) at {$this->tokenAt($protection, 1)}",
            $protection,
        );
        $this->assertTrue($restoredOk->ok);
        $this->assertSame('User :name placed {0} orders (:count) at :time', $restoredOk->text);

        // Corrupted: missing :count token
        $corrupted = $protector->restore(
            "User {$this->tokenAt($protection, 0)} placed {$this->tokenAt($protection, 2)} orders at {$this->tokenAt($protection, 1)}",
            $protection,
        );
        $this->assertFalse($corrupted->ok);
        $this->assertNull($corrupted->text);
        $this->assertNotEmpty($corrupted->errors);
    }

    public function test_batch_translation_protects_human_edits_detects_stale_and_chunks_requests(): void
    {
        $lineA = LanguageLine::query()->create([
            'namespace' => '*',
            'group' => '*',
            'key' => '订阅管理',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '订阅管理'],
            'text' => ['zh_CN' => '订阅管理'],
        ]);

        $lineB = LanguageLine::query()->create([
            'namespace' => '*',
            'group' => '*',
            'key' => '系统设置',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '系统设置'],
            'text' => ['zh_CN' => '系统设置'],
        ]);

        $lineC = LanguageLine::query()->create([
            'namespace' => '*',
            'group' => '*',
            'key' => '已拦截 :count 次异常请求',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '已拦截 :count 次异常请求'],
            'text' => ['zh_CN' => '已拦截 :count 次异常请求'],
        ]);

        $fake = new FakeTranslationDriver(
            translator: static fn (string $text, string $from, string $to): string => match ($text) {
                '订阅管理' => 'Subscription Management',
                '订阅与账单管理' => 'Subscription & Billing Management',
                '系统设置' => 'System Settings (Auto)',
                '已拦截 ZXQPH0ZXQ 次异常请求' => 'Blocked ZXQPH0ZXQ anomalous requests',
                default => "[{$to}] {$text}",
            },
        );
        $this->app->instance(FakeTranslationDriver::class, $fake);

        $exit = Artisan::call('translations:translate', [
            '--from' => 'zh_CN',
            '--to' => 'en',
            '--driver' => 'fake',
            '--chunk' => 40,
        ]);

        $this->assertSame(0, $exit);
        $this->assertSame(1, $fake->batchCallCount());

        $lineA->refresh();
        $lineB->refresh();
        $lineC->refresh();

        $this->assertSame('Subscription Management', $lineA->text['en']);
        $this->assertSame('machine', $lineA->translation_meta['en']['origin']);
        $this->assertSame(sha1('订阅管理'), $lineA->translation_meta['en']['source_hash']);
        $this->assertSame('Blocked :count anomalous requests', $lineC->text['en']);

        // Human edits lineB in admin panel -> marked as human
        $lineB->saveFromHumanEdit([
            'text' => [
                'zh_CN' => '系统设置',
                'en' => 'Console Preferences (Human)',
            ],
        ], 'zh_CN');

        $this->assertSame('human', $lineB->fresh()->translation_meta['en']['origin']);

        // Re-running translate MUST NOT overwrite human-edited lineB
        Artisan::call('translations:translate', [
            '--from' => 'zh_CN',
            '--to' => 'en',
            '--driver' => 'fake',
        ]);

        $this->assertSame('Console Preferences (Human)', $lineB->fresh()->text['en']);

        // Mutate base Chinese text on lineA -> lineA becomes stale while lineC stays fresh
        $lineA->update([
            'source' => ['zh_CN' => '订阅与账单管理'],
            'text' => [
                'zh_CN' => '订阅与账单管理',
                'en' => 'Subscription Management',
            ],
        ]);
        $this->assertTrue($lineA->fresh()->isLocaleStale('en', 'zh_CN'));
        $this->assertFalse($lineC->fresh()->isLocaleStale('en', 'zh_CN'));

        $staleFake = new FakeTranslationDriver(
            translator: static fn (string $text): string => $text === '订阅与账单管理'
                ? 'Subscription & Billing Management'
                : 'SHOULD_NOT_BE_CALLED',
        );
        $this->app->instance(FakeTranslationDriver::class, $staleFake);

        Artisan::call('translations:translate', [
            '--from' => 'zh_CN',
            '--to' => 'en',
            '--driver' => 'fake',
            '--retranslate-stale' => true,
        ]);

        // Only stale lineA was sent in the single batch!
        $this->assertSame(1, $staleFake->batchCallCount());
        $this->assertSame(['订阅与账单管理'], $staleFake->recordedBatches()[0]['texts']);
        $this->assertSame('Subscription & Billing Management', $lineA->fresh()->text['en']);
        $this->assertSame('Console Preferences (Human)', $lineB->fresh()->text['en']);
        $this->assertSame('Blocked :count anomalous requests', $lineC->fresh()->text['en']);
    }

    public function test_google_and_openai_drivers_send_chunked_batch_requests_and_block_corrupted_placeholders(): void
    {
        $this->app->bind(TranslationSettings::class, static fn (): TranslationSettings => new class implements TranslationSettings
        {
            public function baseLocale(): string
            {
                return 'zh_CN';
            }

            public function targetLocales(): array
            {
                return ['en'];
            }

            public function defaultDriver(): string
            {
                return 'google';
            }

            public function googleApiKey(): ?string
            {
                return 'test-google-key';
            }

            public function allowGoogleFreeFallback(): bool
            {
                return false;
            }

            public function openAiBaseUrl(): ?string
            {
                return 'https://api.openai.com/v1';
            }

            public function openAiApiKey(): ?string
            {
                return 'test-openai-key';
            }

            public function openAiModel(): ?string
            {
                return 'gpt-4o-mini';
            }

            public function deepLApiKey(): ?string
            {
                return null;
            }

            public function deepLBaseUrl(): ?string
            {
                return null;
            }
        });

        $valid = LanguageLine::query()->create([
            'namespace' => '*',
            'group' => '*',
            'key' => '角色管理',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '角色管理'],
            'text' => ['zh_CN' => '角色管理'],
        ]);

        $brokenPlaceholder = LanguageLine::query()->create([
            'namespace' => '*',
            'group' => '*',
            'key' => '将在 :time 自动关闭',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => '将在 :time 自动关闭'],
            'text' => ['zh_CN' => '将在 :time 自动关闭'],
        ]);

        Http::fake([
            'https://translation.googleapis.com/language/translate/v2*' => Http::response([
                'data' => [
                    'translations' => [
                        ['translatedText' => 'Role Management'],
                        // Engine corrupted/dropped ZXQPH0ZXQ!
                        ['translatedText' => 'Will close automatically soon'],
                    ],
                ],
            ], 200),
        ]);

        Artisan::call('translations:translate', [
            '--driver' => 'google',
            '--to' => 'en',
        ]);

        Http::assertSentCount(1);
        $this->assertSame('Role Management', $valid->fresh()->text['en']);
        $this->assertArrayNotHasKey('en', $brokenPlaceholder->fresh()->text ?? []);
    }

    public function test_scanner_extracts_chinese_base_keys_without_overwriting_existing_translations(): void
    {
        $tmpDir = sys_get_temp_dir().'/fk-scan-'.uniqid();
        File::makeDirectory($tmpDir, 0755, true);

        try {
            File::put($tmpDir.'/Sample.php', <<<'PHP'
<?php
$a = __('后台安全与观测设置');
$b = __('推送端点必须为可解析的公网 http/https URL，禁止内网.回环地址。');
$c = trans('messages.welcome_user');
PHP);

            LanguageLine::query()->create([
                'namespace' => '*',
                'group' => '*',
                'key' => '后台安全与观测设置',
                'base_locale' => 'zh_CN',
                'source' => ['zh_CN' => '后台安全与观测设置'],
                'text' => [
                    'zh_CN' => '后台安全与观测设置',
                    'en' => 'Existing Custom Title',
                ],
            ]);

            $report = app(TranslationScanner::class)->scan(fix: true, paths: [$tmpDir]);

            $this->assertSame(3, $report->scannedCount);
            $this->assertSame(2, $report->insertedCount);

            $existing = LanguageLine::query()->where('key', '后台安全与观测设置')->firstOrFail();
            $this->assertSame('Existing Custom Title', $existing->text['en']);

            $periodKey = LanguageLine::query()
                ->where('group', '*')
                ->where('key', '推送端点必须为可解析的公网 http/https URL，禁止内网.回环地址。')
                ->first();
            $this->assertNotNull($periodKey);

            $grouped = LanguageLine::query()
                ->where('group', 'messages')
                ->where('key', 'welcome_user')
                ->first();
            $this->assertNotNull($grouped);
        } finally {
            File::deleteDirectory($tmpDir);
        }
    }

    public function test_octane_events_flush_translator_loaded_lines_in_place_and_loader_falls_back_when_table_missing(): void
    {
        $this->assertNotContains('translator', (array) config('octane.flush', []));

        if (! class_exists(RequestReceived::class)) {
            require_once __DIR__.'/Stubs/OctaneOperationEvents.php';
        }

        (new FilamentKitServiceProvider($this->app))->boot();

        $line = LanguageLine::query()->create([
            'namespace' => '*',
            'group' => 'validation',
            'key' => 'required',
            'base_locale' => 'zh_CN',
            'source' => ['zh_CN' => ':attribute 不能为空'],
            'text' => [
                'zh_CN' => ':attribute 不能为空',
                'en' => 'The :attribute field is required (v1).',
            ],
        ]);

        $translator = app('translator');
        $validatorFactory = app('validator');
        $loader = $translator->getLoader();
        $initialJsonPathCount = count($loader->jsonPaths());

        $this->assertSame('The email field is required (v1).', Validator::make(['email' => ''], ['email' => 'required'])->errors()->first('email'));

        // Simulate DB update by another worker (clears cache, leaving in-memory $loaded stale in this worker)
        DB::table('language_lines')
            ->where('id', $line->id)
            ->update([
                'text' => json_encode([
                    'zh_CN' => ':attribute 不能为空',
                    'en' => 'The :attribute field is required (v2).',
                ], JSON_UNESCAPED_UNICODE),
            ]);
        DatabaseTranslationLoader::forgetGroup('*', 'validation');

        // Dispatching RequestReceived / TaskReceived / TickReceived clears $loaded in place
        Event::dispatch(new RequestReceived($this->app, $this->app));
        $this->assertSame($translator, app('translator'));
        $this->assertSame($validatorFactory, app('validator'));
        $this->assertCount($initialJsonPathCount, $loader->jsonPaths());
        $this->assertSame('The email field is required (v2).', Validator::make(['email' => ''], ['email' => 'required'])->errors()->first('email'));

        // Verify TaskReceived and TickReceived also clear $loaded without growing jsonPaths
        DB::table('language_lines')
            ->where('id', $line->id)
            ->update([
                'text' => json_encode([
                    'zh_CN' => ':attribute 不能为空',
                    'en' => 'The :attribute field is required (v3).',
                ], JSON_UNESCAPED_UNICODE),
            ]);
        DatabaseTranslationLoader::forgetGroup('*', 'validation');

        Event::dispatch(new TaskReceived($this->app, $this->app));
        $this->assertSame('The email field is required (v3).', __('validation.required', ['attribute' => 'email'], 'en'));

        DB::table('language_lines')
            ->where('id', $line->id)
            ->update([
                'text' => json_encode([
                    'zh_CN' => ':attribute 不能为空',
                    'en' => 'The :attribute field is required (v4).',
                ], JSON_UNESCAPED_UNICODE),
            ]);
        DatabaseTranslationLoader::forgetGroup('*', 'validation');

        Event::dispatch(new TickReceived($this->app, $this->app));
        $this->assertSame('The email field is required (v4).', __('validation.required', ['attribute' => 'email'], 'en'));
        $this->assertCount($initialJsonPathCount, $loader->jsonPaths());

        DB::statement('DROP TABLE language_lines');
        DatabaseTranslationLoader::flushAllCaches();

        // Must never crash when table does not exist yet
        $this->assertSame('Search menu', __('filament-kit::kit.nav_search.trigger', [], 'en'));
    }

    private function tokenAt(object $protection, int $index): string
    {
        return array_keys($protection->tokens)[$index];
    }
}
