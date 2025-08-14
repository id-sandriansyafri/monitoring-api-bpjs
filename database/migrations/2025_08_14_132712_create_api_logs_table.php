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
        Schema::create('api_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('endpoint_id')->constrained('v_claim_endpoints')->onDelete('cascade');
            $table->integer('response_time'); // Response time in milliseconds
            $table->integer('status_code'); // HTTP status code (200, 404, 500, etc.)
            $table->string('bpjs_status_code')->nullable(); // BPJS specific status code
            $table->text('error_message')->nullable(); // Error message if any
            $table->json('request_headers')->nullable(); // Request headers sent
            $table->json('request_payload')->nullable(); // Request body/payload
            $table->json('response_headers')->nullable(); // Response headers received
            $table->json('response_body')->nullable(); // Response body received
            $table->boolean('is_success')->default(false); // Quick success/failure flag
            $table->string('user_agent')->nullable(); // User agent used
            $table->ipAddress('ip_address')->nullable(); // IP address of request
            $table->timestamps();

            // Indexes for better query performance
            $table->index(['endpoint_id', 'created_at']);
            $table->index(['status_code', 'created_at']);
            $table->index(['is_success', 'created_at']);
            $table->index(['response_time', 'created_at']);
            $table->index('bpjs_status_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('api_logs');
    }
};