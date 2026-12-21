<?php

// app/Http/Controllers/AfterCallWebhookController.php
// Route (routes/api.php):
//   Route::post('/ic/after-call/{token}', AfterCallWebhookController::class);
// Exclude the route from CSRF protection if you register it in routes/web.php.
// config/services.php: 'intelligence_cloud' => ['webhook_token' => env('IC_WEBHOOK_TOKEN'),
//                                                'webhook_secret' => env('IC_WEBHOOK_SECRET')],
// Set IC_WEBHOOK_SECRET (the webhook's whsec_ signing secret) once your test send arrives signed; from then
// on every request is checked with Webhooks::verify.
// Answer within 2 seconds; keep the token out of access logs.
//
// In order: parse -> if seen, answer 2xx -> upsert by the call id -> remember -> answer 2xx. A storage
// failure answers 5xx and is not remembered, so the sender's retry is processed. A later delivery for the
// same call can carry newer data: it replaces the stored row and re-opens it.

namespace App\Http\Controllers;

use App\Jobs\ProcessAfterCallEvent;
use App\Models\IcCall;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use IntelligenceCloud\Exception\PayloadTooLargeError;
use IntelligenceCloud\Exception\WebhookPayloadError;
use IntelligenceCloud\Exception\WebhookSignatureError;
use IntelligenceCloud\Webhook\AfterCallEvent;
use IntelligenceCloud\Webhook\DedupStore;
use IntelligenceCloud\Webhook\Deduplicator;
use IntelligenceCloud\Webhook\Webhooks;

/** Delivery keys in Laravel's cache (a cache store all workers share, so every worker sees them). */
class CacheDedupStore implements DedupStore
{
    public function has(string $key): bool
    {
        return Cache::has('ic:delivery:' . hash('sha256', $key));
    }

    public function add(string $key): void
    {
        Cache::put('ic:delivery:' . hash('sha256', $key), 1, now()->addDays(2));
    }
}

class AfterCallWebhookController
{
    public function __invoke(Request $request, string $token): Response
    {
        // The token comes from the environment (IC_WEBHOOK_TOKEN, at least 32 characters).
        $expected = (string) config('services.intelligence_cloud.webhook_token');
        if (strlen($expected) < 32) {
            abort(500, 'IC_WEBHOOK_TOKEN must be at least 32 characters.');
        }
        // Compare the path token in constant time.
        if (!hash_equals($expected, $token)) {
            return response('', 404);
        }

        $secret = (string) config('services.intelligence_cloud.webhook_secret');
        try {
            if ($secret !== '') {
                // The raw body, before any JSON decoding; headers->all() is name => list of values.
                Webhooks::verify($request->getContent(), $request->headers->all(), $secret);
            }
            $event = Webhooks::parseAfterCallEvent($request->getContent());
        } catch (WebhookSignatureError $e) {
            logger()->warning('After Call webhook refused', ['reason' => $e->reason]);
            return response('', 401);
        } catch (PayloadTooLargeError) {
            return response('', 413);
        } catch (WebhookPayloadError) {
            return response('', 400);
        }
        if (!$event instanceof AfterCallEvent || $event->isTest) {
            return response('', 204); // an event type this receiver does not handle, or the test send
        }

        $dedup = new Deduplicator(new CacheDedupStore());
        if ($dedup->seen($event)) {
            return response('', 204); // an exact re-delivery we already stored
        }
        try {
            // The durable write, keyed on the call id: newer data replaces the row and re-opens it.
            IcCall::updateOrCreate(['call_id' => Deduplicator::upsertKey($event)], ['done' => false, 'received_at' => now()]);
        } catch (\Throwable) {
            return response('', 503); // not remembered: the sender's retry is processed
        }
        $dedup->remember($event); // only after the write succeeded

        // Queue the call id only: the job reads the call with getCall($callId), so no names, numbers or
        // summaries sit in the queue or in failed jobs.
        ProcessAfterCallEvent::dispatch($event->callId);

        return response('', 204);
    }
}
