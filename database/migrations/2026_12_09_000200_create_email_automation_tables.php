<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Editable email texts. {{shop_name}} style placeholders are filled in when sent.
        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('subject', 190);
            $table->text('body');
            $table->timestamps();
        });

        // "When X happens, send these emails". Off until someone switches it on.
        Schema::create('email_automations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('trigger', 60)->default('app.installed');
            $table->foreignId('partner_app_id')->nullable()->constrained('partner_apps')->nullOnDelete();
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::create('automation_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('email_automation_id')->constrained('email_automations')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(1);
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->foreignId('email_template_id')->constrained('email_templates')->restrictOnDelete();
            $table->timestamps();
        });

        // One row per step per store: when it is due and what happened.
        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_step_id')->constrained('automation_steps')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->unsignedBigInteger('partner_app_id')->nullable();
            $table->dateTime('run_at')->index();
            $table->timestamp('sent_at')->nullable();
            $table->string('status', 20)->default('pending')->index(); // pending, sending, sent, skipped, failed
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['automation_step_id', 'shop_id']);
        });

        // The welcome email, ready to read and edit. The automation stays OFF.
        $now = now();
        $templateId = DB::table('email_templates')->insertGetId([
            'name' => 'Welcome to BRIX Convert',
            'subject' => 'Get Started with BRIX – We’ll Handle the Setup!',
            'body' => "Welcome to BRIX Convert!\n\n"
                ."We’re delighted to have you onboard.\n\n"
                ."Our onboarding team is here to ensure a seamless experience, from installation to product walkthrough and complete store customisation.\n\n"
                ."If you’d like assistance with the setup, simply reply “YES” and book a convenient time using the link below. Our team will personally guide you through the entire process.\n\n"
                ."Book your onboarding session:\n\n"
                ."https://calendly.com/d/dwc2-mqv-ynv/brix-try-on-product-demo\n\n\n"
                ."The entire onboarding, product walkthrough and customisation support are 100% FREE.\n"
                ."We look forward to helping you unlock the full potential of BRIX Convert.\n\n"
                ."Warm regards,\nTeam BRIX",
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $automationId = DB::table('email_automations')->insertGetId([
            'name' => 'Welcome email on install',
            'trigger' => 'app.installed',
            'partner_app_id' => null,
            'is_active' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('automation_steps')->insert([
            'email_automation_id' => $automationId,
            'position' => 1,
            'delay_minutes' => 0,
            'email_template_id' => $templateId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_steps');
        Schema::dropIfExists('email_automations');
        Schema::dropIfExists('email_templates');
    }
};
