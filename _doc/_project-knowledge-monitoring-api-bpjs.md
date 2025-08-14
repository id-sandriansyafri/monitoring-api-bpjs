# BPJS VClaim API Monitor - Project Knowledge

## Project Overview

**Project Name**: BPJS VClaim API Monitor  
**Type**: Open Source Laravel Application  
**Purpose**: Monitoring tool untuk kesehatan dan performa API BPJS VClaim  
**Target**: Rumah Sakit dan Faskes yang menggunakan bridging BPJS  
**License**: MIT License  

## Tech Stack

### Core Framework
- **PHP**: 8.2+
- **Laravel**: 11.x
- **Database**: MySQL 8.0+
- **Queue**: Database Queue
- **Cache**: File/Database Cache

### UI & Admin Panel
- **Filament**: v3.x (Admin Panel)
- **Livewire**: 3.x (Real-time UI)
- **Alpine.js**: Included with Filament
- **TailwindCSS**: Included with Filament

### Key Dependencies

```json
{
    "guzzlehttp/guzzle": "^7.8",
    "spatie/laravel-activitylog": "^4.0",
    "spatie/laravel-health": "^1.0",
    "spatie/laravel-http-logger": "^3.0",
    "filament/filament": "^3.0",
    "laravel/framework": "^11.0"
}
```

## Features Breakdown

### 1. Core Monitoring Features

#### VClaim API Endpoints
- **Authentication**: Token validation
- **Rujukan**: Insert, Update, Delete, Get operations
- **SEP**: Insert, Update, Delete, Get operations  
- **Klaim**: Insert, Get Status operations
- **Referensi**: Diagnosa, Poli, Faskes data

#### Metrics Collection
- Response time per endpoint
- Success/failure rate tracking
- HTTP status codes monitoring
- BPJS-specific error codes
- API call frequency analysis

### 2. Dashboard & Visualization

#### Main Dashboard (Filament Widgets)
- **Health Status Widget**: Overall API status indicator
- **Response Time Chart**: Real-time performance graph
- **Success Rate Stats**: 24h, 7d, 30d success rates
- **Error Rate Trends**: Error frequency over time
- **Endpoint Status Table**: Per-endpoint health summary

#### Detailed Pages
- **Endpoint Performance**: Historical data per endpoint
- **Error Logs**: Detailed error tracking with filters
- **API Call History**: Complete audit trail
- **System Health**: Overall application status

### 3. Alerting System

#### Alert Conditions
- **API Down**: Consecutive failures threshold
- **High Latency**: Response time > configured limit
- **High Error Rate**: Error percentage > threshold
- **Auth Failure**: Login/token issues
- **Custom Rules**: User-defined conditions

#### Notification Methods
- **Email Alerts**: SMTP-based notifications
- **Alert Templates**: Down, Recovery, Degraded status
- **Report Summaries**: Daily/Weekly email reports

### 4. Configuration Management

#### BPJS Settings
- VClaim base URL configuration
- Credentials management (encrypted)
- Timeout and retry settings
- Monitoring interval configuration

#### Alert Configuration
- Notification recipients list
- Threshold value settings
- Alert escalation rules
- Monitoring schedule setup

## Technical Architecture

### Project Structure
```
app/
├── Models/
│   ├── VClaimEndpoint.php
│   ├── ApiLog.php
│   ├── Alert.php
│   └── AlertRule.php
├── Jobs/
│   ├── VClaimHealthCheckJob.php
│   ├── MetricsAggregationJob.php
│   └── AlertNotificationJob.php
├── Services/
│   ├── VClaimApiService.php
│   ├── AlertService.php
│   └── MetricsService.php
├── Filament/
│   ├── Resources/
│   ├── Widgets/
│   └── Pages/
└── Console/Commands/
    ├── TestVClaimConnection.php
    └── CleanupOldLogs.php
```

### Database Schema

#### Key Tables
```sql
-- VClaim endpoints definition
vclaim_endpoints (id, name, url, method, is_active, created_at, updated_at)

-- API monitoring logs
api_logs (id, endpoint_id, response_time, status_code, error_message, created_at)

-- Alert history
alerts (id, rule_id, endpoint_id, message, status, notified_at, resolved_at)

-- Alert configuration rules  
alert_rules (id, name, condition, threshold, notification_emails, is_active)

-- System settings
system_settings (key, value, type, description)
```

### Background Jobs

#### Scheduled Jobs
- **VClaimHealthCheckJob**: Every 5-15 minutes
- **MetricsAggregationJob**: Hourly statistics
- **AlertNotificationJob**: Real-time alerts
- **CleanupOldDataJob**: Daily cleanup

#### Job Configuration
```php
// config/queue.php
'default' => 'database',
'connections' => [
    'database' => [
        'driver' => 'database',
        'table' => 'jobs',
        'queue' => 'default',
        'retry_after' => 90,
    ],
]
```

## Configuration

### Environment Variables
```env
# BPJS VClaim Configuration
VCLAIM_BASE_URL=https://apijkn-dev.bpjs-kesehatan.go.id/vclaim-rest-dev/
VCLAIM_CONS_ID=your_consumer_id
VCLAIM_SECRET_KEY=your_secret_key
VCLAIM_USER_KEY=your_user_key

# Monitoring Settings
MONITOR_INTERVAL=300
RESPONSE_TIMEOUT=30
MAX_RETRY_ATTEMPTS=3

# Alert Settings
ALERT_EMAIL_FROM=monitor@yourhos​pital.com
ALERT_EMAIL_TO=admin@yourhospital.com
```

### System Settings (Database)
- `monitoring_enabled`: Enable/disable monitoring
- `alert_thresholds`: JSON configuration for alert rules
- `retention_days`: Data retention period
- `notification_settings`: Email templates and recipients

## Error Handling Strategy

### BPJS-Specific Errors
- **Authentication Errors**: Token expired, invalid credentials
- **Rate Limiting**: API quota exceeded
- **Service Unavailable**: BPJS server maintenance
- **Validation Errors**: Invalid request parameters

### Application Error Handling
- **Connection Timeouts**: Retry mechanism
- **Database Errors**: Graceful degradation
- **Job Failures**: Automatic retry with backoff

## Performance Considerations

### Database Optimization
```sql
-- Indexes for better query performance
CREATE INDEX idx_api_logs_endpoint_created ON api_logs(endpoint_id, created_at);
CREATE INDEX idx_api_logs_status_created ON api_logs(status_code, created_at);
CREATE INDEX idx_alerts_status_created ON alerts(status, created_at);
```

### Data Management
- **Log Retention**: 90 days default
- **Data Archival**: Monthly archive to separate tables
- **Performance Monitoring**: Query optimization tracking

## Security Measures

### Credential Protection
- Environment variable encryption
- Database credential hashing
- API key masking in logs
- Secure configuration storage

### Access Control
- Basic authentication for admin panel
- IP whitelist configuration (optional)
- Activity logging for admin actions

## Installation & Deployment

### System Requirements
- PHP 8.2+
- MySQL 8.0+
- Composer 2.x
- Web server (Apache/Nginx)

### Installation Steps
```bash
# Clone repository
git clone https://github.com/yourrepo/bpjs-vclaim-monitor.git
cd bpjs-vclaim-monitor

# Install dependencies
composer install

# Environment setup
cp .env.example .env
php artisan key:generate

# Database setup
php artisan migrate
php artisan db:seed

# Queue worker (production)
php artisan queue:work --daemon
```

## Development Guidelines

### Code Standards
- PSR-12 coding standards
- Laravel best practices
- Comprehensive commenting
- Unit test coverage

### Testing Strategy
- **Feature Tests**: API monitoring functionality
- **Unit Tests**: Service classes and helpers
- **Browser Tests**: Dashboard functionality
- **Mock Data**: BPJS API response simulation

## Open Source Considerations

### Documentation
- README.md with installation guide
- API documentation
- Configuration examples
- Troubleshooting guide

### Community
- Issue templates
- Contributing guidelines
- Code of conduct
- Release changelog

### Sample Data
- Dummy BPJS endpoints
- Test configurations
- Sample alert rules
- Mock API responses

## Future Enhancements

### Planned Features
- Multi-tenant support
- API rate limiting dashboard
- Custom report builder
- Integration with other BPJS APIs (Aplicare, PCare)
- Mobile responsive dashboard
- Webhook notifications
- Grafana integration

### Technical Debt
- Performance optimization
- Code refactoring
- Security audit
- Scalability improvements

---

**Project Timeline**: 2-4 weeks development  
**Team Size**: 1-2 developers  
**Complexity**: Medium  
**Maintenance**: Low to Medium