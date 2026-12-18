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
        $db = Schema::getConnection();
        $sqlServer = $db->getDriverName() === 'sqlsrv';
        $collation = match ($db->getDriverName()) {
            'mysql', 'mariadb' => 'utf8mb4_bin',
            'sqlsrv' => 'Latin1_General_100_BIN2',
            default => null,
        };
        Schema::create('correlateops_alert_rules', static function (Blueprint $table) use ($collation): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('service', 128)->charset('utf8mb4')->collation($collation);
            $table->string('environment', 128)->charset('utf8mb4')->collation($collation);
            $table->string('name', 80);
            $table->string('minimum', 16);
            $table->string('severity', 16);
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by');
            $table->timestamps(6);
            $table->unique(['service', 'environment', 'name'], 'correlateops_rule_name');
        });
        Schema::create('correlateops_alerts', static function (Blueprint $table) use ($collation, $sqlServer): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('service', 128)->charset('utf8mb4')->collation($collation);
            $table->string('environment', 128)->charset('utf8mb4')->collation($collation);
            $table->foreignId('rule_id')->constrained('correlateops_alert_rules');
            $table->foreignId('signal_id')->constrained('correlateops_signals');
            $table->foreignId('sample_event_id')->index()->constrained('correlateops_events');
            $table->string('rule_name', 80);
            $table->string('severity', 16);
            $table->string('status', 16);
            $table->unsignedInteger('version');
            $table->unsignedInteger('signal_count');
            $table->dateTime('first_seen', 6);
            $table->dateTime('last_seen', 6);
            $table->dateTime('opened_at', 6);
            $table->unsignedBigInteger('acknowledged_by')->nullable();
            $table->dateTime('acknowledged_at', 6)->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->dateTime('resolved_at', 6)->nullable();
            $table->string('resolution', 32)->nullable();
            // NULL releases the unique slot while retaining the resolved record.
            $table->boolean('active')->nullable();
            if ($sqlServer) {
                $table->index('signal_id');
            } else {
                $table->unique(['signal_id', 'active', 'rule_id'], 'correlateops_active_alert');
            }
            $table->index(['service', 'environment', 'last_seen'], 'correlateops_alerts_scope');
            $table->index(['rule_id', 'active'], 'correlateops_alerts_rule');
        });
        if ($sqlServer) {
            // SQL Server includes NULLs in unique indexes. Only reserve slots for active alerts.
            $alerts = $db->getQueryGrammar()->wrapTable('correlateops_alerts');
            $db->statement("CREATE UNIQUE INDEX [correlateops_active_alert] ON {$alerts} ([signal_id], [rule_id]) WHERE [active] IS NOT NULL");
        }
        Schema::create('correlateops_alert_occurrences', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('alert_id')->constrained('correlateops_alerts')->cascadeOnDelete();
            $table->foreignId('rule_id')->constrained('correlateops_alert_rules');
            $table->unsignedInteger('rule_version');
            $table->string('rule_name', 80);
            $table->string('minimum', 16);
            $table->foreignId('signal_id')->index()->constrained('correlateops_signals');
            $table->unsignedInteger('signal_count');
            $table->string('signal_severity', 16);
            $table->string('severity', 16);
            $table->dateTime('recorded_at', 6);
            $table->unique(['rule_id', 'signal_id', 'signal_count'], 'correlateops_match_once');
            $table->index(['alert_id', 'signal_count'], 'correlateops_alert_matches');
        });
    }

    public function down(): void
    {
        Schema::drop('correlateops_alert_occurrences');
        Schema::drop('correlateops_alerts');
        Schema::drop('correlateops_alert_rules');
    }
};
