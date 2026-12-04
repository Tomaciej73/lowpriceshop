<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('auto_discovery_enabled')->default(false)->index();
            $table->string('discovery_query')->nullable();
            $table->timestamp('next_discovery_at')->nullable()->index();
            $table->timestamp('last_discovery_at')->nullable();
            $table->string('last_discovery_status', 32)->nullable();
            $table->json('discovery_summary')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn([
            'auto_discovery_enabled', 'discovery_query', 'next_discovery_at', 'last_discovery_at', 'last_discovery_status', 'discovery_summary',
        ]));
    }
};
