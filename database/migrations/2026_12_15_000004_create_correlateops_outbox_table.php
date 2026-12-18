<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlateops_outbox', static function (Blueprint $table): void {
            $table->id();
            // One opening notification per Alert, including across detector replays.
            $table->foreignId('alert_id')->unique()->constrained('correlateops_alerts')->cascadeOnDelete();
            $table->char('destination', 64);
            $table->string('severity', 16);
            $table->unsignedInteger('occurrences');
            $table->string('state', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedBigInteger('available_at');
            $table->unsignedBigInteger('expires_at');
            $table->string('outcome', 32)->nullable();
            $table->index(['state', 'available_at'], 'correlateops_outbox_due');
        });
    }

    public function down(): void
    {
        Schema::drop('correlateops_outbox');
    }
};
