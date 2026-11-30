<?php

namespace Tests\Feature;

use App\Models\Adviser;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappNumber;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class WhatsappConversationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_webhook_requires_configured_token(): void
    {
        config()->set('services.whatsapp.webhook_token', 'verify-test');
        config()->set('services.whatsapp.phone_number_ids', 'business-123');

        $this->postJson('/api/webhooks/whatsapp', ['object' => 'whatsapp_business_account'])
            ->assertForbidden();

        $this->postJson('/api/webhooks/whatsapp?token=verify-test', [
            'object' => 'whatsapp_business_account',
            'entry' => [],
        ])->assertOk();
    }

    public function test_incoming_message_is_visible_only_to_the_adviser_who_connects_its_number(): void
    {
        config()->set('services.whatsapp.webhook_token', 'verify-test');
        config()->set('services.whatsapp.api_key', 'sandbox-test-key');
        config()->set('services.whatsapp.api_url', 'https://waba-sandbox.360dialog.io/v1');
        config()->set('services.whatsapp.recipient', '51912345678');
        config()->set('services.whatsapp.recipient_type', 'phone');
        config()->set('services.whatsapp.phone_number_ids', 'business-123');

        $adviser = $this->createAdviser('ana@example.test', 'ana-token');
        $this->createAdviser('luis@example.test', 'luis-token');

        $this->receiveIncoming('wamid.incoming')->assertOk();
        $this->receiveIncoming('wamid.incoming')->assertOk();

        $conversation = WhatsappConversation::query()->firstOrFail();
        $this->assertSame(1, WhatsappMessage::query()->count());
        $this->assertSame('+51912345678', $conversation->customer_phone);

        $this->getJson('/api/whatsapp/conversations')->assertUnauthorized();
        $this->withToken('ana-token')->getJson('/api/whatsapp/conversations')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->withToken('ana-token')->postJson('/api/whatsapp/numbers', [
            'phone_number_id' => 'business-123',
        ])->assertOk();
        $this->assertDatabaseHas('whatsapp_conversations', [
            'id' => $conversation->id,
            'assigned_adviser_id' => $adviser->id,
        ]);
        $this->withToken('ana-token')->getJson('/api/whatsapp/conversations')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->withToken('luis-token')->getJson("/api/whatsapp/conversations/{$conversation->id}")
            ->assertNotFound();
        $this->withToken('luis-token')->postJson('/api/whatsapp/numbers', [
            'phone_number_id' => 'business-123',
        ])->assertStatus(409);

        Http::preventStrayRequests();
        Http::fake([
            'https://waba-sandbox.360dialog.io/v1/messages' => Http::response([
                'messages' => [['id' => 'wamid.outgoing']],
            ], 200),
        ]);

        $this->withToken('ana-token')->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", [
            'body' => 'Hola, te ayudamos desde la empresa.',
        ])->assertCreated()->assertJsonPath('data.status', 'accepted');

        $this->assertDatabaseHas('whatsapp_messages', [
            'provider_message_id' => 'wamid.outgoing',
            'sent_by_adviser_id' => $adviser->id,
        ]);
        Http::assertSentCount(1);

        $this->withToken('ana-token')->deleteJson('/api/whatsapp/numbers/business-123')->assertOk();
        $this->withToken('luis-token')->postJson('/api/whatsapp/numbers', [
            'phone_number_id' => 'business-123',
        ])->assertOk();
        $this->withToken('ana-token')->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", [
            'body' => 'No autorizado',
        ])->assertNotFound();
    }

    public function test_expired_conversation_cannot_send_free_text(): void
    {
        config()->set('services.whatsapp.phone_number_ids', 'business-123');
        $adviser = $this->createAdviser('ana@example.test', 'ana-token');
        WhatsappNumber::create(['phone_number_id' => 'business-123', 'adviser_id' => $adviser->id]);
        $conversation = WhatsappConversation::create([
            'phone_number_id' => 'business-123',
            'customer_phone' => '+51912345678',
            'assigned_adviser_id' => $adviser->id,
            'last_inbound_at' => now()->subHours(25),
        ]);

        Http::preventStrayRequests();

        $this->withToken('ana-token')->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", [
            'body' => 'Hola',
        ])->assertUnprocessable();

        Http::assertNothingSent();
    }

    private function createAdviser(string $email, string $token): Adviser
    {
        $adviser = Adviser::create([
            'name' => 'Asesor de prueba',
            'email' => $email,
            'password' => 'test-password',
        ]);
        $adviser->forceFill(['api_token' => hash('sha256', $token)])->save();

        return $adviser;
    }

    private function receiveIncoming(string $messageId): TestResponse
    {
        $payload = json_encode([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => 'business-123', 'display_phone_number' => '+51999999999'],
                        'contacts' => [['profile' => ['name' => 'María Pérez']]],
                        'messages' => [[
                            'id' => $messageId,
                            'from' => '51912345678',
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => ['body' => 'Necesito información'],
                        ]],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/webhooks/whatsapp?token=verify-test', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }
}
