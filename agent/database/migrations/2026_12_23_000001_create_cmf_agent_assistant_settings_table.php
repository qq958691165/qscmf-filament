<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 助手 LLM 设置表：只保存一条当前生效的配置（单例行）。
 *
 * api_key 以 Laravel encrypted cast 加密后存放在 text 列，永不回显；表内不保存任何
 * 历史密钥。provider / base_url / model 决定运行时改写的 provider 配置。
 */
return new class extends Migration
{
    public const TABLE = 'cmf_agent_assistant_settings';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, static function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 64);
            $table->string('base_url', 2048)->nullable();
            $table->string('model', 255)->nullable();
            $table->text('api_key')->nullable();
            $table->string('updated_by', 191)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
