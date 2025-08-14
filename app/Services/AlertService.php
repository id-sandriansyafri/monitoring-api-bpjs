<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\VClaimEndpoint;
use App\Models\ApiLog;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Collection;
use Carbon\Carbon;

class AlertService
{
   protected MetricsService $metricsService;

   public function __construct(MetricsService $metricsService)
   {
      $this->metricsService = $metricsService;
   }

   /**
    * Process all active alert rules
    */
   public function processAlerts(): array
   {
      $results = [
         'processed_rules' => 0,
         'triggered_alerts' => 0,
         'resolved_alerts' => 0,
         'failed_notifications' => 0,
         'errors' => [],
      ];

      try {
         // Get all active alert rules
         $activeRules = AlertRule::active()->get();
         $results['processed_rules'] = $activeRules->count();

         foreach ($activeRules as $rule) {
            try {
               // Check if rule should trigger
               if ($rule->shouldTrigger()) {
                  $alert = $this->triggerAlert($rule);
                  if ($alert) {
                     $results['triggered_alerts']++;
                  }
               }

               // Check for auto-resolution
               $resolved = $this->checkAutoResolution($rule);
               $results['resolved_alerts'] += $resolved;

            } catch (\Exception $e) {
               $results['errors'][] = "Rule {$rule->name}: " . $e->getMessage();
               Log::error('Error processing alert rule', [
                  'rule_id' => $rule->id,
                  'rule_name' => $rule->name,
                  'error' => $e->getMessage(),
               ]);
            }
         }

         // Process failed notifications retry
         $retried = $this->retryFailedNotifications();
         $results['retried_notifications'] = $retried;

      } catch (\Exception $e) {
         $results['errors'][] = 'General error: ' . $e->getMessage();
         Log::error('Error in alert processing', ['error' => $e->getMessage()]);
      }

      return $results;
   }

   /**
    * Trigger alert for a specific rule
    */
   public function triggerAlert(AlertRule $rule, array $contextData = []): ?Alert
   {
      try {
         // Check if alert already exists and not resolved
         $existingAlert = Alert::where('rule_id', $rule->id)
            ->where('endpoint_id', $rule->endpoint_id)
            ->whereNull('resolved_at')
            ->first();

         if ($existingAlert) {
            Log::info('Alert already exists for rule', ['rule_id' => $rule->id]);
            return null;
         }

         // Gather context data for the alert
         $context = $this->gatherAlertContext($rule, $contextData);

         // Create the alert
         $alert = Alert::create([
            'rule_id' => $rule->id,
            'endpoint_id' => $rule->endpoint_id,
            'title' => $this->generateAlertTitle($rule),
            'message' => $rule->generateAlertMessage($context),
            'status' => 'triggered',
            'severity' => $rule->severity,
            'trigger_value' => $context['trigger_value'] ?? null,
            'context_data' => $context,
            'notification_emails' => $rule->notification_emails,
            'triggered_at' => now(),
         ]);

         Log::info('Alert triggered', [
            'alert_id' => $alert->id,
            'rule_name' => $rule->name,
            'severity' => $rule->severity,
         ]);

         // Send notification
         $this->sendAlertNotification($alert);

         return $alert;

      } catch (\Exception $e) {
         Log::error('Failed to trigger alert', [
            'rule_id' => $rule->id,
            'error' => $e->getMessage(),
         ]);
         return null;
      }
   }

   /**
    * Send alert notification
    */
   public function sendAlertNotification(Alert $alert): bool
   {
      try {
         $emails = $alert->notification_emails ?? [];

         if (empty($emails)) {
            Log::warning('No notification emails configured for alert', ['alert_id' => $alert->id]);
            return false;
         }

         // Prepare email data
         $emailData = [
            'alert' => $alert,
            'rule' => $alert->rule,
            'endpoint' => $alert->endpoint,
            'dashboard_url' => config('app.url') . '/admin',
         ];

         // Send email to each recipient
         foreach ($emails as $email) {
            try {
               Mail::send('emails.alert-notification', $emailData, function ($message) use ($email, $alert) {
                  $message->to($email)
                     ->subject("[{$alert->severity}] {$alert->title}");
               });
            } catch (\Exception $e) {
               Log::error('Failed to send email to recipient', [
                  'alert_id' => $alert->id,
                  'email' => $email,
                  'error' => $e->getMessage(),
               ]);
            }
         }

         // Mark as sent
         $alert->markAsSent($emails);

         Log::info('Alert notification sent', [
            'alert_id' => $alert->id,
            'recipients' => count($emails),
         ]);

         return true;

      } catch (\Exception $e) {
         // Mark as failed
         $alert->markAsFailed($e->getMessage());

         Log::error('Failed to send alert notification', [
            'alert_id' => $alert->id,
            'error' => $e->getMessage(),
         ]);

         return false;
      }
   }

   /**
    * Check for auto-resolution of alerts
    */
   public function checkAutoResolution(AlertRule $rule): int
   {
      $resolvedCount = 0;

      // Get unresolved alerts for this rule
      $unresolvedAlerts = Alert::where('rule_id', $rule->id)
         ->whereNull('resolved_at')
         ->get();

      foreach ($unresolvedAlerts as $alert) {
         if ($alert->tryAutoResolve()) {
            $resolvedCount++;

            // Send resolution notification
            $this->sendResolutionNotification($alert);

            Log::info('Alert auto-resolved', [
               'alert_id' => $alert->id,
               'rule_name' => $rule->name,
            ]);
         }
      }

      return $resolvedCount;
   }

   /**
    * Send resolution notification
    */
   public function sendResolutionNotification(Alert $alert): void
   {
      try {
         $emails = $alert->notification_emails ?? [];

         if (empty($emails)) {
            return;
         }

         $emailData = [
            'alert' => $alert,
            'rule' => $alert->rule,
            'endpoint' => $alert->endpoint,
            'dashboard_url' => config('app.url') . '/admin',
         ];

         foreach ($emails as $email) {
            try {
               Mail::send('emails.alert-resolved', $emailData, function ($message) use ($email, $alert) {
                  $message->to($email)
                     ->subject("[RESOLVED] {$alert->title}");
               });
            } catch (\Exception $e) {
               Log::error('Failed to send resolution email', [
                  'alert_id' => $alert->id,
                  'email' => $email,
                  'error' => $e->getMessage(),
               ]);
            }
         }

      } catch (\Exception $e) {
         Log::error('Failed to send resolution notification', [
            'alert_id' => $alert->id,
            'error' => $e->getMessage(),
         ]);
      }
   }

   /**
    * Retry failed notifications
    */
   public function retryFailedNotifications(): int
   {
      $retriedCount = 0;

      $failedAlerts = Alert::where('status', 'failed')
         ->where('notification_attempts', '<', 3)
         ->where('triggered_at', '>=', now()->subHours(1))
         ->get();

      foreach ($failedAlerts as $alert) {
         if ($this->sendAlertNotification($alert)) {
            $retriedCount++;
         }
      }

      return $retriedCount;
   }

   /**
    * Gather context data for alert
    */
   protected function gatherAlertContext(AlertRule $rule, array $additionalContext = []): array
   {
      $context = $additionalContext;
      $endpoint = $rule->endpoint;

      try {
         // Common context for all alert types
         $context['rule_name'] = $rule->name;
         $context['condition'] = $rule->condition;
         $context['threshold'] = $rule->threshold;
         $context['time_window'] = $rule->time_window;

         if ($endpoint) {
            $context['endpoint_name'] = $endpoint->name;
            $context['endpoint_url'] = $endpoint->full_url;
         }

         // Specific context based on condition type
         switch ($rule->condition) {
            case 'consecutive_failures':
               $context = array_merge($context, $this->getConsecutiveFailuresContext($endpoint, $rule));
               break;

            case 'response_time':
               $context = array_merge($context, $this->getResponseTimeContext($endpoint, $rule));
               break;

            case 'error_rate':
               $context = array_merge($context, $this->getErrorRateContext($endpoint, $rule));
               break;

            case 'status_code':
               $context = array_merge($context, $this->getStatusCodeContext($endpoint, $rule));
               break;

            case 'no_requests':
               $context = array_merge($context, $this->getNoRequestsContext($endpoint, $rule));
               break;
         }

      } catch (\Exception $e) {
         Log::error('Error gathering alert context', [
            'rule_id' => $rule->id,
            'error' => $e->getMessage(),
         ]);
      }

      return $context;
   }

   /**
    * Get context for consecutive failures
    */
   protected function getConsecutiveFailuresContext(?VClaimEndpoint $endpoint, AlertRule $rule): array
   {
      if (!$endpoint) {
         return [];
      }

      $recentLogs = $endpoint->apiLogs()
         ->orderBy('created_at', 'desc')
         ->limit((int) $rule->threshold)
         ->get();

      return [
         'trigger_value' => $recentLogs->count(),
         'failed_requests' => $recentLogs->where('is_success', false)->count(),
         'last_success' => $endpoint->apiLogs()->where('is_success', true)->latest()->first()?->created_at,
         'recent_errors' => $recentLogs->pluck('error_message')->filter()->take(3)->toArray(),
      ];
   }

   /**
    * Get context for response time
    */
   protected function getResponseTimeContext(?VClaimEndpoint $endpoint, AlertRule $rule): array
   {
      if (!$endpoint) {
         return [];
      }

      $timeWindow = now()->subSeconds($rule->time_window);
      $logs = $endpoint->apiLogs()->where('created_at', '>=', $timeWindow)->get();

      $avgResponseTime = $logs->avg('response_time') ?? 0;

      return [
         'trigger_value' => $avgResponseTime,
         'max_response_time' => $logs->max('response_time') ?? 0,
         'min_response_time' => $logs->min('response_time') ?? 0,
         'request_count' => $logs->count(),
      ];
   }

   /**
    * Get context for error rate
    */
   protected function getErrorRateContext(?VClaimEndpoint $endpoint, AlertRule $rule): array
   {
      if (!$endpoint) {
         return [];
      }

      $timeWindow = now()->subSeconds($rule->time_window);
      $logs = $endpoint->apiLogs()->where('created_at', '>=', $timeWindow)->get();

      $totalRequests = $logs->count();
      $failedRequests = $logs->where('is_success', false)->count();
      $errorRate = $totalRequests > 0 ? ($failedRequests / $totalRequests) * 100 : 0;

      return [
         'trigger_value' => $errorRate,
         'total_requests' => $totalRequests,
         'failed_requests' => $failedRequests,
         'success_requests' => $totalRequests - $failedRequests,
      ];
   }

   /**
    * Get context for status code
    */
   protected function getStatusCodeContext(?VClaimEndpoint $endpoint, AlertRule $rule): array
   {
      if (!$endpoint) {
         return [];
      }

      $timeWindow = now()->subSeconds($rule->time_window);
      $matchingLogs = $endpoint->apiLogs()
         ->where('created_at', '>=', $timeWindow)
         ->where('status_code', (int) $rule->threshold)
         ->count();

      return [
         'trigger_value' => $matchingLogs,
         'status_code' => (int) $rule->threshold,
         'occurrences' => $matchingLogs,
      ];
   }

   /**
    * Get context for no requests
    */
   protected function getNoRequestsContext(?VClaimEndpoint $endpoint, AlertRule $rule): array
   {
      if (!$endpoint) {
         return [];
      }

      $lastRequest = $endpoint->apiLogs()->latest()->first();

      return [
         'trigger_value' => 0,
         'last_request' => $lastRequest?->created_at,
         'minutes_since_last' => $lastRequest ? now()->diffInMinutes($lastRequest->created_at) : null,
      ];
   }

   /**
    * Generate alert title
    */
   protected function generateAlertTitle(AlertRule $rule): string
   {
      $endpointName = $rule->endpoint?->name ?? 'All Endpoints';

      return match ($rule->condition) {
         'consecutive_failures' => "API Down: {$endpointName}",
         'response_time' => "High Latency: {$endpointName}",
         'error_rate' => "High Error Rate: {$endpointName}",
         'status_code' => "Status Code Alert: {$endpointName}",
         'no_requests' => "No Activity: {$endpointName}",
         default => "Alert: {$endpointName}",
      };
   }

   /**
    * Get alert statistics
    */
   public function getAlertStatistics(int $hours = 24): array
   {
      $startTime = now()->subHours($hours);

      $alerts = Alert::where('triggered_at', '>=', $startTime)->get();

      return [
         'total_alerts' => $alerts->count(),
         'critical_alerts' => $alerts->where('severity', 'critical')->count(),
         'high_alerts' => $alerts->where('severity', 'high')->count(),
         'resolved_alerts' => $alerts->whereNotNull('resolved_at')->count(),
         'active_alerts' => $alerts->whereNull('resolved_at')->count(),
         'avg_resolution_time' => $this->calculateAverageResolutionTime($alerts),
         'most_triggered_rules' => $this->getMostTriggeredRules($alerts),
      ];
   }

   /**
    * Calculate average resolution time
    */
   protected function calculateAverageResolutionTime(Collection $alerts): ?float
   {
      $resolvedAlerts = $alerts->whereNotNull('resolved_at');

      if ($resolvedAlerts->isEmpty()) {
         return null;
      }

      $totalMinutes = $resolvedAlerts->sum(function ($alert) {
         return $alert->triggered_at->diffInMinutes($alert->resolved_at);
      });

      return round($totalMinutes / $resolvedAlerts->count(), 2);
   }

   /**
    * Get most triggered alert rules
    */
   protected function getMostTriggeredRules(Collection $alerts): array
   {
      return $alerts->groupBy('rule_id')
         ->map(function ($groupedAlerts) {
            $rule = $groupedAlerts->first()->rule;
            return [
               'rule_name' => $rule->name,
               'count' => $groupedAlerts->count(),
               'severity' => $rule->severity,
            ];
         })
         ->sortByDesc('count')
         ->take(5)
         ->values()
         ->toArray();
   }

   /**
    * Acknowledge alert
    */
   public function acknowledgeAlert(Alert $alert, string $acknowledgedBy, string $note = null): bool
   {
      try {
         $alert->acknowledge($acknowledgedBy, $note);

         Log::info('Alert acknowledged', [
            'alert_id' => $alert->id,
            'acknowledged_by' => $acknowledgedBy,
         ]);

         return true;
      } catch (\Exception $e) {
         Log::error('Failed to acknowledge alert', [
            'alert_id' => $alert->id,
            'error' => $e->getMessage(),
         ]);
         return false;
      }
   }

   /**
    * Resolve alert manually
    */
   public function resolveAlert(Alert $alert, string $resolvedBy, string $note = null): bool
   {
      try {
         $alert->resolve($resolvedBy, $note);

         // Send resolution notification
         $this->sendResolutionNotification($alert);

         Log::info('Alert resolved manually', [
            'alert_id' => $alert->id,
            'resolved_by' => $resolvedBy,
         ]);

         return true;
      } catch (\Exception $e) {
         Log::error('Failed to resolve alert', [
            'alert_id' => $alert->id,
            'error' => $e->getMessage(),
         ]);
         return false;
      }
   }
}