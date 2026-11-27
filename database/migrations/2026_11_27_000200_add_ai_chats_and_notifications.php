<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            // An app's AI is still answering this chat: shown, but nobody needs to reply yet.
            $table->boolean('ai_active')->default(false)->after('status');
            // The last message included in a notification email, so the next one only has what's new.
            $table->unsignedBigInteger('notified_message_id')->nullable()->after('resolved_at');
        });

        Schema::table('ticket_messages', function (Blueprint $table) {
            // null = the merchant (or a teammate when user_id is set); ai = the app's AI; system = an app's note.
            $table->string('sender', 10)->nullable()->after('user_id');
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::table('ticket_messages', fn (Blueprint $table) => $table->dropColumn('sender'));
        Schema::table('tickets', fn (Blueprint $table) => $table->dropColumn(['ai_active', 'notified_message_id']));
    }
};
