<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Scope identifiers are case-sensitive, even on case-insensitive hosts.
        $collation = match (Schema::getConnection()->getDriverName()) {
            'mysql', 'mariadb' => 'utf8mb4_bin',
            'sqlsrv' => 'Latin1_General_100_BIN2',
            default => null,
        };
        Schema::create('correlateops_signals', static function (Blueprint $table) use ($collation): void {
            $table->id();
            $table->char('group_key', 64)->unique();
            $table->string('type', 64);
            $table->unsignedSmallInteger('policy_version');
            $table->string('service', 128)->charset('utf8mb4')->collation($collation);
            $table->string('environment', 128)->charset('utf8mb4')->collation($collation);
            $table->string('fingerprint', 96);
            $table->dateTime('window_start');
            $table->dateTime('first_seen', 6);
            $table->dateTime('last_seen', 6);
            $table->unsignedInteger('occurrences');
            $table->string('severity', 16);
            $table->foreignId('sample_event_id')->index()->constrained('correlateops_events');
            $table->index(['service', 'environment', 'last_seen'], 'correlateops_signals_scope_time');
        });

        Schema::create('correlateops_signal_evidence', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_id')->constrained('correlateops_events')->cascadeOnDelete();
            $table->string('type', 64);
            $table->unsignedSmallInteger('policy_version');
            // Contributions exist before the third Event creates a Signal.
            $table->char('group_key', 64)->index();
            $table->foreignId('signal_id')->nullable()->constrained('correlateops_signals')->nullOnDelete();
            $table->unsignedInteger('signal_count')->nullable();
            $table->unique(['event_id', 'type', 'policy_version'], 'correlateops_evidence_event');
            $table->index(['signal_id', 'signal_count'], 'correlateops_evidence_snapshot');
        });
    }

    public function down(): void
    {
        Schema::drop('correlateops_signal_evidence');
        Schema::drop('correlateops_signals');
    }
};
