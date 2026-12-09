<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When the one-time BRIX Convert welcome email went to this install's store. Null = not sent yet.
        Schema::table('app_installs', fn (Blueprint $table) => $table->timestamp('welcome_sent_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('app_installs', fn (Blueprint $table) => $table->dropColumn('welcome_sent_at'));
    }
};
