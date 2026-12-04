<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->json('search_preferences')->nullable());
        Schema::table('url_research', fn (Blueprint $table) => $table->foreignId('user_id')->nullable()->index()->constrained()->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('search_preferences'));
        Schema::table('url_research', fn (Blueprint $table) => $table->dropConstrainedForeignId('user_id'));
    }
};
