<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create("labeled_items", function (Blueprint $table): void {
            $table->id();
            $table->string("title")->nullable();
            $table->string("slug")->nullable();
            $table->string("status")->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists("labeled_items");
    }
};
