<?php

namespace App\Services;

use App\Models\VClaimEndpoint;
use App\Models\ApiLog;
use App\Models\AlertRule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;
use Carbon\Carbon;

class HealthCheckService
{
   protected VClaimApiService $vclaimService;
   protected AlertService $alertService;
   protected MetricsService $metricsService;

   public function __construct(
      VClaimApiService $vclaimService,
      AlertService $alertService,
      MetricsService $metricsService
   ) {
      $this->vclaimService = $vclaimService;
      $this->alertService = $alertService;
      $this->metricsService = $metricsService;
   }

   /**
    * Run health checks for all active endpoints
    */
   public function runHealthChecks(): array
   {
      $results = [
         'checked_endpoints' => 0,
         'healthy_endpoints' => 0,
         'unhealthy_endpoints' => 0,
         'skipped_endpoints' => 0,
         'triggered_alerts' => 0,
         'total_response_time' => 0,
         'average_response_time' => 0,
         'overall_health' => 'unknown',
         'endpoints' => [],
         'errors' => [],
      ];

      try {
         Log::info('Starting health check run');

         // Get all active endpoints
         $activeEndpoints = VClaimEndpoint::active()->get();

         if ($activeEndpoints->isEmpty()) {
            Log::warning('No active endpoints found for health checking');
            return $results;
         }

         $results['checked_endpoints'] = $activeEndpoints->count();

         // Check each endpoint
         foreach ($activeEndpoints as $endpoint) {
            try {
               $checkResult = $this->checkEndpointHealth($endpoint);
               $results['endpoints'][] = $checkResult;

               if ($checkResult['is_healthy']) {
                  $results['healthy_endpoints']++;
               } else {
                  $results['unhealthy_endpoints']++;
               }

               $results['total_response_time'] += $checkResult['response_time'];

            } catch (\Exception $e) {
               $results['skipped_endpoints']++;
               $results['errors'][] = "Endpoint {$endpoint->name}: " . $e->getMessage();

               Log::error('Error checking endpoint health', [
                  'endpoint_id' => $endpoint->id,
                  'endpoint_name' => $endpoint->name,
                  'error' => $e->getMessage(),
               ]);
            }
         }

         // Calculate averages and overall health
         $checkedCount = $results['healthy_endpoints'] + $results['unhealthy_endpoints'];
         if ($checkedCount > 0) {
            $results['average_response_time'] = round($results['total_response_time'] / $checkedCount, 2);
            $healthyPercentage = ($results['healthy_endpoints'] / $checkedCount) * 100;
            $results['overall_health'] = $this->determineOverallHealth($healthyPercentage, $results['average_response_time']);
         }

         // Process alert rules after health checks
         $alertResults = $this->alertService->processAlerts();
         $results['triggered_alerts'] = $alertResults['triggered_alerts'];

         Log::info('Health check run completed', [
            'checked' => $results['checked_endpoints'],
            'healthy' => $results['healthy_endpoints'],
            'unhealthy' => $results['unhealthy_endpoints'],
            'overall_health' => $results['overall_health'],
         ]);

      } catch (\Exception $e) {
         $results['errors'][] = 'General health check error: ' . $e->getMessage();
         Log::error('Error in health check run', ['error' => $e->getMessage()]);
      }

      return $results;
   }

   /**
    * Check health of a specific endpoint
    */
   public function checkEndpointHealth(VClaimEndpoint $endpoint): array
   {
      $startTime = microtime(true);

      try {
         Log::debug("Checking health for endpoint: {$endpoint->name}");

         // Get test payload for this endpoint
         $payload = $this->getHealthCheckPayload($endpoint);

         // Test the endpoint
         $testResult = $this->vclaimService->testEndpoint($endpoint, $payload);

         // Calculate response time
         $responseTime = $testResult['response_time'];

         // Determine health status
         $isHealthy = $this->determineEndpointHealth($testResult, $endpoint);

         // Get recent health trend
         $healthTrend = $this->getHealthTrend($endpoint);

         // Check for health status changes
         $statusChange = $this->detectHealthStatusChange($endpoint, $isHealthy);

         $result = [
            'endpoint_id' => $endpoint->id,
            'endpoint_name' => $endpoint->name,
            'endpoint_path' => $endpoint->path,
            'endpoint_method' => $endpoint->method,
            'is_healthy' => $isHealthy,
            'response_time' => $responseTime,
            'status_code' => $testResult['status_code'],
            'bpjs_status_code' => $testResult['bpjs_status_code'],
            'error_message' => $testResult['error'],
            'health_trend' => $healthTrend,
            'status_change' => $statusChange,
            'checked_at' => now()->toISOString(),
         ];

         // Log health status change if any
         if ($statusChange['changed']) {
            Log::info('Endpoint health status changed', [
               'endpoint' => $endpoint->name,
               'from' => $statusChange['from'],
               'to' => $statusChange['to'],
               'response_time' => $responseTime,
            ]);
         }

         return $result;

      } catch (\Exception $e) {
         Log::error('Error checking endpoint health', [
            'endpoint_id' => $endpoint->id,
            'error' => $e->getMessage(),
         ]);

         return [
            'endpoint_id' => $endpoint->id,
            'endpoint_name' => $endpoint->name,
            'endpoint_path' => $endpoint->path,
            'endpoint_method' => $endpoint->method,
            'is_healthy' => false,
            'response_time' => round((microtime(true) - $startTime) * 1000, 2),
            'status_code' => 0,
            'bpjs_status_code' => null,
            'error_message' => $e->getMessage(),
            'health_trend' => 'unknown',
            'status_change' => ['changed' => false],
            'checked_at' => now()->toISOString(),
         ];
      }
   }

   /**
    * Get health check payload for endpoint
    */
   protected function getHealthCheckPayload(VClaimEndpoint $endpoint): array
   {
      // Use configured sample payload if available
      if ($endpoint->sample_payload && !empty($endpoint->sample_payload)) {
         return $endpoint->sample_payload;
      }

      // Default health check payloads based on endpoint type
      return match ($endpoint->name) {
         'Rujukan Insert' => [
            'request' => [
               'noKartu' => '0000000000000', // Test card number
               'tglSep' => now()->format('d-m-Y'),
               'ppkRujukan' => '12345',
               'jnsPelayanan' => '2',
               'catatan' => 'Health check test',
               'diagAwal' => 'Z71.1',
            ]
         ],
         'SEP Insert' => [
            'request' => [
               'noKartu' => '0000000000000',
               'tglSep' => now()->format('d-m-Y'),
               'ppkPelayanan' => '12345',
               'jnsPelayanan' => '2',
               'klsRawat' => '3',
               'noMR' => 'TEST001',
               'rujukan' => [
                  'asalRujukan' => '1',
                  'tglRujukan' => now()->format('d-m-Y'),
                  'noRujukan' => 'TEST001',
                  'ppkRujukan' => '12345'
               ]
            ]
         ],
         'SEP Get' => [], // GET request, no payload
         'Rujukan Get' => [], // GET request, no payload
         'Klaim Get' => [], // GET request, no payload
         default => [],
      };
   }

   /**
    * Determine if endpoint is healthy based on test result
    */
   protected function determineEndpointHealth(array $testResult, VClaimEndpoint $endpoint): bool
   {
      // Check basic success
      if (!$testResult['success']) {
         return false;
      }

      // Check HTTP status code
      if ($testResult['status_code'] < 200 || $testResult['status_code'] >= 300) {
         return false;
      }

      // Check response time threshold
      $responseTimeThreshold = config('vclaim.health_check.response_time_threshold', 10000); // 10 seconds
      if ($testResult['response_time'] > $responseTimeThreshold) {
         return false;
      }

      // Check BPJS-specific status codes
      $bpjsCode = $testResult['bpjs_status_code'];
      if ($bpjsCode && !in_array($bpjsCode, ['200', '201', '404'])) {
         // 404 might be acceptable for GET requests with test data
         if ($bpjsCode !== '404' || !in_array($endpoint->method, ['GET'])) {
            return false;
         }
      }

      return true;
   }

   /**
    * Get health trend for endpoint
    */
   protected function getHealthTrend(VClaimEndpoint $endpoint): string
   {
      $recentLogs = $endpoint->apiLogs()
         ->orderBy('created_at', 'desc')
         ->limit(10)
         ->get();

      if ($recentLogs->count() < 3) {
         return 'insufficient_data';
      }

      $successCount = $recentLogs->where('is_success', true)->count();
      $successRate = ($successCount / $recentLogs->count()) * 100;

      // Compare with previous period
      $previousLogs = $endpoint->apiLogs()
         ->where('created_at', '<', $recentLogs->last()->created_at)
         ->orderBy('created_at', 'desc')
         ->limit(10)
         ->get();

      if ($previousLogs->count() < 3) {
         return $successRate >= 80 ? 'stable_healthy' : 'stable_unhealthy';
      }

      $previousSuccessRate = ($previousLogs->where('is_success', true)->count() / $previousLogs->count()) * 100;

      $improvement = $successRate - $previousSuccessRate;

      if ($improvement > 10) {
         return 'improving';
      } elseif ($improvement < -10) {
         return 'degrading';
      } elseif ($successRate >= 80) {
         return 'stable_healthy';
      } else {
         return 'stable_unhealthy';
      }
   }

   /**
    * Detect health status change
    */
   protected function detectHealthStatusChange(VClaimEndpoint $endpoint, bool $currentHealth): array
   {
      $lastLog = $endpoint->apiLogs()
         ->orderBy('created_at', 'desc')
         ->first();

      if (!$lastLog) {
         return ['changed' => false];
      }

      $previousHealth = $lastLog->is_success;

      return [
         'changed' => $previousHealth !== $currentHealth,
         'from' => $previousHealth ? 'healthy' : 'unhealthy',
         'to' => $currentHealth ? 'healthy' : 'unhealthy',
      ];
   }

   /**
    * Determine overall system health
    */
   protected function determineOverallHealth(float $healthyPercentage, float $avgResponseTime): string
   {
      if ($healthyPercentage < 50) {
         return 'critical';
      } elseif ($healthyPercentage < 80) {
         return 'degraded';
      } elseif ($avgResponseTime > 10000) {
         return 'slow';
      } elseif ($healthyPercentage >= 95 && $avgResponseTime < 3000) {
         return 'excellent';
      } else {
         return 'healthy';
      }
   }

   /**
    * Get health summary for dashboard
    */
   public function getHealthSummary(): array
   {
      $endpoints = VClaimEndpoint::active()->get();
      $summary = [
         'total_endpoints' => $endpoints->count(),
         'healthy_endpoints' => 0,
         'unhealthy_endpoints' => 0,
         'unknown_endpoints' => 0,
         'average_response_time' => 0,
         'last_check' => null,
         'overall_status' => 'unknown',
         'endpoints_detail' => [],
      ];

      if ($endpoints->isEmpty()) {
         return $summary;
      }

      $totalResponseTime = 0;
      $checkedEndpoints = 0;

      foreach ($endpoints as $endpoint) {
         $lastLog = $endpoint->apiLogs()
            ->orderBy('created_at', 'desc')
            ->first();

         if ($lastLog) {
            $isHealthy = $lastLog->is_success;
            $responseTime = $lastLog->response_time;

            if ($isHealthy) {
               $summary['healthy_endpoints']++;
            } else {
               $summary['unhealthy_endpoints']++;
            }

            $totalResponseTime += $responseTime;
            $checkedEndpoints++;

            $summary['last_check'] = max($summary['last_check'], $lastLog->created_at);

            $summary['endpoints_detail'][] = [
               'name' => $endpoint->name,
               'is_healthy' => $isHealthy,
               'response_time' => $responseTime,
               'last_check' => $lastLog->created_at,
            ];
         } else {
            $summary['unknown_endpoints']++;
            $summary['endpoints_detail'][] = [
               'name' => $endpoint->name,
               'is_healthy' => null,
               'response_time' => null,
               'last_check' => null,
            ];
         }
      }

      if ($checkedEndpoints > 0) {
         $summary['average_response_time'] = round($totalResponseTime / $checkedEndpoints, 2);
         $healthyPercentage = ($summary['healthy_endpoints'] / $checkedEndpoints) * 100;
         $summary['overall_status'] = $this->determineOverallHealth($healthyPercentage, $summary['average_response_time']);
      }

      return $summary;
   }

   /**
    * Check if health check should run
    */
   public function shouldRunHealthCheck(): bool
   {
      $interval = config('vclaim.health_check.interval', 300); // 5 minutes default

      $lastCheck = ApiLog::orderBy('created_at', 'desc')->first();

      if (!$lastCheck) {
         return true; // No previous checks, should run
      }

      return $lastCheck->created_at->addSeconds($interval)->isPast();
   }

   /**
    * Get health check configuration
    */
   public function getHealthCheckConfig(): array
   {
      return [
         'interval' => config('vclaim.health_check.interval', 300),
         'timeout' => config('vclaim.health_check.timeout', 30),
         'response_time_threshold' => config('vclaim.health_check.response_time_threshold', 10000),
         'retry_attempts' => config('vclaim.health_check.retry_attempts', 3),
         'enabled' => config('vclaim.health_check.enabled', true),
         'endpoints_per_batch' => config('vclaim.health_check.endpoints_per_batch', 5),
      ];
   }

   /**
    * Validate health check configuration
    */
   public function validateHealthCheckConfig(): array
   {
      $config = $this->getHealthCheckConfig();
      $errors = [];

      if ($config['interval'] < 60) {
         $errors[] = 'Health check interval should be at least 60 seconds';
      }

      if ($config['timeout'] < 5) {
         $errors[] = 'Health check timeout should be at least 5 seconds';
      }

      if ($config['response_time_threshold'] < 1000) {
         $errors[] = 'Response time threshold should be at least 1000ms';
      }

      // Validate VClaim service configuration
      $vclaimValidation = $this->vclaimService->validateConfiguration();
      if (!$vclaimValidation['is_valid']) {
         $errors = array_merge($errors, $vclaimValidation['errors']);
      }

      return [
         'is_valid' => empty($errors),
         'errors' => $errors,
         'config' => $config,
      ];
   }

   /**
    * Run quick health check (lightweight)
    */
   public function runQuickHealthCheck(): array
   {
      $endpoints = VClaimEndpoint::active()->limit(3)->get(); // Check only first 3 endpoints

      $results = [
         'checked_endpoints' => 0,
         'healthy_endpoints' => 0,
         'average_response_time' => 0,
         'overall_status' => 'unknown',
      ];

      $totalResponseTime = 0;

      foreach ($endpoints as $endpoint) {
         try {
            $result = $this->checkEndpointHealth($endpoint);
            $results['checked_endpoints']++;

            if ($result['is_healthy']) {
               $results['healthy_endpoints']++;
            }

            $totalResponseTime += $result['response_time'];

         } catch (\Exception $e) {
            // Skip failed checks in quick mode
            continue;
         }
      }

      if ($results['checked_endpoints'] > 0) {
         $results['average_response_time'] = round($totalResponseTime / $results['checked_endpoints'], 2);
         $healthyPercentage = ($results['healthy_endpoints'] / $results['checked_endpoints']) * 100;
         $results['overall_status'] = $this->determineOverallHealth($healthyPercentage, $results['average_response_time']);
      }

      return $results;
   }
}