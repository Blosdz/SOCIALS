<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Models\WhatsappNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class WhatsappConversationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $adviserId = $request->attributes->get('adviser')->id;
        $allowedNumbers = array_filter(array_map('trim', explode(',', (string) config('services.whatsapp.phone_number_ids'))));
        $includeDemo = app()->environment('local', 'testing');
        $phoneNumberIds = WhatsappNumber::where('adviser_id', $adviserId)
            ->where(function ($query) use ($allowedNumbers, $includeDemo): void {
                $query->whereIn('phone_number_id', $allowedNumbers);
                if ($includeDemo) {
                    $query->orWhere('is_demo', true);
                }
            })->pluck('phone_number_id');
        $demoNumberIds = WhatsappNumber::where('adviser_id', $adviserId)
            ->where('is_demo', true)->pluck('phone_number_id');
        $conversations = WhatsappConversation::query()
            ->whereIn('phone_number_id', $phoneNumberIds)
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get();

        $conversations->each(function (WhatsappConversation $conversation) use ($demoNumberIds): void {
            $conversation->setAttribute('is_demo', $demoNumberIds->contains($conversation->phone_number_id));
        });

        return response()->json(['data' => $conversations]);
    }

    public function show(Request $request, WhatsappConversation $conversation): JsonResponse
    {
        $this->assertOwnedNumber($request, $conversation);

        $conversation->setAttribute('is_demo', WhatsappNumber::whereKey($conversation->phone_number_id)
            ->where('is_demo', true)->exists());

        return response()->json([
            'data' => $conversation,
            'messages' => $conversation->messages()->orderBy('occurred_at')->orderBy('id')->limit(200)->get(),
        ]);
    }

    public function send(Request $request, WhatsappConversation $conversation): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:4096']]);
        $adviserId = $request->attributes->get('adviser')->id;
        $this->assertOwnedNumber($request, $conversation);

        if (WhatsappNumber::whereKey($conversation->phone_number_id)->where('is_demo', true)->exists()) {
            return response()->json(['message' => 'Esta conversación es simulada y no admite envíos a 360dialog.'], 422);
        }

        if (! $conversation->last_inbound_at?->greaterThan(now()->subDay())) {
            return response()->json(['message' => 'La ventana de respuesta expiró. Se requiere una plantilla aprobada.'], 422);
        }

        $allowedNumbers = array_filter(array_map('trim', explode(',', (string) config('services.whatsapp.phone_number_ids'))));
        $apiKey = config('services.whatsapp.api_key');
        $apiUrl = rtrim((string) config('services.whatsapp.api_url'), '/');
        $isSandbox = str_contains($apiUrl, 'waba-sandbox.360dialog.io');
        $recipient = $isSandbox ? (string) config('services.whatsapp.recipient') : ltrim($conversation->customer_phone, '+');
        $recipientType = config('services.whatsapp.recipient_type', 'phone');

        if (! $apiKey || ! $recipient || ! in_array($recipientType, ['phone', 'bsuid'], true)
            || ! preg_match('/^https:\/\//', $apiUrl)
            || ! in_array($conversation->phone_number_id, $allowedNumbers, true)
            || ($isSandbox && $conversation->phone_number_id !== (array_values($allowedNumbers)[0] ?? null))
            || ($isSandbox && ltrim($conversation->customer_phone, '+') !== ltrim($recipient, '+'))) {
            return response()->json(['message' => 'WhatsApp no está configurado para este número.'], 503);
        }

        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outgoing',
            'type' => 'text',
            'body' => $data['body'],
            'status' => 'submitting',
            'sent_by_adviser_id' => $adviserId,
            'occurred_at' => now(),
        ]);

        try {
            $payload = [
                'messaging_product' => 'whatsapp',
                'type' => 'text',
                'text' => ['body' => $data['body']],
            ];

            if ($recipientType === 'phone') {
                $payload['recipient_type'] = 'individual';
                $payload['to'] = $recipient;
            } else {
                $payload['recipient'] = $recipient;
            }

            $response = Http::withHeaders(['D360-API-KEY' => $apiKey])
                ->connectTimeout(3)
                ->timeout(10)
                ->post("{$apiUrl}/messages", $payload);
        } catch (ConnectionException) {
            $message->update(['status' => 'unknown']);

            return response()->json(['message' => 'No se pudo confirmar el envío. Revisa la conversación antes de reenviar.'], 503);
        }

        $providerId = $response->json('messages.0.id');

        if (! $response->successful() || ! is_string($providerId) || $providerId === '') {
            $message->update(['status' => 'failed']);

            return response()->json(['message' => '360dialog rechazó el mensaje. Revisa la API key, el destinatario de prueba y el límite del sandbox.'], 502);
        }

        $message->update(['provider_message_id' => $providerId, 'status' => 'accepted']);
        $conversation->touch();

        return response()->json(['data' => $message], 201);
    }

    public function startWithTemplate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'phone_number_id' => ['required', 'string'],
            'consent_confirmed' => ['required', 'accepted'],
            'consent_source' => ['required', 'in:web_form,phone,in_person,whatsapp,other'],
        ]);
        $adviserId = $request->attributes->get('adviser')->id;
        $customer = Customer::whereKey($data['customer_id'])->where('adviser_id', $adviserId)->firstOrFail();
        $number = WhatsappNumber::whereKey($data['phone_number_id'])->where('adviser_id', $adviserId)
            ->where('is_demo', false)->firstOrFail();
        $allowedNumbers = array_filter(array_map('trim', explode(',', (string) config('services.whatsapp.phone_number_ids'))));

        if (! in_array($number->phone_number_id, $allowedNumbers, true)) {
            abort(404);
        }

        $apiUrl = (string) config('services.whatsapp.api_url');
        if (! config('services.whatsapp.api_key') || ! preg_match('/^https:\/\//', $apiUrl)) {
            return response()->json(['message' => 'El canal de 360dialog no está configurado.'], 503);
        }

        if (! str_contains($apiUrl, 'waba-sandbox.360dialog.io')
            && (! config('services.whatsapp.template_name') || ! config('services.whatsapp.template_language'))) {
            return response()->json(['message' => 'Configura una plantilla aprobada y su idioma para este canal.'], 503);
        }

        if (str_contains($apiUrl, 'waba-sandbox.360dialog.io')
            && ($number->phone_number_id !== ($allowedNumbers[0] ?? null)
                || ltrim($customer->phone, '+') !== ltrim((string) config('services.whatsapp.recipient'), '+'))) {
            return response()->json(['message' => 'El sandbox solo puede contactar al teléfono vinculado a su API key.'], 422);
        }

        if (DB::table('whatsapp_consents')->where('phone_number_id', $number->phone_number_id)
            ->where('customer_phone', $customer->phone)->where('status', 'opted_out')->exists()) {
            return response()->json(['message' => 'El cliente solicitó no recibir mensajes de este número.'], 422);
        }

        $conversation = WhatsappConversation::firstOrCreate(
            ['phone_number_id' => $number->phone_number_id, 'customer_phone' => $customer->phone],
            [
                'business_phone' => $number->display_phone,
                'customer_name' => $customer->name,
                'customer_id' => $customer->id,
                'assigned_adviser_id' => $adviserId,
            ],
        );
        $conversation->forceFill([
            'business_phone' => $number->display_phone,
            'customer_name' => $customer->name,
            'customer_id' => $customer->id,
            'assigned_adviser_id' => $adviserId,
        ])->save();

        return $this->dispatchTemplate($request, $conversation, $data);
    }

    public function sendTemplate(Request $request, WhatsappConversation $conversation): JsonResponse
    {
        $data = $request->validate([
            'consent_confirmed' => ['required', 'accepted'],
            'consent_source' => ['required', 'in:web_form,phone,in_person,whatsapp,other'],
        ]);
        $this->assertOwnedNumber($request, $conversation);

        return $this->dispatchTemplate($request, $conversation, $data);
    }

    private function dispatchTemplate(Request $request, WhatsappConversation $conversation, array $data): JsonResponse
    {
        if (WhatsappNumber::whereKey($conversation->phone_number_id)->where('is_demo', true)->exists()) {
            return response()->json(['message' => 'La conversación simulada no admite envíos a 360dialog.'], 422);
        }

        if ($conversation->last_inbound_at?->greaterThan(now()->subDay())) {
            return response()->json(['message' => 'La conversación sigue abierta; puedes responder con texto.'], 422);
        }

        $consent = DB::table('whatsapp_consents')
            ->where('phone_number_id', $conversation->phone_number_id)
            ->where('customer_phone', $conversation->customer_phone)->first();

        if ($consent && $consent->status !== 'opted_in') {
            return response()->json(['message' => 'El cliente no tiene un consentimiento activo para este número.'], 422);
        }

        if ($conversation->messages()->where('type', 'template')
            ->whereIn('status', ['submitting', 'unknown', 'accepted', 'sent', 'delivered', 'read'])
            ->where('occurred_at', '>=', now()->subDay())->exists()) {
            return response()->json(['message' => 'Ya se envió una plantilla a este cliente en las últimas 24 horas.'], 422);
        }

        $allowedNumbers = array_values(array_filter(array_map('trim', explode(',', (string) config('services.whatsapp.phone_number_ids')))));
        $apiKey = config('services.whatsapp.api_key');
        $apiUrl = rtrim((string) config('services.whatsapp.api_url'), '/');
        $isSandbox = str_contains($apiUrl, 'waba-sandbox.360dialog.io');
        $recipientType = config('services.whatsapp.recipient_type', 'phone');
        $configuredRecipient = (string) config('services.whatsapp.recipient');
        $recipient = $isSandbox ? $configuredRecipient : ltrim($conversation->customer_phone, '+');

        if (! $apiKey || ! preg_match('/^https:\/\//', $apiUrl)
            || ! in_array($conversation->phone_number_id, $allowedNumbers, true)
            || ! in_array($recipientType, ['phone', 'bsuid'], true)
            || ($isSandbox && $conversation->phone_number_id !== ($allowedNumbers[0] ?? null))
            || ($isSandbox && ($configuredRecipient === '' || ltrim($conversation->customer_phone, '+') !== ltrim($configuredRecipient, '+')))
            || (! $isSandbox && ($recipientType !== 'phone' || $recipient === ''))) {
            return response()->json(['message' => 'El número o destinatario no coincide con la configuración de 360dialog.'], 422);
        }

        $templateName = $isSandbox ? 'disclaimer' : (string) config('services.whatsapp.template_name');
        $templateLanguage = $isSandbox ? 'en' : (string) config('services.whatsapp.template_language');

        if ($templateName === '' || $templateLanguage === '') {
            return response()->json(['message' => 'Configura una plantilla aprobada y su idioma para este canal.'], 503);
        }

        if (! $consent) {
            DB::table('whatsapp_consents')->insertOrIgnore([
                'phone_number_id' => $conversation->phone_number_id,
                'customer_phone' => $conversation->customer_phone,
                'customer_id' => $conversation->customer_id,
                'status' => 'opted_in',
                'source' => $data['consent_source'],
                'opted_in_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $message = WhatsappMessage::create([
            'conversation_id' => $conversation->id,
            'direction' => 'outgoing',
            'type' => 'template',
            'body' => "Plantilla: {$templateName}",
            'status' => 'submitting',
            'sent_by_adviser_id' => $request->attributes->get('adviser')->id,
            'occurred_at' => now(),
        ]);

        $payload = [
            'messaging_product' => 'whatsapp',
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $templateLanguage],
            ],
        ];

        if ($isSandbox) {
            $payload['template']['components'] = [];
        }

        if ($recipientType === 'phone') {
            $payload['recipient_type'] = 'individual';
            $payload['to'] = $recipient;
        } else {
            $payload['recipient'] = $recipient;
        }

        try {
            $response = Http::withHeaders(['D360-API-KEY' => $apiKey])
                ->connectTimeout(3)
                ->timeout(10)
                ->post("{$apiUrl}/messages", $payload);
        } catch (ConnectionException) {
            $message->update(['status' => 'unknown']);

            return response()->json(['message' => 'No se pudo confirmar el envío de la plantilla. Revisa la conversación antes de reintentar.'], 503);
        }

        $providerId = $response->json('messages.0.id');

        if (! $response->successful() || ! is_string($providerId) || $providerId === '') {
            $message->update([
                'status' => 'failed',
                'error_code' => substr((string) $response->json('error.code', ''), 0, 100) ?: null,
                'error_details' => (string) $response->json('error.message', ''),
            ]);

            return response()->json(['message' => '360dialog rechazó la plantilla. Revisa el destinatario y la plantilla aprobada.'], 502);
        }

        $message->update(['provider_message_id' => $providerId, 'status' => 'accepted']);
        $conversation->touch();

        return response()->json(['data' => $message, 'conversation_id' => $conversation->id], 201);
    }

    private function assertOwnedNumber(Request $request, WhatsappConversation $conversation): void
    {
        $allowedNumbers = array_filter(array_map('trim', explode(',', (string) config('services.whatsapp.phone_number_ids'))));
        $includeDemo = app()->environment('local', 'testing');

        if (! WhatsappNumber::whereKey($conversation->phone_number_id)
            ->where('adviser_id', $request->attributes->get('adviser')->id)
            ->where(function ($query) use ($allowedNumbers, $includeDemo): void {
                $query->whereIn('phone_number_id', $allowedNumbers);
                if ($includeDemo) {
                    $query->orWhere('is_demo', true);
                }
            })->exists()) {
            abort(404);
        }
    }
}
