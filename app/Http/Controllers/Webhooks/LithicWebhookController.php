<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\EventOutcome;
use App\Http\Controllers\Controller;
use App\Services\Lithic\LithicAdapter;
use App\Services\ReceiveProviderEvent;
use App\Services\WebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class LithicWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookSignature $signature, ReceiveProviderEvent $receive, LithicAdapter $adapter): JsonResponse
    {
        $payload = $request->getContent();
        $eventId = $request->header('webhook-id');
        // The secret is "whsec_" followed by the signing key in base64.
        $key = (string) base64_decode(Str::after((string) config('services.lithic.webhook_secret'), 'whsec_'), true);

        abort_unless($signature->isValid(
            $key,
            $eventId,
            $request->header('webhook-timestamp'),
            $request->header('webhook-signature'),
            $payload,
        ), 401);

        $body = json_decode($payload, true);
        abort_unless(is_array($body), 400);

        $eventType = $body['event_type'] ?? (isset($body['events']) ? 'card_transaction.updated' : 'unknown');
        $stored = $receive->handle($adapter, $eventId, $eventType, $payload);

        return response()->json(['outcome' => $stored->outcome], $stored->outcome === EventOutcome::Error ? 422 : 200);
    }
}
