<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_offer_searches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('query');
            $table->json('offers');
            $table->json('leads');
            $table->timestamps();
            $table->index(['product_id', 'user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_offer_searches');
    }
};
