<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cmf_agent_oauth_device_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('device_code_hash', 64)->unique();
            // 用户码是给人看、手工输入的短码：必须全局唯一，否则同一个码可能对应两条授权。
            $table->string('user_code_hash', 64)->unique();
            $table->string('client_id', 255)->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_type', 255)->nullable();
            $table->json('scopes');
            $table->json('abilities');
            $table->string('tenant_slug', 255)->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('last_polled_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('denied_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cmf_agent_oauth_device_codes');
    }
};
