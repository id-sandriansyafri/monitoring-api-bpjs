<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('alert_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // "API Down", "High Latency", "High Error Rate"
            $table->string('condition'); // "consecutive_failures", "response_time", "error_rate", "status_code"
            $table->decimal('threshold', 10, 2); // Threshold value (e.g., 5000ms, 5 failures, 80%)
            $table->string('operator')->default('>='); // >=, <=, =, !=
            $table->integer('time_window')->default(300); // Time window in seconds (5 minutes default)
            $table->integer('min_requests')->default(5); // Minimum requests in time window
            $table->foreignId('endpoint_id')->nullable()->constrained('v_claim_endpoints')->onDelete('cascade');
            $table->json('notification_emails'); // Array of email addresses
            $table->boolean('is_active')->default(true); // Enable/disable rule
            $table->integer('cooldown_minutes')->default(15); // Cooldown before re-alerting
            $table->enum('severity', ['low', 'medium', 'high', 'critical'])->default('medium');
            $table->text('message_template')->nullable(); // Custom alert message template
            $table->boolean('auto_resolve')->default(true); // Auto resolve when condition clears
            $table->timestamps();

            // Indexes for performance
            $table->index(['is_active', 'condition']);
            $table->index(['endpoint_id', 'is_active']);
            $table->index('severity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('alert_rules');
    }
};