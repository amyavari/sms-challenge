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
        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('user_id')->constrained();
            $table->unsignedBigInteger('amount');
            $table->string('type');
            $table->uuid('chunk_id')->nullable();
            $table->timestamps();
        });
    }
};
