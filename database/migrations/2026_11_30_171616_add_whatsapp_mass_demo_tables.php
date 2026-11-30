<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_numbers', function (Blueprint $table): void {
            $table->string('provider', 30)->default('360dialog');
            $table->string('environment', 20)->default('sandbox');
            $table->string('api_key_env')->nullable();
            $table->boolean('is_demo')->default(false);
        });

        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable();
        });

        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->string('error_code', 100)->nullable();
            $table->text('error_details')->nullable();
        });

        Schema::create('whatsapp_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('phone_number_id');
            $table->unsignedBigInteger('adviser_id');
            $table->string('name');
            $table->string('template_name');
            $table->string('template_language', 20);
            $table->string('status', 20)->default('draft');
            $table->timestamps();
        });

        Schema::create('whatsapp_campaign_recipients', function (Blueprint $table): void {
            $table->unsignedBigInteger('campaign_id');
            $table->string('recipient_phone', 255);
            $table->primary(['campaign_id', 'recipient_phone']);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('error_code', 100)->nullable();
            $table->text('error_details')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('whatsapp_consents', function (Blueprint $table): void {
            $table->string('phone_number_id');
            $table->string('customer_phone', 255);
            $table->primary(['phone_number_id', 'customer_phone']);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('status', 20);
            $table->string('source')->nullable();
            $table->timestamp('opted_in_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_consents');
        Schema::dropIfExists('whatsapp_campaign_recipients');
        Schema::dropIfExists('whatsapp_campaigns');

        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            $table->dropColumn(['error_code', 'error_details']);
        });

        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            $table->dropColumn('customer_id');
        });

        Schema::table('whatsapp_numbers', function (Blueprint $table): void {
            $table->dropColumn(['provider', 'environment', 'api_key_env', 'is_demo']);
        });
    }
};
