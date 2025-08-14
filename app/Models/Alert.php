<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;

class Alert extends Model
{
    use HasFactory;

    protected $fillable = [
        'rule_id',
        'endpoint_id',
        'title',
        'message',
        'status',
        'severity',
        'trigger_value',
        'context_data',
        'notification_emails',
        'triggered_at',
        'notified_at',
        'acknowledged_at',
        'resolved_at',
        'acknowledged_by',
        'resolution_note',
        'notification_attempts',
        'last_error',
    ];

    protected $casts = [
        'trigger_value' => 'decimal:2',
        'context_data' => 'array',
        'notification_emails' => 'array',
        'triggered_at' => 'datetime',
        'notified_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'resolved_at' => 'datetime',
        'notification_attempts' => 'integer',
    ];

    /**
     * Available alert statuses
     */
    public const STATUSES = [
        'triggered' => 'Triggered',
        'sent' => 'Sent',
        'acknowledged' => 'Acknowledged',
        'resolved' => 'Resolved',
        'failed' => 'Failed',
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
     * Relationship: Alert belongs to a rule
     */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class, 'rule_id');
    }

    /**
     * Relationship: Alert belongs to an endpoint
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(VClaimEndpoint::class, 'endpoint_id');
    }

    /**
     * Scope: Filter by status
     */
    public function scopeByStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    /**
     * Scope: Filter by severity
     */
    public function scopeBySeverity(Builder $query, string $severity): Builder
    {
        return $query->where('severity', $severity);
    }

    /**
     * Scope: Active alerts (not resolved)
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotIn('status', ['resolved']);
    }

    /**
     * Scope: Unresolved alerts
     */
    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    /**
     * Scope: Critical alerts
     */
    public function scopeCritical(Builder $query): Builder
    {
        return $query->where('severity', 'critical');
    }

    /**
     * Scope: Recent alerts within specified hours
     */
    public function scopeRecent(Builder $query, int $hours = 24): Builder
    {
        return $query->where('triggered_at', '>=', now()->subHours($hours));
    }

    /**
     * Scope: Alerts for specific endpoint
     */
    public function scopeForEndpoint(Builder $query, int $endpointId): Builder
    {
        return $query->where('endpoint_id', $endpointId);
    }

    /**
     * Scope: Failed notifications
     */
    public function scopeFailedNotifications(Builder $query): Builder
    {
        return $query->where('status', 'failed')
            ->orWhere('notification_attempts', '>', 0)
            ->whereNotNull('last_error');
    }

    /**
     * Mark alert as sent
     */
    public function markAsSent(array $emails = []): void
    {
        $this->update([
            'status' => 'sent',
            'notified_at' => now(),
            'notification_emails' => $emails ?: $this->notification_emails,
            'notification_attempts' => $this->notification_attempts + 1,
        ]);
    }

    /**
     * Mark alert as failed
     */
    public function markAsFailed(string $error): void
    {
        $this->update([
            'status' => 'failed',
            'last_error' => $error,
            'notification_attempts' => $this->notification_attempts + 1,
        ]);
    }

    /**
     * Acknowledge alert
     */
    public function acknowledge(string $acknowledgedBy, string $note = null): void
    {
        $this->update([
            'status' => 'acknowledged',
            'acknowledged_at' => now(),
            'acknowledged_by' => $acknowledgedBy,
            'resolution_note' => $note,
        ]);
    }

    /**
     * Resolve alert
     */
    public function resolve(string $resolvedBy = null, string $note = null): void
    {
        $this->update([
            'status' => 'resolved',
            'resolved_at' => now(),
            'acknowledged_by' => $resolvedBy ?? $this->acknowledged_by,
            'resolution_note' => $note ?? $this->resolution_note,
        ]);
    }

    /**
     * Check if alert can be auto-resolved
     */
    public function canAutoResolve(): bool
    {
        return $this->rule?->auto_resolve &&
            in_array($this->status, ['triggered', 'sent']) &&
            !$this->rule->shouldTrigger($this->endpoint);
    }

    /**
     * Auto-resolve alert if conditions are met
     */
    public function tryAutoResolve(): bool
    {
        if ($this->canAutoResolve()) {
            $this->resolve('System (Auto-resolved)', 'Condition no longer met');
            return true;
        }

        return false;
    }

    /**
     * Get duration since triggered
     */
    public function getDurationAttribute(): string
    {
        if (!$this->triggered_at) {
            return 'Unknown';
        }

        $end = $this->resolved_at ?? now();
        $duration = $this->triggered_at->diffInSeconds($end);

        if ($duration < 60) {
            return $duration . 's';
        } elseif ($duration < 3600) {
            return round($duration / 60) . 'm';
        } elseif ($duration < 86400) {
            return round($duration / 3600) . 'h';
        } else {
            return round($duration / 86400) . 'd';
        }
    }

    /**
     * Get time to resolution
     */
    public function getTimeToResolutionAttribute(): ?string
    {
        if (!$this->triggered_at || !$this->resolved_at) {
            return null;
        }

        return $this->duration;
    }

    /**
     * Get status color for UI
     */
    public function getStatusColorAttribute(): string
    {
        return match ($this->status) {
            'triggered' => 'warning',
            'sent' => 'info',
            'acknowledged' => 'primary',
            'resolved' => 'success',
            'failed' => 'danger',
            default => 'secondary',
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

    /**
     * Get priority score for sorting
     */
    public function getPriorityScoreAttribute(): int
    {
        $severityScore = match ($this->severity) {
            'low' => 1,
            'medium' => 2,
            'high' => 3,
            'critical' => 4,
            default => 0,
        };

        $statusScore = match ($this->status) {
            'triggered' => 4,
            'sent' => 3,
            'acknowledged' => 2,
            'resolved' => 1,
            'failed' => 5,
            default => 0,
        };

        return ($severityScore * 10) + $statusScore;
    }

    /**
     * Check if alert is overdue (not acknowledged within reasonable time)
     */
    public function getIsOverdueAttribute(): bool
    {
        if ($this->status === 'resolved' || $this->acknowledged_at) {
            return false;
        }

        $overdueThreshold = match ($this->severity) {
            'critical' => 15, // 15 minutes
            'high' => 30,     // 30 minutes
            'medium' => 60,   // 1 hour
            'low' => 240,     // 4 hours
            default => 60,
        };

        return $this->triggered_at->addMinutes($overdueThreshold)->isPast();
    }

    /**
     * Get formatted context data for display
     */
    public function getFormattedContextAttribute(): array
    {
        $context = $this->context_data ?? [];
        $formatted = [];

        foreach ($context as $key => $value) {
            $formatted[ucwords(str_replace('_', ' ', $key))] = $value;
        }

        return $formatted;
    }

    /**
     * Get notification status
     */
    public function getNotificationStatusAttribute(): string
    {
        if ($this->status === 'failed') {
            return 'Failed to send';
        }

        if ($this->notified_at) {
            return 'Sent at ' . $this->notified_at->format('Y-m-d H:i:s');
        }

        if ($this->notification_attempts > 0) {
            return "Attempted {$this->notification_attempts} time(s)";
        }

        return 'Not sent yet';
    }

    /**
     * Check if notification should be retried
     */
    public function shouldRetryNotification(): bool
    {
        return $this->status === 'failed' &&
            $this->notification_attempts < 3 &&
            $this->triggered_at->addHours(1)->isFuture();
    }

    /**
     * Get similar alerts (same rule, recent timeframe)
     */
    public function getSimilarAlertsAttribute()
    {
        return static::where('rule_id', $this->rule_id)
            ->where('id', '!=', $this->id)
            ->where('triggered_at', '>=', $this->triggered_at->subHours(24))
            ->orderBy('triggered_at', 'desc')
            ->limit(5)
            ->get();
    }
}