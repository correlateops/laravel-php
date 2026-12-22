<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlateops_settings', static function (Blueprint $table): void {
            $table->id();
            $table->char('scope_key', 64)->unique();
            $table->char('revision', 32);
            $table->text('payload');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('correlateops_settings');
    }
};
