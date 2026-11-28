<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Saved answers the team drops into a chat reply (Chats → quick replies). Shared by everyone.
        Schema::create('quick_replies', function (Blueprint $table) {
            $table->id();
            $table->string('title', 60);
            $table->text('body');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('quick_replies')->insert(collect([
            ['Hello', 'Hi {name}, thanks for reaching out! I’m looking into this now.'],
            ['Need access', 'Could you approve our collaborator request so we can check this in your store? You’ll find it in Shopify under Settings → Users.'],
            ['Checking', 'Thanks for the details. I’m checking this with our team and will update you here shortly.'],
            ['Fixed', 'All fixed now. Could you check on your store and let me know if everything looks right?'],
            ['Follow up', 'Just following up: is everything working on your side now?'],
            ['Close', 'Glad that’s sorted! I’ll close this chat now. Write here anytime if you need anything else.'],
        ])->map(fn ($r, $i) => ['title' => $r[0], 'body' => $r[1], 'position' => $i, 'created_at' => $now, 'updated_at' => $now])->all());
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_replies');
    }
};
