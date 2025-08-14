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
        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('alert_rules')->onDelete('cascade');
            $table->foreignId('endpoint_id')->nullable()->constrained('v_claim_endpoints')->onDelete('cascade');
            $table->string('title'); // Alert title/subject
            $table->text('message'); // Alert message content
            $table->enum('status', ['triggered', 'sent', 'acknowledged', 'resolved', 'failed'])->default('triggered');
            $table->enum('severity', ['low', 'medium', 'high', 'critical'])->default('medium');
            $table->decimal('trigger_value', 10, 2)->nullable(); // The value that triggered the alert
            $table->json('context_data')->nullable(); // Additional context data (failed requests, etc.)
            $table->json('notification_emails')->nullable(); // Emails that were notified
            $table->timestamp('triggered_at'); // When the condition was first met
            $table->timestamp('notified_at')->nullable(); // When notification was sent
            $table->timestamp('acknowledged_at')->nullable(); // When someone acknowledged the alert
            $table->timestamp('resolved_at')->nullable(); // When the issue was resolved
            $table->string('acknowledged_by')->nullable(); // Who acknowledged the alert
            $table->text('resolution_note')->nullable(); // Resolution notes
            $table->integer('notification_attempts')->default(0); // How many times we tried to send
            $table->text('last_error')->nullable(); // Last notification error if any
            $table->timestamps();

            // Indexes for performance and filtering
            $table->index(['rule_id', 'status', 'created_at']);
            $table->index(['endpoint_id', 'status', 'created_at']);
            $table->index(['status', 'severity', 'created_at']);
            $table->index(['triggered_at', 'resolved_at']);
            $table->index('notified_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};