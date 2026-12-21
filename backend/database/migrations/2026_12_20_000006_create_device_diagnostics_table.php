<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_diagnostics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('level', 16)->default('info');
            $table->string('code', 64);
            $table->text('message');
            $table->json('context')->nullable();
            $table->dateTime('occurred_at')->nullable();
            $table->string('timestamp_status', 20)->default('verified');
            $table->dateTime('received_at');
            $table->boolean('is_synthetic')->default(false);

            $table->index(['device_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_diagnostics');
    }
};
