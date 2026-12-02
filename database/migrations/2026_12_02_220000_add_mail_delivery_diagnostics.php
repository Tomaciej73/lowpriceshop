<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_mail_deliveries', function (Blueprint $table): void {
            $table->uuid('request_id')->nullable()->index();
            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('account_mail_deliveries', function (Blueprint $table): void {
            $table->dropIndex(['request_id']);
            $table->dropColumn(['request_id', 'last_error_code', 'last_error_reason']);
        });
    }
};
