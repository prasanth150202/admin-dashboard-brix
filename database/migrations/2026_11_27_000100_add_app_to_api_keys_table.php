<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A key made for one app: chats and installs sent with it belong to that app, whatever name they send.
        Schema::table('api_keys', function (Blueprint $table) {
            $table->foreignId('partner_app_id')->nullable()->after('prefix')->constrained('partner_apps')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table) {
            $table->dropConstrainedForeignId('partner_app_id');
        });
    }
};
