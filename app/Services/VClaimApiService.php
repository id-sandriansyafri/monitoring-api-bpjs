<?php

namespace App\Services;

use App\Models\VClaimEndpoint;
use App\Models\ApiLog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class VClaimApiService
{
    protected Client $client;
    protected string $baseUrl;
    protected string $consId;
    protected string $secretKey;
    protected string $userKey;

    public function __construct()
    {
        $this->baseUrl = config('vclaim.base_url', 'https://apijkn-dev.bpjs-kesehatan.go.id/vclaim-rest-dev');
        $this->consId = config('vclaim.cons_id');
        $this->secretKey = config('vclaim.secret_key');
        $this->userKey = config('vclaim.user_key');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'timeout' => config('vclaim.timeout', 30),
            'verify' => config('vclaim.verify_ssl', true),
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ]
        ]);
    }

    /**
     * Test endpoint health
     */
    public function testEndpoint(VClaimEndpoint $endpoint, array $payload = []): array
    {
        $startTime = microtime(true);
        $logData = [
            'endpoint_id' => $endpoint->id,
            'request_headers' => null,
            'request_payload' => $payload,
            'response_headers' => null,
            'response_body' => null,
            'response_time' => 0,
            'status_code' => 0,
            'bpjs_status_code' => null,
            'error_message' => null,
            'is_success' => false,
            'user_agent' => 'BPJS-VClaim-Monitor/1.0',
            'ip_address' => request()->ip(),
        ];

        try {
            // Generate timestamp and signature
            $timestamp = now()->format('dmYHis');
            $signature = $this->generateSignature($timestamp);

            // Prepare headers
            $headers = [
                'X-cons-id' => $this->consId,
                'X-timestamp' => $timestamp,
                'X-signature' => $signature,
                'user_key' => $this->userKey,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ];

            // Add custom headers from endpoint config
            if ($endpoint->headers) {
                $headers = array_merge($headers, $endpoint->headers);
            }

            $logData['request_headers'] = $headers;

            // Prepare request data
            $requestData = [];
            if (in_array($endpoint->method, ['POST', 'PUT', 'PATCH']) && !empty($payload)) {
                $requestData['json'] = $payload;
            }

            $requestData['headers'] = $headers;
            $requestData['timeout'] = $endpoint->timeout;

            // Make request with retry logic
            $response = $this->makeRequestWithRetry($endpoint, $requestData);

            // Calculate response time
            $responseTime = round((microtime(true) - $startTime) * 1000);
            
            // Parse response
            $responseBody = json_decode($response->getBody()->getContents(), true);
            $statusCode = $response->getStatusCode();

            // Extract BPJS status code
            $bpjsStatusCode = $this->extractBpjsStatusCode($responseBody);

            // Determine success
            $isSuccess = $statusCode >= 200 && $statusCode < 300 && 
                        in_array($bpjsStatusCode, ['200', '201', null]);

            // Update log data
            $logData = array_merge($logData, [
                'response_headers' => $response->getHeaders(),
                'response_body' => $responseBody,
                'response_time' => $responseTime,
                'status_code' => $statusCode,
                'bpjs_status_code' => $bpjsStatusCode,
                'is_success' => $isSuccess,
            ]);

            // Log the request
            $this->logApiRequest($logData);

            return [
                'success' => $isSuccess,
                'status_code' => $statusCode,
                'bpjs_status_code' => $bpjsStatusCode,
                'response_time' => $responseTime,
                'response_body' => $responseBody,
                'error' => null,
            ];

        } catch (ConnectException $e) {
            $responseTime = round((microtime(true) - $startTime) * 1000);
            
            $logData = array_merge($logData, [
                'response_time' => $responseTime,
                'status_code' => 0,
                'error_message' => 'Connection failed: ' . $e->getMessage(),
                'is_success' => false,
            ]);

            $this->logApiRequest($logData);

            return [
                'success' => false,
                'status_code' => 0,
                'bpjs_status_code' => null,
                'response_time' => $responseTime,
                'response_body' => null,
                'error' => 'Connection failed: ' . $e->getMessage(),
            ];

        } catch (RequestException $e) {
            $responseTime = round((microtime(true) - $startTime) * 1000);
            $statusCode = $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
            $responseBody = null;

            if ($e->getResponse()) {
                $responseBody = json_decode($e->getResponse()->getBody()->getContents(), true);
            }

            $bpjsStatusCode = $this->extractBpjsStatusCode($responseBody);

            $logData = array_merge($logData, [
                'response_time' => $responseTime,
                'status_code' => $statusCode,
                'bpjs_status_code' => $bpjsStatusCode,
                'response_body' => $responseBody,
                'error_message' => $e->getMessage(),
                'is_success' => false,
            ]);

            $this->logApiRequest($logData);

            return [
                'success' => false,
                'status_code' => $statusCode,
                'bpjs_status_code' => $bpjsStatusCode,
                'response_time' => $responseTime,
                'response_body' => $responseBody,
                'error' => $e->getMessage(),
            ];

        } catch (\Exception $e) {
            $responseTime = round((microtime(true) - $startTime) * 1000);

            $logData = array_merge($logData, [
                'response_time' => $responseTime,
                'error_message' => 'Unexpected error: ' . $e->getMessage(),
                'is_success' => false,
            ]);

            $this->logApiRequest($logData);

            Log::error('VClaim API unexpected error', [
                'endpoint' => $endpoint->name,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'status_code' => 0,
                'bpjs_status_code' => null,
                'response_time' => $responseTime,
                'response_body' => null,
                'error' => 'Unexpected error: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Make request with retry logic
     */
    protected function makeRequestWithRetry(VClaimEndpoint $endpoint, array $requestData)
    {
        $attempts = 0;
        $maxAttempts = $endpoint->retry_attempts;

        while ($attempts < $maxAttempts) {
            try {
                return $this->client->request($endpoint->method, $endpoint->path, $requestData);
            } catch (ConnectException $e) {
                $attempts++;
                
                if ($attempts >= $maxAttempts) {
                    throw $e;
                }

                // Exponential backoff: 1s, 2s, 4s
                sleep(pow(2, $attempts - 1));
            }
        }
    }

    /**
     * Generate BPJS signature
     */
    protected function generateSignature(string $timestamp): string
    {
        $data = $this->consId . '&' . $timestamp;
        $signature = hash_hmac('sha256', $data, $this->secretKey, true);
        return base64_encode($signature);
    }

    /**
     * Extract BPJS specific status code from response
     */
    protected function extractBpjsStatusCode(?array $responseBody): ?string
    {
        if (!$responseBody) {
            return null;
        }

        // Common BPJS response patterns
        if (isset($responseBody['metaData']['code'])) {
            return (string) $responseBody['metaData']['code'];
        }

        if (isset($responseBody['response']['code'])) {
            return (string) $responseBody['response']['code'];
        }

        if (isset($responseBody['code'])) {
            return (string) $responseBody['code'];
        }

        if (isset($responseBody['status'])) {
            return (string) $responseBody['status'];
        }

        return null;
    }

    /**
     * Log API request to database
     */
    protected function logApiRequest(array $logData): void
    {
        try {
            ApiLog::create($logData);
        } catch (\Exception $e) {
            Log::error('Failed to log API request', [
                'error' => $e->getMessage(),
                'endpoint_id' => $logData['endpoint_id'] ?? null,
            ]);
        }
    }

    /**
     * Test all active endpoints
     */
    public function testAllEndpoints(): array
    {
        $results = [];
        $endpoints = VClaimEndpoint::active()->get();

        foreach ($endpoints as $endpoint) {
            $payload = $this->getTestPayload($endpoint);
            $result = $this->testEndpoint($endpoint, $payload);
            
            $results[$endpoint->name] = [
                'endpoint' => $endpoint,
                'result' => $result,
            ];
        }

        return $results;
    }

    /**
     * Get test payload for endpoint
     */
    protected function getTestPayload(VClaimEndpoint $endpoint): array
    {
        // Use sample payload from endpoint config
        if ($endpoint->sample_payload) {
            return $endpoint->sample_payload;
        }

        // Default test payloads for common endpoints
        return match ($endpoint->name) {
            'Rujukan Insert' => [
                'request' => [
                    'noKartu' => '0001112223334',
                    'tglSep' => now()->format('d-m-Y'),
                    'ppkRujukan' => '12345',
                    'jnsPelayanan' => '2',
                    'catatan' => 'Test monitoring',
                    'diagAwal' => 'Z71.1',
                ]
            ],
            'SEP Get' => [],  // GET endpoint, no payload needed
            default => [],
        };
    }

    /**
     * Get VClaim service status
     */
    public function getServiceStatus(): array
    {
        $recentLogs = ApiLog::with('endpoint')
            ->where('created_at', '>=', now()->subHours(1))
            ->get();

        $totalRequests = $recentLogs->count();
        $successfulRequests = $recentLogs->where('is_success', true)->count();
        $averageResponseTime = $recentLogs->avg('response_time') ?? 0;

        $successRate = $totalRequests > 0 ? ($successfulRequests / $totalRequests) * 100 : 0;

        // Determine overall status
        $status = 'healthy';
        if ($successRate < 50) {
            $status = 'critical';
        } elseif ($successRate < 80) {
            $status = 'degraded';
        } elseif ($averageResponseTime > 10000) {
            $status = 'slow';
        }

        return [
            'status' => $status,
            'success_rate' => round($successRate, 2),
            'average_response_time' => round($averageResponseTime, 2),
            'total_requests' => $totalRequests,
            'successful_requests' => $successfulRequests,
            'failed_requests' => $totalRequests - $successfulRequests,
            'last_check' => now()->toISOString(),
        ];
    }

    /**
     * Clean sensitive data from logs
     */
    public function cleanSensitiveData(array $data): array
    {
        $sensitiveKeys = ['password', 'secret', 'key', 'token', 'signature'];
        
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->cleanSensitiveData($value);
            } elseif (is_string($key) && 
                     (in_array(strtolower($key), $sensitiveKeys) || 
                      str_contains(strtolower($key), 'pass') ||
                      str_contains(strtolower($key), 'secret'))) {
                $data[$key] = '***REDACTED***';
            }
        }
        
        return $data;
    }

    /**
     * Validate VClaim configuration
     */
    public function validateConfiguration(): array
    {
        $errors = [];

        if (empty($this->consId)) {
            $errors[] = 'VClaim Consumer ID not configured';
        }

        if (empty($this->secretKey)) {
            $errors[] = 'VClaim Secret Key not configured';
        }

        if (empty($this->userKey)) {
            $errors[] = 'VClaim User Key not configured';
        }

        if (empty($this->baseUrl)) {
            $errors[] = 'VClaim Base URL not configured';
        }

        return [
            'is_valid' => empty($errors),
            'errors' => $errors,
        ];
    }
}