<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;

class ApiLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'endpoint_id',
        'response_time',
        'status_code',
        'bpjs_status_code',
        'error_message',
        'request_headers',
        'request_payload',
        'response_headers',
        'response_body',
        'is_success',
        'user_agent',
        'ip_address',
    ];

    protected $casts = [
        'response_time' => 'integer',
        'status_code' => 'integer',
        'is_success' => 'boolean',
        'request_headers' => 'array',
        'request_payload' => 'array',
        'response_headers' => 'array',
        'response_body' => 'array',
    ];

    /**
     * Relationship: Log belongs to an endpoint
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(VClaimEndpoint::class, 'endpoint_id');
    }

    /**
     * Scope: Only successful requests
     */
    public function scopeSuccessful(Builder $query): Builder
    {
        return $query->where('is_success', true);
    }

    /**
     * Scope: Only failed requests
     */
    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('is_success', false);
    }

    /**
     * Scope: Filter by status code
     */
    public function scopeByStatusCode(Builder $query, int $statusCode): Builder
    {
        return $query->where('status_code', $statusCode);
    }

    /**
     * Scope: Filter by response time threshold
     */
    public function scopeSlowRequests(Builder $query, int $threshold = 5000): Builder
    {
        return $query->where('response_time', '>', $threshold);
    }

    /**
     * Scope: Recent logs within specified hours
     */
    public function scopeRecent(Builder $query, int $hours = 24): Builder
    {
        return $query->where('created_at', '>=', now()->subHours($hours));
    }

    /**
     * Scope: Logs within date range
     */
    public function scopeBetweenDates(Builder $query, Carbon $startDate, Carbon $endDate): Builder
    {
        return $query->whereBetween('created_at', [$startDate, $endDate]);
    }

    /**
     * Scope: Filter by endpoint
     */
    public function scopeForEndpoint(Builder $query, int $endpointId): Builder
    {
        return $query->where('endpoint_id', $endpointId);
    }

    /**
     * Get formatted response time
     */
    public function getFormattedResponseTimeAttribute(): string
    {
        if ($this->response_time < 1000) {
            return $this->response_time . 'ms';
        }

        return round($this->response_time / 1000, 2) . 's';
    }

    /**
     * Get status color for UI
     */
    public function getStatusColorAttribute(): string
    {
        if ($this->is_success) {
            return 'success';
        }

        return match (true) {
            $this->status_code >= 500 => 'danger',
            $this->status_code >= 400 => 'warning',
            default => 'secondary',
        };
    }

    /**
     * Get response time performance level
     */
    public function getPerformanceLevelAttribute(): string
    {
        return match (true) {
            $this->response_time <= 1000 => 'excellent',
            $this->response_time <= 3000 => 'good',
            $this->response_time <= 5000 => 'fair',
            default => 'poor',
        };
    }

    /**
     * Check if this is a BPJS authentication error
     */
    public function getIsBpjsAuthErrorAttribute(): bool
    {
        return in_array($this->bpjs_status_code, ['401', '403', 'invalid_signature']);
    }

    /**
     * Check if this is a BPJS server error
     */
    public function getIsBpjsServerErrorAttribute(): bool
    {
        return in_array($this->bpjs_status_code, ['500', '503', 'server_error']);
    }

    /**
     * Get clean error message for display
     */
    public function getCleanErrorMessageAttribute(): ?string
    {
        if (!$this->error_message) {
            return null;
        }

        // Remove sensitive information from error messages
        $cleanMessage = $this->error_message;

        // Remove potential sensitive data patterns
        $cleanMessage = preg_replace('/("password"|"secret"|"key"):\s*"[^"]*"/', '$1: "***"', $cleanMessage);
        $cleanMessage = preg_replace('/token["\s]*[:=]["\s]*[a-zA-Z0-9]+/', 'token: "***"', $cleanMessage);

        return $cleanMessage;
    }

    /**
     * Get BPJS status message
     */
    public function getBpjsStatusMessageAttribute(): ?string
    {
        if (!$this->bpjs_status_code) {
            return null;
        }

        return match ($this->bpjs_status_code) {
            '200' => 'Success',
            '201' => 'Data berhasil disimpan',
            '400' => 'Bad Request - Parameter tidak valid',
            '401' => 'Unauthorized - Signature tidak valid',
            '403' => 'Forbidden - Akses ditolak',
            '404' => 'Data tidak ditemukan',
            '500' => 'Internal Server Error',
            '503' => 'Service Unavailable',
            'invalid_signature' => 'Signature tidak valid',
            'server_error' => 'Error pada server BPJS',
            default => 'Unknown status: ' . $this->bpjs_status_code,
        };
    }

    /**
     * Scope: Get statistics for dashboard
     */
    public function scopeStats(Builder $query, int $hours = 24): array
    {
        $startTime = now()->subHours($hours);

        $logs = $query->where('created_at', '>=', $startTime)->get();

        return [
            'total_requests' => $logs->count(),
            'successful_requests' => $logs->where('is_success', true)->count(),
            'failed_requests' => $logs->where('is_success', false)->count(),
            'average_response_time' => $logs->avg('response_time') ?? 0,
            'success_rate' => $logs->count() > 0 ? round(($logs->where('is_success', true)->count() / $logs->count()) * 100, 2) : 0,
        ];
    }
}