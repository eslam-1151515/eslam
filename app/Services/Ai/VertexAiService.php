<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class VertexAiService
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';
    private const TOKEN_CACHE_KEY = 'vertex_ai_oauth_access_token';
    public const FATAL_ERROR_CACHE_KEY = 'vertex_ai_last_fatal_error';
    private const TOKEN_CACHE_TTL_SECONDS = 3000; // 50 minutes
    private const REQUEST_TIMEOUT_SECONDS = 35;

    /**
     * Call Vertex AI generateContent with automatic retry and multi-region fallback support.
     *
     * @param  array<int, array<string, mixed>>  $contents
     * @param  array<int, array<string, mixed>>  $functionDeclarations
     * @return array{
     *     success: bool,
     *     text: string,
     *     function_calls: array<int, array{name: string, args: array<string, mixed>}>,
     *     raw_parts: array<int, array<string, mixed>>,
     *     tokens_in: int|null,
     *     tokens_out: int|null,
     *     model_used: string,
     *     latency_ms: int,
     *     error: string|null
     * }
     */
    public function generateContent(
        string $systemInstruction,
        array $contents,
        array $functionDeclarations = [],
        ?float $temperature = 0.35,
        int $maxOutputTokens = 2048,
        ?int $thinkingBudget = null
    ): array {
        $primaryLocation = trim((string) config('services.vertex_ai.location', 'global')) ?: 'global';
        $primaryModel = trim((string) config('services.vertex_ai.model', 'gemini-2.5-flash')) ?: 'gemini-2.5-flash';
        $fallbackModel = trim((string) config('services.vertex_ai.fallback_model', 'gemini-2.5-flash'));

        $configuredFallbackLocations = config('services.vertex_ai.fallback_locations', ['us-central1', 'europe-west4']);
        if (!is_array($configuredFallbackLocations) || empty($configuredFallbackLocations)) {
            $configuredFallbackLocations = ['us-central1', 'europe-west4'];
        }
        $fallbackLocations = array_values(array_unique(array_filter(array_map(
            fn ($loc) => trim((string) $loc),
            $configuredFallbackLocations
        ), fn (string $loc) => $loc !== '' && $loc !== $primaryLocation)));

        $startedAt = microtime(true);
        $attemptErrors = [];
        $lastError = null;
        $isUnitTesting = app()->runningUnitTests();

        $runAttempt = function (string $location, string $model) use (
            $systemInstruction,
            $contents,
            $functionDeclarations,
            $temperature,
            $maxOutputTokens,
            $startedAt,
            $thinkingBudget
        ): array {
            $response = $this->callModel(
                model: $model,
                systemInstruction: $systemInstruction,
                contents: $contents,
                functionDeclarations: $functionDeclarations,
                temperature: $temperature ?? 0.35,
                maxOutputTokens: $maxOutputTokens,
                locationOverride: $location,
                thinkingBudget: $thinkingBudget
            );

            $response['latency_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            Cache::forget(self::FATAL_ERROR_CACHE_KEY);

            return $response;
        };

        $isFatal = false;
        $errorCode = 'api_error';

        // 1. Primary attempt + 1 automatic retry on transient errors
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                return $runAttempt($primaryLocation, $primaryModel);
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $attemptErrors[] = "{$primaryLocation}/{$primaryModel} (try {$attempt}): {$lastError}";
                Log::warning('[VertexAiService] Primary attempt failed.', [
                    'location' => $primaryLocation,
                    'model' => $primaryModel,
                    'attempt' => $attempt,
                    'error' => $lastError,
                ]);

                if ($this->isFatalBillingOrAuthError($lastError)) {
                    $isFatal = true;
                    $errorCode = str_contains(strtolower($lastError), 'billing') ? 'billing_disabled' : 'permission_denied';
                    Cache::put(self::FATAL_ERROR_CACHE_KEY, [
                        'code' => $errorCode,
                        'message' => mb_substr($lastError, 0, 300),
                        'occurred_at' => now()->format('Y-m-d H:i:s'),
                    ], 900);
                    break;
                }

                if ($attempt === 1 && !$this->isNotFoundError($lastError) && $this->isRetryableError($lastError)) {
                    if (!$isUnitTesting) {
                        usleep(500_000);
                    }
                    continue;
                }
                break;
            }
        }

        // 2. Multi-region fallback with the primary model (skip immediately on fatal billing/auth error)
        if (!$isFatal) {
            foreach ($fallbackLocations as $fallbackLocation) {
                if (!$isUnitTesting && ($lastError === null || !$this->isNotFoundError($lastError))) {
                    usleep(400_000);
                }
                try {
                    return $runAttempt($fallbackLocation, $primaryModel);
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                    $attemptErrors[] = "{$fallbackLocation}/{$primaryModel}: {$lastError}";
                    Log::warning('[VertexAiService] Fallback region failed.', [
                        'location' => $fallbackLocation,
                        'model' => $primaryModel,
                        'error' => $lastError,
                    ]);
                }
            }
        }

        // 3. Fallback model on primary location (only if distinct from primary model and not fatal)
        if (!$isFatal && $fallbackModel !== '' && $fallbackModel !== $primaryModel) {
            if (!$isUnitTesting && ($lastError === null || !$this->isNotFoundError($lastError))) {
                usleep(400_000);
            }
            try {
                return $runAttempt($primaryLocation, $fallbackModel);
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $attemptErrors[] = "{$primaryLocation}/{$fallbackModel}: {$lastError}";
                Log::warning('[VertexAiService] Fallback model failed.', [
                    'location' => $primaryLocation,
                    'model' => $fallbackModel,
                    'error' => $lastError,
                ]);
            }
        }

        Log::error('[VertexAiService] All attempts failed.', [
            'error' => $lastError,
            'error_code' => $errorCode,
            'fatal' => $isFatal,
            'errors' => $attemptErrors,
            'primary_location' => $primaryLocation,
            'primary_model' => $primaryModel,
            'fallback_locations' => $fallbackLocations,
            'fallback_model' => $fallbackModel,
        ]);

        return [
            'success' => false,
            'text' => '',
            'function_calls' => [],
            'raw_parts' => [],
            'tokens_in' => null,
            'tokens_out' => null,
            'model_used' => $primaryModel,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'error' => $lastError ?? 'Unknown Vertex AI error',
            'fatal' => $isFatal,
            'error_code' => $errorCode,
        ];
    }

    private function isFatalBillingOrAuthError(string $message): bool
    {
        $lower = strtolower($message);
        foreach (['http 403', 'permission_denied', 'billing to be enabled', 'billing_disabled', 'api_key_invalid'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isNotFoundError(string $message): bool
    {
        return str_contains($message, 'HTTP 404') || str_contains($message, 'NOT_FOUND');
    }

    private function isRetryableError(string $message): bool
    {
        $lower = strtolower($message);
        foreach (['429', '500', '502', '503', '504', 'timeout', 'timed out', 'curl error', 'empty candidates', 'connection', 'reset'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Transcribe a voice note audio binary into accurate plain text using Gemini Flash.
     *
     * @return array{
     *     success: bool,
     *     text: string,
     *     latency_ms: int,
     *     error: string|null
     * }
     */
    public function transcribeAudio(string $audioBytes, string $mimeType): array
    {
        $cleanMime = strtolower(trim(explode(';', $mimeType)[0] ?? 'audio/webm'));
        if ($cleanMime === '' || !str_starts_with($cleanMime, 'audio/')) {
            $cleanMime = 'audio/webm';
        }
        if ($cleanMime === 'audio/x-m4a' || $cleanMime === 'audio/m4a') {
            $cleanMime = 'audio/mp4';
        }

        $systemInstruction = 'أنت مفرّغ صوتي دقيق. فرّغ الرسالة الصوتية دي لنص دقيق بنفس اللغة واللهجة (عامية مصرية أو عربي أو إنجليزي) بدون أي إضافات أو شرح أو علامات اقتباس. لو الصوت فاضي أو غير مفهوم تماماً رجّع نص فارغ.';

        $contents = [
            [
                'role' => 'user',
                'parts' => [
                    [
                        'inlineData' => [
                            'mimeType' => $cleanMime,
                            'data' => base64_encode($audioBytes),
                        ],
                    ],
                    [
                        'text' => 'فرّغ الرسالة الصوتية دي بدقة.',
                    ],
                ],
            ],
        ];

        $result = $this->generateContent(
            systemInstruction: $systemInstruction,
            contents: $contents,
            functionDeclarations: [],
            temperature: 0.1,
            maxOutputTokens: 1024
        );

        return [
            'success' => (bool) ($result['success'] ?? false),
            'text' => trim((string) ($result['text'] ?? '')),
            'latency_ms' => (int) ($result['latency_ms'] ?? 0),
            'error' => $result['error'] ?? null,
        ];
    }

    /**
     * Execute a single generateContent request against a specific Vertex AI model.
     *
     * @param  array<int, array<string, mixed>>  $contents
     * @param  array<int, array<string, mixed>>  $functionDeclarations
     * @return array<string, mixed>
     */
    private function callModel(
        string $model,
        string $systemInstruction,
        array $contents,
        array $functionDeclarations,
        float $temperature,
        int $maxOutputTokens,
        ?string $locationOverride = null,
        ?int $thinkingBudget = null
    ): array {
        $accessToken = $this->getAccessToken();
        $projectId = trim((string) config('services.vertex_ai.project_id', ''));
        if ($projectId === '') {
            $credentials = $this->loadCredentials();
            $projectId = trim((string) ($credentials['project_id'] ?? ''));
        }
        $location = $locationOverride ?: (string) config('services.vertex_ai.location', 'global');

        $host = $location === 'global'
            ? 'aiplatform.googleapis.com'
            : "{$location}-aiplatform.googleapis.com";

        $url = "https://{$host}/v1/projects/{$projectId}/locations/{$location}/publishers/google/models/{$model}:generateContent";

        $generationConfig = [
            'temperature' => $temperature,
            'maxOutputTokens' => $maxOutputTokens,
        ];

        if (str_starts_with($model, 'gemini-2.5-')) {
            if ($thinkingBudget !== null) {
                $budget = max(0, $thinkingBudget);
            } else {
                $budget = !empty($functionDeclarations)
                    ? (int) config('services.vertex_ai.thinking_budget', 512)
                    : 0;
            }
            $generationConfig['thinkingConfig'] = [
                'thinkingBudget' => max(0, $budget),
            ];
        }

        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $systemInstruction],
                ],
            ],
            'contents' => $this->normalizeContentsForVertex($contents),
            'generationConfig' => $generationConfig,
        ];

        if (!empty($functionDeclarations)) {
            $payload['tools'] = [
                [
                    'functionDeclarations' => $functionDeclarations,
                ],
            ];
        }

        $httpResponse = Http::timeout(self::REQUEST_TIMEOUT_SECONDS)
            ->withToken($accessToken)
            ->acceptJson()
            ->post($url, $payload);

        if ($httpResponse->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);
            $accessToken = $this->getAccessToken();
            $httpResponse = Http::timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->withToken($accessToken)
                ->acceptJson()
                ->post($url, $payload);
        }

        if (!$httpResponse->successful()) {
            throw new RuntimeException(
                "Vertex AI HTTP {$httpResponse->status()}: " . mb_substr($httpResponse->body(), 0, 500)
            );
        }

        $data = $httpResponse->json();
        if (!is_array($data) || empty($data['candidates'][0]['content']['parts'])) {
            throw new RuntimeException('Vertex AI returned empty candidates.');
        }

        $parts = $data['candidates'][0]['content']['parts'];
        $textParts = [];
        $functionCalls = [];

        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            if (isset($part['text']) && is_string($part['text']) && empty($part['thought'])) {
                $textParts[] = $part['text'];
            }
            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $functionCalls[] = [
                    'name' => (string) ($part['functionCall']['name'] ?? ''),
                    'args' => is_array($part['functionCall']['args'] ?? null) ? $part['functionCall']['args'] : [],
                ];
            }
        }

        $usage = $data['usageMetadata'] ?? [];

        $normalizedParts = array_values(array_map(
            fn ($part) => is_array($part) ? $this->normalizePartForVertex($part) : $part,
            $parts
        ));

        return [
            'success' => true,
            'text' => trim(implode("\n", $textParts)),
            'function_calls' => $functionCalls,
            'raw_parts' => $normalizedParts,
            'tokens_in' => isset($usage['promptTokenCount']) ? (int) $usage['promptTokenCount'] : null,
            'tokens_out' => isset($usage['candidatesTokenCount']) ? (int) $usage['candidatesTokenCount'] : null,
            'model_used' => $model,
            'latency_ms' => 0,
            'error' => null,
        ];
    }

    /**
     * Normalize all contents turns before sending to Vertex AI.
     *
     * @param  array<int, array<string, mixed>>  $contents
     * @return array<int, array<string, mixed>>
     */
    private function normalizeContentsForVertex(array $contents): array
    {
        return array_map(function ($turn) {
            if (!is_array($turn) || !isset($turn['parts']) || !is_array($turn['parts'])) {
                return $turn;
            }
            $turn['parts'] = array_values(array_map(
                fn ($part) => is_array($part) ? $this->normalizePartForVertex($part) : $part,
                $turn['parts']
            ));
            return $turn;
        }, $contents);
    }

    /**
     * Ensure empty functionCall.args / functionResponse.response serialize as JSON objects {}.
     *
     * @param  array<string, mixed>  $part
     * @return array<string, mixed>
     */
    private function normalizePartForVertex(array $part): array
    {
        if (isset($part['functionCall']) && is_array($part['functionCall'])) {
            $args = $part['functionCall']['args'] ?? null;
            if (empty($args) || (is_array($args) && array_is_list($args))) {
                $part['functionCall']['args'] = (object) [];
            }
        }

        if (isset($part['functionResponse']) && is_array($part['functionResponse'])) {
            $resp = $part['functionResponse']['response'] ?? null;
            if (empty($resp) || (is_array($resp) && array_is_list($resp))) {
                $part['functionResponse']['response'] = (object) [];
            }
        }

        return $part;
    }

    /**
     * Get cached OAuth2 access token or mint a fresh one via RS256 JWT assertion.
     */
    public function getAccessToken(): string
    {
        return Cache::remember(self::TOKEN_CACHE_KEY, self::TOKEN_CACHE_TTL_SECONDS, function (): string {
            $credentials = $this->loadCredentials();
            $jwt = $this->createSignedJwt($credentials);

            $response = Http::timeout(15)
                ->asForm()
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if (!$response->successful()) {
                throw new RuntimeException(
                    "Google OAuth2 token error ({$response->status()}): " . mb_substr($response->body(), 0, 300)
                );
            }

            $token = $response->json('access_token');
            if (!is_string($token) || $token === '') {
                throw new RuntimeException('Google OAuth2 response missing access_token.');
            }

            return $token;
        });
    }

    /**
     * Load and validate the Service Account JSON file.
     *
     * @return array<string, mixed>
     */
    private function loadCredentials(): array
    {
        $configuredPath = (string) config('services.vertex_ai.credentials_path', 'storage/app/private/google-vertex.json');
        $fullPath = str_starts_with($configuredPath, DIRECTORY_SEPARATOR) || preg_match('/^[A-Za-z]:[\\\\\/]/', $configuredPath)
            ? $configuredPath
            : base_path($configuredPath);

        if (!is_file($fullPath)) {
            throw new RuntimeException("Vertex AI credentials file not found at: {$fullPath}");
        }

        $json = json_decode((string) file_get_contents($fullPath), true);
        if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
            throw new RuntimeException('Invalid Vertex AI service account JSON.');
        }

        return $json;
    }

    /**
     * Create an RS256 signed JWT for Google OAuth2 service account exchange.
     *
     * @param  array<string, mixed>  $credentials
     */
    private function createSignedJwt(array $credentials): string
    {
        $now = time();

        $header = $this->base64UrlEncode((string) json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ]));

        $claims = $this->base64UrlEncode((string) json_encode([
            'iss' => $credentials['client_email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $signingInput = "{$header}.{$claims}";
        $signature = '';
        $signed = openssl_sign($signingInput, $signature, (string) $credentials['private_key'], OPENSSL_ALGO_SHA256);

        if (!$signed) {
            throw new RuntimeException('Failed to sign Vertex AI JWT with OpenSSL.');
        }

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
