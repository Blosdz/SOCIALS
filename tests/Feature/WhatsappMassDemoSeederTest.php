<?php

namespace Tests\Feature;

use App\Models\Adviser;
use Database\Seeders\WhatsappMassDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappMassDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_isolated_idempotent_demo_data_without_provider_deliveries(): void
    {
        $this->seed(WhatsappMassDemoSeeder::class);
        $this->seed(WhatsappMassDemoSeeder::class);

        $this->assertSame(2, DB::table('advisers')->whereIn('email', [
            'ana.whatsapp@example.test', 'luis.whatsapp@example.test',
        ])->count());
        $this->assertSame(2, DB::table('whatsapp_numbers')->where('is_demo', true)->count());
        $this->assertSame(4, DB::table('whatsapp_conversations')->whereIn('phone_number_id', [
            'demo-360dialog-ana', 'demo-360dialog-luis',
        ])->count());
        $this->assertSame(8, DB::table('whatsapp_messages')->where('status', 'simulated')->count());
        $this->assertSame(2, DB::table('whatsapp_campaigns')->where('status', 'draft')->count());
        $this->assertSame(4, DB::table('whatsapp_campaign_recipients')->count());
        $this->assertSame(1, DB::table('whatsapp_campaign_recipients')->where('status', 'skipped')->count());
        $this->assertSame(0, DB::table('whatsapp_messages')->whereNotNull('provider_message_id')->count());

        $mismatches = DB::table('whatsapp_conversations as conversation')
            ->leftJoin('whatsapp_numbers as number', 'number.phone_number_id', '=', 'conversation.phone_number_id')
            ->whereColumn('conversation.assigned_adviser_id', '!=', 'number.adviser_id')
            ->count();

        $this->assertSame(0, $mismatches);

        $ana = Adviser::where('email', 'ana.whatsapp@example.test')->firstOrFail();
        $luis = Adviser::where('email', 'luis.whatsapp@example.test')->firstOrFail();
        $ana->forceFill(['api_token' => hash('sha256', 'ana-demo-token')])->save();
        $luis->forceFill(['api_token' => hash('sha256', 'luis-demo-token')])->save();

        config()->set('services.whatsapp.phone_number_ids', 'sandbox');
        $this->withToken('ana-demo-token')->getJson('/api/whatsapp/conversations')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.is_demo', true);
        $this->withToken('luis-demo-token')->getJson('/api/whatsapp/conversations')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.is_demo', true);

        $anaConversation = DB::table('whatsapp_conversations')
            ->where('phone_number_id', 'demo-360dialog-ana')->first();
        $this->withToken('luis-demo-token')->getJson("/api/whatsapp/conversations/{$anaConversation->id}")
            ->assertNotFound();

        Http::preventStrayRequests();
        $this->withToken('ana-demo-token')->postJson("/api/whatsapp/conversations/{$anaConversation->id}/messages", [
            'body' => 'Intento de envío',
        ])->assertUnprocessable();
        Http::assertNothingSent();
    }
}
