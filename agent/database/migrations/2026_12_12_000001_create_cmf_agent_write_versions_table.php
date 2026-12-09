<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore;

return new class extends Migration
{
    public function up(): void
    {
        // 表名唯一来源：与运行时 WriteVersionStore 共用同一常量，杜绝自定义表名与迁移不一致。
        Schema::create(WriteVersionStore::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string('resource', 191);
            $table->string('record_key', 191);
            $table->unsignedBigInteger('version')->default(0);
            $table->unique(['resource', 'record_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(WriteVersionStore::TABLE);
    }
};
