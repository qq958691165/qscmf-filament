<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hidden_key_test_users', function (Blueprint $table): void {
            $table->increments('legacy_secret');
            $table->string('name');
            $table->string('email');
        });

        Schema::create('stringable_value_test_users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->text('payload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stringable_value_test_users');
        Schema::dropIfExists('hidden_key_test_users');
    }
};
