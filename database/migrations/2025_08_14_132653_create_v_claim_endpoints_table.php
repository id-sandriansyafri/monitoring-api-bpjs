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
        Schema::create('v_claim_endpoints', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // "Rujukan Insert", "SEP Get", etc.
            $table->string('path'); // "/rujukan/insert", "/sep/2.0/get"
            $table->string('method')->default('POST'); // GET, POST, PUT, DELETE
            $table->text('description')->nullable(); // Deskripsi endpoint
            $table->boolean('is_active')->default(true); // Status monitoring
            $table->integer('timeout')->default(30); // Timeout in seconds
            $table->integer('retry_attempts')->default(3); // Max retry attempts
            $table->json('headers')->nullable(); // Custom headers if needed
            $table->json('sample_payload')->nullable(); // Sample request payload
            $table->timestamps();

            // Indexes for better performance
            $table->index(['is_active', 'created_at']);
            $table->index('method');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('v_claim_endpoints');
    }
};