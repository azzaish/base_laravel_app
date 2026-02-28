<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FcmPushService
{
    private ?array $credentialsCache = null;

    public function sendToToken(string $deviceToken, string $title, string $body, array $data = []): array
    {
        $accessToken = $this->getAccessToken();
        $projectId = $this->getProjectId();
        $endpointTemplate = (string) config('services.fcm.endpoint', 'https://fcm.googleapis.com/v1/projects/%s/messages:send');
        $endpoint = sprintf($endpointTemplate, $projectId);

        $response = Http::withToken($accessToken)->post($endpoint, [
            'message' => [
                'token' => $deviceToken,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => $data,
                'android' => [
                    'priority' => 'high',
                ],
            ],
        ]);

        $json = $response->json() ?: [];
        $success = $response->successful() && isset($json['name']);

        return [
            'success' => $success,
            'response' => $json,
            'status' => $response->status(),
        ];
    }

    private function getProjectId(): string
    {
        $configuredProjectId = (string) config('services.fcm.project_id', '');
        if ($configuredProjectId !== '') {
            return $configuredProjectId;
        }

        $credentials = $this->loadCredentials();
        $projectId = (string) ($credentials['project_id'] ?? '');

        if ($projectId === '') {
            throw new RuntimeException('Firebase project ID is not configured.');
        }

        return $projectId;
    }

    private function getAccessToken(): string
    {
        $credentials = $this->loadCredentials();
        $cacheKey = 'fcm_access_token_'.md5((string) ($credentials['client_email'] ?? ''));

        return (string) Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentials) {
            $clientEmail = (string) ($credentials['client_email'] ?? '');
            $privateKey = (string) ($credentials['private_key'] ?? '');
            $tokenUri = (string) (config('services.fcm.token_uri') ?: ($credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token'));

            if ($clientEmail === '' || $privateKey === '') {
                throw new RuntimeException('Firebase service account credentials are invalid.');
            }

            $now = time();
            $payload = [
                'iss' => $clientEmail,
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ];

            $jwt = $this->createJwt($payload, $privateKey);

            $response = Http::asForm()->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            $json = $response->json() ?: [];
            $accessToken = (string) ($json['access_token'] ?? '');

            if ($accessToken === '') {
                throw new RuntimeException('Failed to get Firebase access token.');
            }

            return $accessToken;
        });
    }

    private function loadCredentials(): array
    {
        if ($this->credentialsCache !== null) {
            return $this->credentialsCache;
        }

        $path = (string) config('services.fcm.credentials', '');

        if ($path === '') {
            throw new RuntimeException('Firebase credentials path is not configured.');
        }

        $resolvedPath = str_starts_with($path, '/') ? $path : base_path($path);

        if (! is_file($resolvedPath)) {
            throw new RuntimeException('Firebase credentials file not found: '.$resolvedPath);
        }

        $json = json_decode((string) file_get_contents($resolvedPath), true);
        if (! is_array($json)) {
            throw new RuntimeException('Invalid Firebase credentials JSON file.');
        }

        $this->credentialsCache = $json;

        return $this->credentialsCache;
    }

    private function createJwt(array $payload, string $privateKey): string
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];

        $encodedHeader = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $encodedPayload = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $unsignedToken = $encodedHeader.'.'.$encodedPayload;

        $signature = '';
        $signed = openssl_sign($unsignedToken, $signature, $privateKey, OPENSSL_ALGO_SHA256);

        if (! $signed) {
            throw new RuntimeException('Failed to sign Firebase JWT.');
        }

        return $unsignedToken.'.'.$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
