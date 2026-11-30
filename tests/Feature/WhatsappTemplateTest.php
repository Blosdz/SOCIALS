<?php

namespace Tests\Feature;

use App\Models\Adviser;
use App\Models\Customer;
use App\Models\WhatsappConversation;
use App\Models\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_template_starts_one_conversation_with_consent_and_cannot_be_repeated_immediately(): void
    {
        $this->configureSandbox();
        $adviser = $this->createAdviser('ana@example.test', 'ana-token');
        $otherAdviser = $this->createAdviser('luis@example.test', 'luis-token');
        WhatsappNumber::create(['phone_number_id' => 'sandbox', 'adviser_id' => $adviser->id]);
        $customer = $this->createCustomer($adviser);
        Http::preventStrayRequests();
        Http::fake(['https://waba-sandbox.360dialog.io/v1/messages' => Http::response([
            'messages' => [['id' => 'wamid.template-1']],
        ], 201)]);

        $payload = [
            'customer_id' => $customer->id,
            'phone_number_id' => 'sandbox',
            'consent_confirmed' => true,
            'consent_source' => 'web_form',
        ];
        $response = $this->withToken('ana-token')->postJson('/api/whatsapp/conversations/template', $payload)
            ->assertCreated()->assertJsonPath('data.type', 'template')->assertJsonPath('data.status', 'accepted');
        $conversationId = $response->json('conversation_id');

        $this->assertDatabaseHas('whatsapp_consents', [
            'phone_number_id' => 'sandbox',
            'customer_phone' => $customer->phone,
            'status' => 'opted_in',
        ]);
        $this->assertDatabaseHas('whatsapp_messages', [
            'conversation_id' => $conversationId,
            'provider_message_id' => 'wamid.template-1',
        ]);
        Http::assertSent(function ($request) use ($customer): bool {
            return $request['type'] === 'template'
                && $request['template']['name'] === 'disclaimer'
                && $request['to'] === ltrim($customer->phone, '+');
        });

        $this->withToken('ana-token')->postJson('/api/whatsapp/conversations/template', $payload)
            ->assertUnprocessable();
        $this->assertSame(1, DB::table('whatsapp_conversations')->count());
        Http::assertSentCount(1);

        $this->withToken('luis-token')->getJson("/api/whatsapp/conversations/{$conversationId}")
            ->assertNotFound();
        $this->assertNotSame($adviser->id, $otherAdviser->id);
    }

    public function test_expired_conversation_uses_template_and_waits_for_customer_reply(): void
    {
        $this->configureSandbox();
        $adviser = $this->createAdviser('ana@example.test', 'ana-token');
        WhatsappNumber::create(['phone_number_id' => 'sandbox', 'adviser_id' => $adviser->id]);
        $customer = $this->createCustomer($adviser);
        $conversation = WhatsappConversation::create([
            'phone_number_id' => 'sandbox',
            'customer_phone' => $customer->phone,
            'assigned_adviser_id' => $adviser->id,
            'last_inbound_at' => now()->subHours(25),
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://waba-sandbox.360dialog.io/v1/messages' => Http::response([
            'messages' => [['id' => 'wamid.template-2']],
        ], 201)]);

        $this->withToken('ana-token')->postJson("/api/whatsapp/conversations/{$conversation->id}/template", [
            'consent_confirmed' => true,
            'consent_source' => 'phone',
        ])->assertCreated();

        $this->withToken('ana-token')->postJson("/api/whatsapp/conversations/{$conversation->id}/messages", [
            'body' => 'Texto libre antes de la respuesta',
        ])->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_sandbox_refuses_another_recipient_and_respects_opt_out(): void
    {
        $this->configureSandbox();
        $adviser = $this->createAdviser('ana@example.test', 'ana-token');
        WhatsappNumber::create(['phone_number_id' => 'sandbox', 'adviser_id' => $adviser->id]);
        $customer = $this->createCustomer($adviser);
        Http::preventStrayRequests();

        $otherCustomer = Customer::create([
            'adviser_id' => $adviser->id,
            'name' => 'Otro cliente',
            'dni' => '87654321',
            'email' => 'otro@example.test',
            'phone' => '+51987654321',
        ]);
        $this->withToken('ana-token')->postJson('/api/whatsapp/conversations/template', [
            'customer_id' => $otherCustomer->id,
            'phone_number_id' => 'sandbox',
            'consent_confirmed' => true,
            'consent_source' => 'web_form',
        ])->assertUnprocessable();
        $this->assertSame(0, DB::table('whatsapp_conversations')->count());

        DB::table('whatsapp_consents')->insert([
            'phone_number_id' => 'sandbox',
            'customer_phone' => $customer->phone,
            'status' => 'opted_out',
        ]);
        $this->withToken('ana-token')->postJson('/api/whatsapp/conversations/template', [
            'customer_id' => $customer->id,
            'phone_number_id' => 'sandbox',
            'consent_confirmed' => true,
            'consent_source' => 'web_form',
        ])->assertUnprocessable();
        Http::assertNothingSent();
    }

    private function configureSandbox(): void
    {
        config()->set('services.whatsapp.phone_number_ids', 'sandbox');
        config()->set('services.whatsapp.api_url', 'https://waba-sandbox.360dialog.io/v1');
        config()->set('services.whatsapp.api_key', 'sandbox-test-key');
        config()->set('services.whatsapp.recipient', '51912345678');
        config()->set('services.whatsapp.recipient_type', 'phone');
    }

    private function createAdviser(string $email, string $token): Adviser
    {
        $adviser = Adviser::create(['name' => 'Asesor', 'email' => $email, 'password' => 'test-password']);
        $adviser->forceFill(['api_token' => hash('sha256', $token)])->save();

        return $adviser;
    }

    private function createCustomer(Adviser $adviser): Customer
    {
        return Customer::create([
            'adviser_id' => $adviser->id,
            'name' => 'Cliente de prueba',
            'dni' => '12345678',
            'email' => 'cliente@example.test',
            'phone' => '+51912345678',
        ]);
    }
}
