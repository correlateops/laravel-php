<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlateops_evidence_windows', static function (Blueprint $table): void {
            $table->id();
            // The group exists before a signal and can outlive its rule definition.
            $table->char('group_key', 64)->unique();
            $table->unsignedBigInteger('ends_at');
        });
    }

    public function down(): void
    {
        Schema::drop('correlateops_evidence_windows');
    }
};
