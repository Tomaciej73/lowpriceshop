<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('urls', function (Blueprint $table): void {
            $table->json('pending_offer_quote')->nullable();
            $table->boolean('notify_when_available')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('urls', fn (Blueprint $table) => $table->dropColumn(['pending_offer_quote', 'notify_when_available']));
    }
};
