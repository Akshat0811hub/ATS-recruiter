<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('whatsapp_sender_number', 16)->nullable()->unique();
            $table->text('aisensy_api_key')->nullable();
            $table->string('aisensy_key_fingerprint', 64)->nullable()->unique();
            $table->json('aisensy_campaigns')->nullable();
        });

        Schema::table('candidates', function (Blueprint $table): void {
            $table->timestamp('whatsapp_opted_in_at')->nullable();
            $table->string('whatsapp_opted_in_number', 16)->nullable();
        });

        Schema::create('scheduled_whatsapp_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('candidate_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recruiter_id')->constrained('users')->cascadeOnDelete();
            $table->string('sender_key_fingerprint', 64);
            $table->string('sender_number', 16);
            $table->string('recipient_number', 16);
            $table->string('template_key', 30);
            $table->string('campaign_name', 120);
            $table->text('parameters');
            $table->timestamp('send_at');
            $table->timestamp('interview_at')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->string('status_detail', 160)->nullable();
            $table->timestamps();
            $table->index(['status', 'send_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_whatsapp_messages');

        Schema::table('candidates', function (Blueprint $table): void {
            $table->dropColumn(['whatsapp_opted_in_at', 'whatsapp_opted_in_number']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['whatsapp_sender_number']);
            $table->dropUnique(['aisensy_key_fingerprint']);
            $table->dropColumn(['whatsapp_sender_number', 'aisensy_api_key', 'aisensy_key_fingerprint', 'aisensy_campaigns']);
        });
    }
};
