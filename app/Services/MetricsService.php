<?php

namespace App\Services;

use App\Models\ApiLog;
use App\Models\VClaimEndpoint;
use App\Models\Alert;
use App\Models\AlertRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

class MetricsService
{
   /**
    * Get dashboard overview metrics
    */
   public function getDashboardMetrics(int $hours = 24): array
   {
      $cacheKey = "dashboard_metrics_{$hours}h";

      return Cache::remember($cacheKey, 300, function () use ($hours) {
         $startTime = now()->subHours($hours);

         return [
            'overview' => $this->getOverviewMetrics($startTime),
            'endpoints' => $this->getEndpointMetrics($startTime),
            'performance' => $this->getPerformanceMetrics($startTime),
            'alerts' => $this->getAlertMetrics($startTime),
            'trends' => $this->getTrendData($hours),
         ];
      });
   }

   /**
    * Get overview metrics
    */
   protected function getOverviewMetrics(Carbon $startTime): array
   {
      $logs = ApiLog::where('created_at', '>=', $startTime)->get();
      $totalRequests = $logs->count();
      $successfulRequests = $logs->where('is_success', true)->count();
      $failedRequests = $totalRequests - $successfulRequests;

      $successRate = $totalRequests > 0 ? ($successfulRequests / $totalRequests) * 100 : 0;
      $averageResponseTime = $logs->avg('response_time') ?? 0;

      // Determine overall health status
      $healthStatus = $this->calculateHealthStatus($successRate, $averageResponseTime);

      return [
         'total_requests' => $totalRequests,
         'successful_requests' => $successfulRequests,
         'failed_requests' => $failedRequests,
         'success_rate' => round($successRate, 2),
         'average_response_time' => round($averageResponseTime, 2),
         'health_status' => $healthStatus,
         'active_endpoints' => VClaimEndpoint::active()->count(),
         'total_endpoints' => VClaimEndpoint::count(),
      ];
   }

   /**
    * Get endpoint-specific metrics
    */
   protected function getEndpointMetrics(Carbon $startTime): array
   {
      $endpoints = VClaimEndpoint::with([
         'apiLogs' => function ($query) use ($startTime) {
            $query->where('created_at', '>=', $startTime);
         }
      ])->get();

      return $endpoints->map(function ($endpoint) {
         $logs = $endpoint->apiLogs;
         $totalRequests = $logs->count();
         $successfulRequests = $logs->where('is_success', true)->count();
         $successRate = $totalRequests > 0 ? ($successfulRequests / $totalRequests) * 100 : 0;
         $avgResponseTime = $logs->avg('response_time') ?? 0;

         return [
            'id' => $endpoint->id,
            'name' => $endpoint->name,
            'path' => $endpoint->path,
            'method' => $endpoint->method,
            'is_active' => $endpoint->is_active,
            'total_requests' => $totalRequests,
            'successful_requests' => $successfulRequests,
            'failed_requests' => $totalRequests - $successfulRequests,
            'success_rate' => round($successRate, 2),
            'average_response_time' => round($avgResponseTime, 2),
            'health_status' => $this->calculateEndpointHealth($endpoint, $logs),
            'last_request' => $logs->max('created_at'),
         ];
      })->toArray();
   }

   /**
    * Get performance metrics
    */
   protected function getPerformanceMetrics(Carbon $startTime): array
   {
      $logs = ApiLog::where('created_at', '>=', $startTime)
         ->where('is_success', true)
         ->get();

      if ($logs->isEmpty()) {
         return [
            'average_response_time' => 0,
            'median_response_time' => 0,
            'p95_response_time' => 0,
            'p99_response_time' => 0,
            'fastest_response' => 0,
            'slowest_response' => 0,
            'performance_distribution' => [],
         ];
      }

      $responseTimes = $logs->pluck('response_time')->sort()->values();
      $count = $responseTimes->count();

      return [
         'average_response_time' => round($responseTimes->avg(), 2),
         'median_response_time' => $this->getPercentile($responseTimes, 50),
         'p95_response_time' => $this->getPercentile($responseTimes, 95),
         'p99_response_time' => $this->getPercentile($responseTimes, 99),
         'fastest_response' => $responseTimes->min(),
         'slowest_response' => $responseTimes->max(),
         'performance_distribution' => $this->getPerformanceDistribution($responseTimes),
      ];
   }

   /**
    * Get alert metrics
    */
   protected function getAlertMetrics(Carbon $startTime): array
   {
      $alerts = Alert::where('triggered_at', '>=', $startTime)->get();

      $activeAlerts = $alerts->whereNull('resolved_at');
      $resolvedAlerts = $alerts->whereNotNull('resolved_at');

      return [
         'total_alerts' => $alerts->count(),
         'active_alerts' => $activeAlerts->count(),
         'resolved_alerts' => $resolvedAlerts->count(),
         'critical_alerts' => $alerts->where('severity', 'critical')->count(),
         'high_alerts' => $alerts->where('severity', 'high')->count(),
         'medium_alerts' => $alerts->where('severity', 'medium')->count(),
         'low_alerts' => $alerts->where('severity', 'low')->count(),
         'average_resolution_time' => $this->calculateAverageResolutionTime($resolvedAlerts),
         'alert_distribution' => $this->getAlertDistribution($alerts),
      ];
   }

   /**
    * Get trend data for charts
    */
   public function getTrendData(int $hours = 24): array
   {
      $startTime = now()->subHours($hours);
      $interval = $this->getTimeInterval($hours);

      return [
         'response_time_trend' => $this->getResponseTimeTrend($startTime, $interval),
         'success_rate_trend' => $this->getSuccessRateTrend($startTime, $interval),
         'request_volume_trend' => $this->getRequestVolumeTrend($startTime, $interval),
         'error_trend' => $this->getErrorTrend($startTime, $interval),
      ];
   }

   /**
    * Get response time trend data
    */
   protected function getResponseTimeTrend(Carbon $startTime, string $interval): array
   {
      $query = ApiLog::select(
         DB::raw("DATE_FORMAT(created_at, '%Y-%m-%d %H:00:00') as time_bucket"),
         DB::raw('AVG(response_time) as avg_response_time'),
         DB::raw('COUNT(*) as request_count')
      )
         ->where('created_at', '>=', $startTime)
         ->where('is_success', true)
         ->groupBy('time_bucket')
         ->orderBy('time_bucket');

      if ($interval === 'minute') {
         $query->select(
            DB::raw("DATE_FORMAT(created_at, '%Y-%m-%d %H:%i:00') as time_bucket"),
            DB::raw('AVG(response_time) as avg_response_time'),
            DB::raw('COUNT(*) as request_count')
         );
      }

      return $query->get()->map(function ($item) {
         return [
            'time' => $item->time_bucket,
            'avg_response_time' => round($item->avg_response_time, 2),
            'request_count' => $item->request_count,
         ];
      })->toArray();
   }

   /**
    * Get success rate trend data
    */
   protected function getSuccessRateTrend(Carbon $startTime, string $interval): array
   {
      $format = $interval === 'minute' ? '%Y-%m-%d %H:%i:00' : '%Y-%m-%d %H:00:00';

      $data = ApiLog::select(
         DB::raw("DATE_FORMAT(created_at, '{$format}') as time_bucket"),
         DB::raw('COUNT(*) as total_requests'),
         DB::raw('SUM(CASE WHEN is_success = 1 THEN 1 ELSE 0 END) as successful_requests')
      )
         ->where('created_at', '>=', $startTime)
         ->groupBy('time_bucket')
         ->orderBy('time_bucket')
         ->get();

      return $data->map(function ($item) {
         $successRate = $item->total_requests > 0 ?
            ($item->successful_requests / $item->total_requests) * 100 : 0;

         return [
            'time' => $item->time_bucket,
            'success_rate' => round($successRate, 2),
            'total_requests' => $item->total_requests,
            'successful_requests' => $item->successful_requests,
            'failed_requests' => $item->total_requests - $item->successful_requests,
         ];
      })->toArray();
   }

   /**
    * Get request volume trend data
    */
   protected function getRequestVolumeTrend(Carbon $startTime, string $interval): array
   {
      $format = $interval === 'minute' ? '%Y-%m-%d %H:%i:00' : '%Y-%m-%d %H:00:00';

      return ApiLog::select(
         DB::raw("DATE_FORMAT(created_at, '{$format}') as time_bucket"),
         DB::raw('COUNT(*) as request_count')
      )
         ->where('created_at', '>=', $startTime)
         ->groupBy('time_bucket')
         ->orderBy('time_bucket')
         ->get()
         ->map(function ($item) {
            return [
               'time' => $item->time_bucket,
               'request_count' => $item->request_count,
            ];
         })
         ->toArray();
   }

   /**
    * Get error trend data
    */
   protected function getErrorTrend(Carbon $startTime, string $interval): array
   {
      $format = $interval === 'minute' ? '%Y-%m-%d %H:%i:00' : '%Y-%m-%d %H:00:00';

      return ApiLog::select(
         DB::raw("DATE_FORMAT(created_at, '{$format}') as time_bucket"),
         DB::raw('COUNT(*) as error_count'),
         DB::raw('status_code'),
         DB::raw('bpjs_status_code')
      )
         ->where('created_at', '>=', $startTime)
         ->where('is_success', false)
         ->groupBy(['time_bucket', 'status_code', 'bpjs_status_code'])
         ->orderBy('time_bucket')
         ->get()
         ->groupBy('time_bucket')
         ->map(function ($errors, $timeBucket) {
            return [
               'time' => $timeBucket,
               'total_errors' => $errors->sum('error_count'),
               'error_breakdown' => $errors->map(function ($error) {
                  return [
                     'status_code' => $error->status_code,
                     'bpjs_status_code' => $error->bpjs_status_code,
                     'count' => $error->error_count,
                  ];
               })->toArray(),
            ];
         })
         ->values()
         ->toArray();
   }

   /**
    * Get endpoint comparison data
    */
   public function getEndpointComparison(int $hours = 24): array
   {
      $startTime = now()->subHours($hours);

      return VClaimEndpoint::with([
         'apiLogs' => function ($query) use ($startTime) {
            $query->where('created_at', '>=', $startTime);
         }
      ])
         ->get()
         ->map(function ($endpoint) {
            $logs = $endpoint->apiLogs;
            $totalRequests = $logs->count();
            $successfulRequests = $logs->where('is_success', true)->count();

            return [
               'name' => $endpoint->name,
               'total_requests' => $totalRequests,
               'success_rate' => $totalRequests > 0 ? round(($successfulRequests / $totalRequests) * 100, 2) : 0,
               'avg_response_time' => round($logs->avg('response_time') ?? 0, 2),
               'error_count' => $totalRequests - $successfulRequests,
            ];
         })
         ->sortByDesc('total_requests')
         ->values()
         ->toArray();
   }

   /**
    * Get error analysis
    */
   public function getErrorAnalysis(int $hours = 24): array
   {
      $startTime = now()->subHours($hours);

      $errors = ApiLog::where('created_at', '>=', $startTime)
         ->where('is_success', false)
         ->get();

      return [
         'total_errors' => $errors->count(),
         'error_by_status_code' => $this->groupErrorsByStatusCode($errors),
         'error_by_bpjs_code' => $this->groupErrorsByBpjsCode($errors),
         'error_by_endpoint' => $this->groupErrorsByEndpoint($errors),
         'common_errors' => $this->getCommonErrors($errors),
         'error_frequency' => $this->getErrorFrequency($errors),
      ];
   }

   /**
    * Calculate health status
    */
   protected function calculateHealthStatus(float $successRate, float $avgResponseTime): string
   {
      if ($successRate < 50 || $avgResponseTime > 30000) {
         return 'critical';
      } elseif ($successRate < 80 || $avgResponseTime > 10000) {
         return 'degraded';
      } elseif ($avgResponseTime > 5000) {
         return 'slow';
      } else {
         return 'healthy';
      }
   }

   /**
    * Calculate endpoint health
    */
   protected function calculateEndpointHealth(VClaimEndpoint $endpoint, $logs): string
   {
      if ($logs->isEmpty()) {
         return 'unknown';
      }

      $successRate = ($logs->where('is_success', true)->count() / $logs->count()) * 100;
      $avgResponseTime = $logs->avg('response_time');

      return $this->calculateHealthStatus($successRate, $avgResponseTime);
   }

   /**
    * Get percentile value
    */
   protected function getPercentile($values, int $percentile): float
   {
      $count = $values->count();
      $index = ceil(($percentile / 100) * $count) - 1;
      return $values->get($index, 0);
   }

   /**
    * Get performance distribution
    */
   protected function getPerformanceDistribution($responseTimes): array
   {
      $distribution = [
         'excellent' => 0,  // < 1s
         'good' => 0,       // 1s - 3s
         'fair' => 0,       // 3s - 5s
         'poor' => 0,       // > 5s
      ];

      foreach ($responseTimes as $time) {
         if ($time < 1000) {
            $distribution['excellent']++;
         } elseif ($time < 3000) {
            $distribution['good']++;
         } elseif ($time < 5000) {
            $distribution['fair']++;
         } else {
            $distribution['poor']++;
         }
      }

      return $distribution;
   }

   /**
    * Get alert distribution
    */
   protected function getAlertDistribution($alerts): array
   {
      return $alerts->groupBy('severity')
         ->map(function ($group) {
            return $group->count();
         })
         ->toArray();
   }

   /**
    * Calculate average resolution time
    */
   protected function calculateAverageResolutionTime($resolvedAlerts): ?float
   {
      if ($resolvedAlerts->isEmpty()) {
         return null;
      }

      $totalMinutes = $resolvedAlerts->sum(function ($alert) {
         return $alert->triggered_at->diffInMinutes($alert->resolved_at);
      });

      return round($totalMinutes / $resolvedAlerts->count(), 2);
   }

   /**
    * Group errors by status code
    */
   protected function groupErrorsByStatusCode($errors): array
   {
      return $errors->groupBy('status_code')
         ->map(function ($group, $statusCode) {
            return [
               'status_code' => $statusCode,
               'count' => $group->count(),
               'percentage' => round(($group->count() / $errors->count()) * 100, 2),
            ];
         })
         ->sortByDesc('count')
         ->values()
         ->toArray();
   }

   /**
    * Group errors by BPJS code
    */
   protected function groupErrorsByBpjsCode($errors): array
   {
      return $errors->whereNotNull('bpjs_status_code')
         ->groupBy('bpjs_status_code')
         ->map(function ($group, $bpjsCode) use ($errors) {
            return [
               'bpjs_code' => $bpjsCode,
               'count' => $group->count(),
               'percentage' => round(($group->count() / $errors->count()) * 100, 2),
            ];
         })
         ->sortByDesc('count')
         ->values()
         ->toArray();
   }

   /**
    * Group errors by endpoint
    */
   protected function groupErrorsByEndpoint($errors): array
   {
      return $errors->with('endpoint')
         ->groupBy('endpoint_id')
         ->map(function ($group) use ($errors) {
            $endpoint = $group->first()->endpoint;
            return [
               'endpoint_name' => $endpoint ? $endpoint->name : 'Unknown',
               'count' => $group->count(),
               'percentage' => round(($group->count() / $errors->count()) * 100, 2),
            ];
         })
         ->sortByDesc('count')
         ->values()
         ->toArray();
   }

   /**
    * Get common error messages
    */
   protected function getCommonErrors($errors): array
   {
      return $errors->whereNotNull('error_message')
         ->groupBy('error_message')
         ->map(function ($group, $errorMessage) use ($errors) {
            return [
               'error_message' => $errorMessage,
               'count' => $group->count(),
               'percentage' => round(($group->count() / $errors->count()) * 100, 2),
            ];
         })
         ->sortByDesc('count')
         ->take(10)
         ->values()
         ->toArray();
   }

   /**
    * Get error frequency over time
    */
   protected function getErrorFrequency($errors): array
   {
      return $errors->groupBy(function ($error) {
         return $error->created_at->format('Y-m-d H:00:00');
      })
         ->map(function ($group, $hour) {
            return [
               'hour' => $hour,
               'count' => $group->count(),
            ];
         })
         ->values()
         ->toArray();
   }

   /**
    * Get time interval based on hours
    */
   protected function getTimeInterval(int $hours): string
   {
      if ($hours <= 6) {
         return 'minute';
      }
      return 'hour';
   }

   /**
    * Clear metrics cache
    */
   public function clearCache(): void
   {
      $patterns = [
         'dashboard_metrics_*',
         'endpoint_metrics_*',
         'alert_metrics_*',
      ];

      foreach ($patterns as $pattern) {
         Cache::forget($pattern);
      }
   }
}