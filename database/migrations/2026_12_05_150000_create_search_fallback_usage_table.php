<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_fallback_usage', function (Blueprint $table): void {
            $table->string('provider', 16);
            $table->string('period', 7);
            $table->unsignedInteger('requests')->default(0);
            $table->string('status', 32)->default('unchecked');
            $table->unsignedInteger('remote_limit')->nullable();
            $table->unsignedInteger('remote_remaining')->nullable();
            $table->unsignedBigInteger('retry_at')->nullable();
            $table->primary(['provider', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_fallback_usage');
    }
};
