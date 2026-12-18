<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlateops_detection_scopes', static function (Blueprint $table): void {
            $table->id();
            $table->char('scope_key', 64)->unique();
            $table->unsignedBigInteger('checked_at');
        });
        Schema::create('correlateops_detection_failures', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('correlateops_events')->cascadeOnDelete();
            $table->string('reason', 16);
            $table->unsignedBigInteger('checked_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('correlateops_detection_failures');
        Schema::dropIfExists('correlateops_detection_scopes');
    }
};
