<?php

namespace Database\Seeders;

use App\Models\Adviser;
use App\Models\Customer;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WhatsappMassDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('El seeder de WhatsApp solo se permite en local o testing.');
        }

        $demoAdvisers = [
            [
                'name' => 'Ana Demo',
                'email' => 'ana.whatsapp@example.test',
                'number_id' => 'demo-360dialog-ana',
                'display_phone' => 'Número simulado Ana',
                'customers' => [
                    ['name' => 'María Demo', 'phone' => '+15550100001', 'dni' => '00000001', 'opted_out' => false],
                    ['name' => 'Carla Demo', 'phone' => '+15550100002', 'dni' => '00000002', 'opted_out' => true],
                ],
            ],
            [
                'name' => 'Luis Demo',
                'email' => 'luis.whatsapp@example.test',
                'number_id' => 'demo-360dialog-luis',
                'display_phone' => 'Número simulado Luis',
                'customers' => [
                    ['name' => 'José Demo', 'phone' => '+15550100003', 'dni' => '00000003', 'opted_out' => false],
                    ['name' => 'Rosa Demo', 'phone' => '+15550100004', 'dni' => '00000004', 'opted_out' => false],
                ],
            ],
        ];

        DB::transaction(function () use ($demoAdvisers): void {
            foreach ($demoAdvisers as $data) {
                $adviser = Adviser::firstOrCreate(
                    ['email' => $data['email']],
                    ['name' => $data['name'], 'password' => 'password123'],
                );

                $number = WhatsappNumber::firstOrNew(['phone_number_id' => $data['number_id']]);
                $number->forceFill([
                    'display_phone' => $data['display_phone'],
                    'adviser_id' => $adviser->id,
                    'provider' => '360dialog',
                    'environment' => 'sandbox',
                    'is_demo' => true,
                ])->save();

                $campaign = DB::table('whatsapp_campaigns')
                    ->where('phone_number_id', $number->phone_number_id)
                    ->where('name', 'Campaña simulada de bienvenida')
                    ->first();

                $campaignId = $campaign?->id ?? DB::table('whatsapp_campaigns')->insertGetId([
                    'phone_number_id' => $number->phone_number_id,
                    'adviser_id' => $adviser->id,
                    'name' => 'Campaña simulada de bienvenida',
                    'template_name' => 'demo_bienvenida',
                    'template_language' => 'es',
                    'status' => 'draft',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                foreach ($data['customers'] as $customerData) {
                    $customer = Customer::firstOrCreate(
                        ['adviser_id' => $adviser->id, 'phone' => $customerData['phone']],
                        [
                            'name' => $customerData['name'],
                            'dni' => $customerData['dni'],
                            'email' => strtolower(explode(' ', $customerData['name'])[0]).'.demo@example.test',
                        ],
                    );

                    $conversation = WhatsappConversation::firstOrNew([
                        'phone_number_id' => $number->phone_number_id,
                        'customer_phone' => $customer->phone,
                    ]);
                    $conversation->forceFill([
                        'business_phone' => $number->display_phone,
                        'customer_name' => $customer->name,
                        'customer_id' => $customer->id,
                        'assigned_adviser_id' => $adviser->id,
                        'last_inbound_at' => now()->subHours(25),
                    ])->save();

                    WhatsappMessage::firstOrCreate(
                        ['conversation_id' => $conversation->id, 'direction' => 'incoming', 'body' => '[DEMO] Hola, quisiera información.'],
                        ['type' => 'text', 'status' => 'simulated', 'occurred_at' => now()->subHours(26)],
                    );
                    WhatsappMessage::firstOrCreate(
                        ['conversation_id' => $conversation->id, 'direction' => 'outgoing', 'body' => '[DEMO] Gracias por escribirnos. Un asesor te ayudará.'],
                        ['type' => 'text', 'status' => 'simulated', 'sent_by_adviser_id' => $adviser->id, 'occurred_at' => now()->subHours(25)],
                    );

                    DB::table('whatsapp_consents')->insertOrIgnore([
                        'phone_number_id' => $number->phone_number_id,
                        'customer_phone' => $customer->phone,
                        'customer_id' => $customer->id,
                        'status' => $customerData['opted_out'] ? 'opted_out' : 'opted_in',
                        'source' => 'demo_simulated',
                        'opted_in_at' => now()->subDays(2),
                        'opted_out_at' => $customerData['opted_out'] ? now()->subDay() : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    DB::table('whatsapp_campaign_recipients')->insertOrIgnore([
                        'campaign_id' => $campaignId,
                        'recipient_phone' => $customer->phone,
                        'customer_id' => $customer->id,
                        'conversation_id' => $conversation->id,
                        'status' => $customerData['opted_out'] ? 'skipped' : 'pending',
                        'error_code' => $customerData['opted_out'] ? 'opted_out' : null,
                        'error_details' => $customerData['opted_out'] ? 'Baja simulada del cliente.' : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        });
    }
}
