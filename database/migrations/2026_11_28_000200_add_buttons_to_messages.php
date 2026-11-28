<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Link buttons on a team reply, e.g. [{"label": "Schedule a call", "url": "https://calendly.com/…"}]. The apps draw them in their chat.
        Schema::table('ticket_messages', fn (Blueprint $table) => $table->json('buttons')->nullable()->after('body'));
        Schema::table('quick_replies', fn (Blueprint $table) => $table->json('buttons')->nullable()->after('body'));
    }

    public function down(): void
    {
        Schema::table('ticket_messages', fn (Blueprint $table) => $table->dropColumn('buttons'));
        Schema::table('quick_replies', fn (Blueprint $table) => $table->dropColumn('buttons'));
    }
};
