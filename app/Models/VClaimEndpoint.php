<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;

class VClaimEndpoint extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'path',
        'method',
        'description',
        'is_active',
        'timeout',
        'retry_attempts',
        'headers',
        'sample_payload',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'timeout' => 'integer',
        'retry_attempts' => 'integer',
        'headers' => 'array',
        'sample_payload' => 'array',
    ];

    /**
     * Relationship: Endpoint has many API logs
     */
    public function apiLogs(): HasMany
    {
        return $this->hasMany(ApiLog::class, 'endpoint_id');
    }

    /**
     * Relationship: Endpoint has many alert rules
     */
    public function alertRules(): HasMany
    {
        return $this->hasMany(AlertRule::class, 'endpoint_id');
    }

    /**
     * Relationship: Endpoint has many alerts through alert rules
     */
    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class, 'endpoint_id');
    }

    /**
     * Scope: Only active endpoints
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope: Filter by HTTP method
     */
    public function scopeByMethod(Builder $query, string $method): Builder
    {
        return $query->where('method', $method);
    }

    /**
     * Get recent API logs (last 24 hours)
     */
    public function getRecentLogsAttribute()
    {
        return $this->apiLogs()
            ->where('created_at', '>=', now()->subDay())
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /**
     * Get success rate percentage for last 24 hours
     */
    public function getSuccessRateAttribute(): float
    {
        $totalLogs = $this->apiLogs()
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($totalLogs === 0) {
            return 0;
        }

        $successLogs = $this->apiLogs()
            ->where('created_at', '>=', now()->subDay())
            ->where('is_success', true)
            ->count();

        return round(($successLogs / $totalLogs) * 100, 2);
    }

    /**
     * Get average response time for last 24 hours (in ms)
     */
    public function getAverageResponseTimeAttribute(): float
    {
        return $this->apiLogs()
            ->where('created_at', '>=', now()->subDay())
            ->avg('response_time') ?? 0;
    }

    /**
     * Check if endpoint is currently healthy
     */
    public function getIsHealthyAttribute(): bool
    {
        // Get last 5 logs
        $recentLogs = $this->apiLogs()
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get();

        if ($recentLogs->count() === 0) {
            return true; // No data yet, assume healthy
        }

        // Consider healthy if at least 3 out of 5 recent requests are successful
        $successCount = $recentLogs->where('is_success', true)->count();
        return $successCount >= 3;
    }

    /**
     * Get full URL for this endpoint
     */
    public function getFullUrlAttribute(): string
    {
        $baseUrl = config('vclaim.base_url', 'https://apijkn-dev.bpjs-kesehatan.go.id/vclaim-rest-dev');
        return rtrim($baseUrl, '/') . '/' . ltrim($this->path, '/');
    }
}