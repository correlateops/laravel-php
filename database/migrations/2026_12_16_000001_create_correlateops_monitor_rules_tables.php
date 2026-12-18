<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlateops_rule_monitors', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rule_id')->unique()->constrained('correlateops_alert_rules')->cascadeOnDelete();
            $table->json('definition');
            $table->unsignedBigInteger('cursor')->default(0);
            $table->unsignedBigInteger('started_at')->default(0);
            $table->unsignedBigInteger('checked_at')->default(0)->index();
            $table->unsignedBigInteger('last_activity')->default(0);
            $table->unsignedBigInteger('cooldown_until')->default(0);
            $table->unsignedBigInteger('loss_count')->nullable();
        });
        Schema::create('correlateops_channel_outbox', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('alert_id')->constrained('correlateops_alerts')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->char('destination', 64);
            $table->string('severity', 16);
            $table->unsignedInteger('occurrences');
            $table->string('state', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedBigInteger('available_at');
            $table->unsignedBigInteger('expires_at');
            $table->string('outcome', 32)->nullable();
            $table->unique(['alert_id', 'channel'], 'correlateops_channel_once');
            $table->index(['state', 'available_at'], 'correlateops_channel_due');
        });
    }

    public function down(): void
    {
        Schema::drop('correlateops_channel_outbox');
        Schema::drop('correlateops_rule_monitors');
    }
};
