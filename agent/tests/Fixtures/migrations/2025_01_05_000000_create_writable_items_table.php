<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('writable_items', function (Blueprint $table): void {
            $table->id();
            // slug 是表单必填但不在表格可见列；数据库侧保持 nullable，避免影响无关用例。
            $table->string('slug')->nullable();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->integer('quantity')->nullable();
            $table->boolean('is_active')->nullable();
            $table->string('secret')->nullable();
            $table->string('status')->nullable();
            $table->string('opt_status')->nullable();
            $table->string('sku')->nullable();
            $table->string('locked')->nullable();
            $table->string('edit_locked')->nullable();
            $table->string('dyn_status')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('writable_items');
    }
};
