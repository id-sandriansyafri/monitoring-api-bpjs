<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;

class AlertRule extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'condition',
        'threshold',
        'operator',
        'time_window',
        'min_requests',
        'endpoint_id',
        'notification_emails',
        'is_active',
        'cooldown_minutes',
        'severity',
        'message_template',
        'auto_resolve',
    ];

    protected $casts = [
        'threshold' => 'decimal:2',
        'time_window' => 'integer',
        'min_requests' => 'integer',
        'notification_emails' => 'array',
        'is_active' => 'boolean',
        'cooldown_minutes' => 'integer',
        'auto_resolve' => 'boolean',
    ];

    /**
     * Available condition types
     */
    public const CONDITIONS = [
        'consecutive_failures' => 'Consecutive Failures',
        'response_time' => 'Response Time',
        'error_rate' => 'Error Rate',
        'status_code' => 'Status Code',
        'no_requests' => 'No Requests',
    ];

    /**
     * Available operators
     */
    public const OPERATORS = [
        '>=' => 'Greater than or equal',
        '<=' => 'Less than or equal',
        '=' => 'Equal',
        '!=' => 'Not equal',
        '>' => 'Greater than',
        '<' => 'Less than',
    ];

    /**
     * Available severity levels
     */
    public const SEVERITIES = [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
        'critical' => 'Critical',
    ];

    /**
     * Relationship: Rule belongs to an endpoint (optional)
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(VClaimEndpoint::class, 'endpoint_id');
    }

    /**
     * Relationship: Rule has many alerts
     */
    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class, 'rule_id');
    }

    /**
     * Scope: Only active rules
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope: Filter by condition type
     */
    public function scopeByCondition(Builder $query, string $condition): Builder
    {
        return $query->where('condition', $condition);
    }

    /**
     * Scope: Filter by severity
     */
    public function scopeBySeverity(Builder $query, string $severity): Builder
    {
        return $query->where('severity', $severity);
    }

    /**
     * Scope: Global rules (not endpoint-specific)
     */
    public function scopeGlobal(Builder $query): Builder
    {
        return $query->whereNull('endpoint_id');
    }

    /**
     * Scope: Endpoint-specific rules
     */
    public function scopeForEndpoint(Builder $query, int $endpointId): Builder
    {
        return $query->where('endpoint_id', $endpointId);
    }

    /**
     * Check if rule should trigger based on current data
     */
    public function shouldTrigger(?VClaimEndpoint $endpoint = null): bool
    {
        if (!$this->is_active) {
            return false;
        }

        // Check cooldown period
        if ($this->isInCooldown()) {
            return false;
        }

        $targetEndpoint = $endpoint ?? $this->endpoint;

        return match ($this->condition) {
            'consecutive_failures' => $this->checkConsecutiveFailures($targetEndpoint),
            'response_time' => $this->checkResponseTime($targetEndpoint),
            'error_rate' => $this->checkErrorRate($targetEndpoint),
            'status_code' => $this->checkStatusCode($targetEndpoint),
            'no_requests' => $this->checkNoRequests($targetEndpoint),
            default => false,
        };
    }

    /**
     * Check if rule is in cooldown period
     */
    public function isInCooldown(): bool
    {
        $lastAlert = $this->alerts()
            ->where('status', 'sent')
            ->orderBy('notified_at', 'desc')
            ->first();

        if (!$lastAlert || !$lastAlert->notified_at) {
            return false;
        }

        $cooldownUntil = $lastAlert->notified_at->addMinutes($this->cooldown_minutes);
        return now()->isBefore($cooldownUntil);
    }

    /**
     * Check consecutive failures condition
     */
    protected function checkConsecutiveFailures(?VClaimEndpoint $endpoint): bool
    {
        if (!$endpoint) {
            return false;
        }

        $recentLogs = $endpoint->apiLogs()
            ->orderBy('created_at', 'desc')
            ->limit((int) $this->threshold)
            ->get();

        if ($recentLogs->count() < $this->threshold) {
            return false;
        }

        return $recentLogs->every(fn($log) => !$log->is_success);
    }

    /**
     * Check response time condition
     */
    protected function checkResponseTime(?VClaimEndpoint $endpoint): bool
    {
        if (!$endpoint) {
            return false;
        }

        $timeWindow = now()->subSeconds($this->time_window);

        $logs = $endpoint->apiLogs()
            ->where('created_at', '>=', $timeWindow)
            ->get();

        if ($logs->count() < $this->min_requests) {
            return false;
        }

        $avgResponseTime = $logs->avg('response_time');

        return $this->evaluateCondition($avgResponseTime, $this->threshold);
    }

    /**
     * Check error rate condition
     */
    protected function checkErrorRate(?VClaimEndpoint $endpoint): bool
    {
        if (!$endpoint) {
            return false;
        }

        $timeWindow = now()->subSeconds($this->time_window);

        $logs = $endpoint->apiLogs()
            ->where('created_at', '>=', $timeWindow)
            ->get();

        if ($logs->count() < $this->min_requests) {
            return false;
        }

        $errorRate = ($logs->where('is_success', false)->count() / $logs->count()) * 100;

        return $this->evaluateCondition($errorRate, $this->threshold);
    }

    /**
     * Check status code condition
     */
    protected function checkStatusCode(?VClaimEndpoint $endpoint): bool
    {
        if (!$endpoint) {
            return false;
        }

        $timeWindow = now()->subSeconds($this->time_window);

        $matchingLogs = $endpoint->apiLogs()
            ->where('created_at', '>=', $timeWindow)
            ->where('status_code', (int) $this->threshold)
            ->count();

        return $matchingLogs >= $this->min_requests;
    }

    /**
     * Check no requests condition
     */
    protected function checkNoRequests(?VClaimEndpoint $endpoint): bool
    {
        if (!$endpoint) {
            return false;
        }

        $timeWindow = now()->subSeconds($this->time_window);

        $requestCount = $endpoint->apiLogs()
            ->where('created_at', '>=', $timeWindow)
            ->count();

        return $requestCount === 0;
    }

    /**
     * Evaluate condition based on operator
     */
    protected function evaluateCondition($actualValue, $thresholdValue): bool
    {
        return match ($this->operator) {
            '>=' => $actualValue >= $thresholdValue,
            '<=' => $actualValue <= $thresholdValue,
            '=' => $actualValue == $thresholdValue,
            '!=' => $actualValue != $thresholdValue,
            '>' => $actualValue > $thresholdValue,
            '<' => $actualValue < $thresholdValue,
            default => false,
        };
    }

    /**
     * Generate alert message from template
     */
    public function generateAlertMessage(array $context = []): string
    {
        $template = $this->message_template ?: $this->getDefaultMessageTemplate();

        $placeholders = [
            '{rule_name}' => $this->name,
            '{endpoint_name}' => $this->endpoint?->name ?? 'All Endpoints',
            '{condition}' => self::CONDITIONS[$this->condition] ?? $this->condition,
            '{threshold}' => $this->threshold,
            '{operator}' => $this->operator,
            '{severity}' => ucfirst($this->severity),
            '{timestamp}' => now()->format('Y-m-d H:i:s'),
        ];

        // Add context data
        foreach ($context as $key => $value) {
            $placeholders['{' . $key . '}'] = $value;
        }

        return str_replace(array_keys($placeholders), array_values($placeholders), $template);
    }

    /**
     * Get default message template
     */
    protected function getDefaultMessageTemplate(): string
    {
        return "Alert: {rule_name}\n\n" .
            "Endpoint: {endpoint_name}\n" .
            "Condition: {condition} {operator} {threshold}\n" .
            "Severity: {severity}\n" .
            "Time: {timestamp}\n\n" .
            "Please check the monitoring dashboard for more details.";
    }

    /**
     * Get formatted condition description
     */
    public function getConditionDescriptionAttribute(): string
    {
        $condition = self::CONDITIONS[$this->condition] ?? $this->condition;

        return match ($this->condition) {
            'consecutive_failures' => "{$condition} {$this->operator} {$this->threshold} times",
            'response_time' => "{$condition} {$this->operator} {$this->threshold}ms",
            'error_rate' => "{$condition} {$this->operator} {$this->threshold}%",
            'status_code' => "{$condition} = {$this->threshold}",
            'no_requests' => "{$condition} for {$this->time_window} seconds",
            default => "{$condition} {$this->operator} {$this->threshold}",
        };
    }

    /**
     * Get severity color for UI
     */
    public function getSeverityColorAttribute(): string
    {
        return match ($this->severity) {
            'low' => 'success',
            'medium' => 'warning',
            'high' => 'danger',
            'critical' => 'danger',
            default => 'secondary',
        };
    }
}