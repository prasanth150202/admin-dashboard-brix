<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The designed (HTML) version of a template. `body` keeps the plain-text version
        // that goes out alongside it; it is made from this when the template is saved.
        Schema::table('email_templates', fn (Blueprint $table) => $table->longText('body_html')->nullable()->after('body'));
    }

    public function down(): void
    {
        Schema::table('email_templates', fn (Blueprint $table) => $table->dropColumn('body_html'));
    }
};
