<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained();
            $table->string('reference');
            $table->string('type');
            $table->string('text');
            $table->integer('recipients_count');
            $table->unsignedBigInteger('total_cost');
            $table->timestamps();

            $table->unique(['user_id', 'reference']);
            $table->index(['user_id', 'created_at', 'id']);
        });
    }
};
