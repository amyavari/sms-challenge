<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS timescaledb');

        Schema::create('messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('user_id')->constrained();
            $table->foreignUuid('batch_id')->constrained();
            $table->string('recipient');
            $table->string('type');
            $table->string('status');
            $table->timestamp('expires_at')->nullable();
            $table->uuid('chunk_id')->nullable();
            $table->string('failed_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->primary(['id', 'created_at']);

            $table->index(['batch_id', 'created_at', 'id']);
            $table->index(['batch_id', 'status', 'id']);
            $table->index(['type', 'status', 'created_at', 'id']);
            $table->index('chunk_id');
        });

        DB::statement("
            SELECT create_hypertable(
                'messages',
                'created_at',
                chunk_time_interval => INTERVAL '1 day',
                create_default_indexes => false
            )
        ");
    }
};
