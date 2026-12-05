<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\EventOutcome;
use App\Http\Controllers\Controller;
use App\Services\Increase\IncreaseAdapter;
use App\Services\ReceiveProviderEvent;
use App\Services\WebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncreaseWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookSignature $signature, ReceiveProviderEvent $receive, IncreaseAdapter $adapter): JsonResponse
    {
        $payload = $request->getContent();

        abort_unless($signature->isValid(
            (string) config('services.increase.webhook_secret'),
            $request->header('webhook-id'),
            $request->header('webhook-timestamp'),
            $request->header('webhook-signature'),
            $payload,
        ), 401);

        $event = json_decode($payload, true);
        abort_unless(is_string($event['id'] ?? null) && is_string($event['category'] ?? null), 400);

        $stored = $receive->handle($adapter, $event['id'], $event['category'], $payload);

        // A non-2xx answer asks the provider to send it again, which can fix an early arrival.
        return response()->json(['outcome' => $stored->outcome], $stored->outcome === EventOutcome::Error ? 422 : 200);
    }
}
