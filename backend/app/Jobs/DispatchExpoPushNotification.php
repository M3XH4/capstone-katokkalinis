<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DispatchExpoPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public array $pushTokens;
    public string $title;
    public string $message;
    public string $type;
    public array $data;

    public int $tries = 3;
    public int $backoff = 10;

    /**
     * Create a new job instance.
     */
    public function __construct(array $pushTokens, string $title, string $message, string $type, array $data = [])
    {
        $this->pushTokens = array_values(array_unique(array_filter($pushTokens)));
        $this->title = $title;
        $this->message = $message;
        $this->type = $type;
        $this->data = $data;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Filter out empty or local Expo Go fallback placeholder tokens that Expo's API cannot deliver
        $deliverableTokens = array_values(array_filter($this->pushTokens, function ($token) {
            if (!is_string($token) || trim($token) === '') {
                return false;
            }
            if (str_contains($token, '[local-')) {
                return false;
            }
            return str_starts_with($token, 'ExponentPushToken[')
                || str_starts_with($token, 'ExpoPushToken[');
        }));

        if (empty($deliverableTokens)) {
            return;
        }

        // Do not hit external Expo servers during automated PHPUnit runs
        if (app()->runningUnitTests()) {
            return;
        }

        $chunks = array_chunk($deliverableTokens, 100);

        foreach ($chunks as $chunk) {
            $payload = array_map(function ($token) {
                return [
                    'to' => $token,
                    'title' => $this->title,
                    'body' => $this->message,
                    'sound' => 'default',
                    'priority' => 'high',
                    'channelId' => 'katokkalinis-alerts',
                    'data' => array_merge($this->data, [
                        'type' => $this->type,
                        'sent_at' => now()->toIso8601String(),
                    ]),
                ];
            }, $chunk);

            try {
                $http = Http::timeout(8)
                    ->retry(2, 500)
                    ->withHeaders([
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ]);

                // On local Windows dev environments without a configured CA bundle, avoid cURL error 60
                if (app()->environment('local') && !ini_get('curl.cainfo') && !ini_get('openssl.cafile')) {
                    $http = $http->withOptions(['verify' => false]);
                }

                $response = $http->post('https://exp.host/--/api/v2/push/send', $payload);

                if ($response->successful()) {
                    $json = $response->json();
                    $tickets = $json['data'] ?? [];

                    foreach ($tickets as $idx => $ticket) {
                        if (($ticket['status'] ?? '') === 'error') {
                            $errCode = $ticket['details']['error'] ?? '';
                            $targetToken = $chunk[$idx] ?? null;

                            Log::warning("Expo Push error for token {$targetToken}: {$errCode}");

                            if ($errCode === 'DeviceNotRegistered' && $targetToken) {
                                try {
                                    DeviceToken::where('token', $targetToken)->delete();
                                } catch (\Throwable) {}
                            }
                        }
                    }
                } else {
                    Log::error('Expo Push service HTTP failure: ' . $response->status() . ' - ' . $response->body());
                }
            } catch (\Throwable $e) {
                Log::error('Failed to send Expo push batch: ' . $e->getMessage());
            }
        }
    }
}
