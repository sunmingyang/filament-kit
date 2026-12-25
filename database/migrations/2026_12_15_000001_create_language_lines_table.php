<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('language_lines')) {
            return;
        }

        Schema::create('language_lines', static function (Blueprint $table): void {
            $table->id();
            $table->string('namespace', 64)->default('*');
            $table->string('group', 128)->default('*');
            $table->string('key', 500);
            $table->string('base_locale', 16)->default('zh_CN');
            $table->json('source')->nullable();
            $table->json('text')->nullable();
            $table->json('translation_meta')->nullable();
            $table->timestamps();

            $table->unique(['namespace', 'group', 'key'], 'language_lines_ns_group_key_unique');
            $table->index(['namespace', 'group'], 'language_lines_ns_group_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('language_lines');
    }
};
