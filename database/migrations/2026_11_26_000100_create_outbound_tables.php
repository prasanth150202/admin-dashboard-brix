<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The Partner API has no contact details; each app reports them on install (POST /api/installs).
        Schema::table('shops', function (Blueprint $table) {
            $table->string('owner_name')->nullable()->after('name');
            $table->string('email')->nullable()->index()->after('owner_name');
            $table->string('contact_email')->nullable()->after('email');
            $table->string('phone', 40)->nullable()->after('contact_email');
            $table->string('country', 2)->nullable()->after('phone');
            $table->string('shopify_plan')->nullable()->after('country');
            $table->timestamp('contact_updated_at')->nullable()->after('shopify_plan');
        });

        // Stores with the app installed are kept on this Brevo list.
        Schema::table('partner_apps', function (Blueprint $table) {
            $table->unsignedBigInteger('brevo_list_id')->nullable()->after('api_key');
        });

        Schema::create('webhooks', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('url', 2000);
            // Signs every request body (HMAC-SHA256) so the receiver can check it came from here.
            $table->string('secret');
            // Event names, or ["*"] for all of them.
            $table->json('events');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // One row per thing to send: a webhook call or a Brevo contact update. Retried until it works.
        Schema::create('outbound_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // webhook | brevo
            $table->string('target');
            $table->foreignId('webhook_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('event')->index();
            $table->json('payload');
            // pending | sent | failed
            $table->string('status')->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_deliveries');
        Schema::dropIfExists('webhooks');

        Schema::table('partner_apps', function (Blueprint $table) {
            $table->dropColumn('brevo_list_id');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->dropIndex(['email']);
            $table->dropColumn(['owner_name', 'email', 'contact_email', 'phone', 'country', 'shopify_plan', 'contact_updated_at']);
        });
    }
};
