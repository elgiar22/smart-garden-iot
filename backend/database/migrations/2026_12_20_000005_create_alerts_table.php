<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('telemetry_reading_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 48);
            $table->string('severity', 16);
            $table->string('status', 20)->default('active');
            $table->string('source', 24)->default('backend');
            $table->string('fingerprint', 80);
            $table->string('title', 160);
            $table->text('message');
            $table->decimal('metric_value', 8, 2)->nullable();
            $table->json('notified_channels')->nullable();
            $table->boolean('is_synthetic')->default(false);
            $table->dateTime('triggered_at');
            $table->dateTime('last_seen_at')->nullable();
            $table->unsignedInteger('occurrence_count')->default(1);
            $table->dateTime('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'status', 'triggered_at']);
            $table->index(['device_id', 'fingerprint', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
    }
};
