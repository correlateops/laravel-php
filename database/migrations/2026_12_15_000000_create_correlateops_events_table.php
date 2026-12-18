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
        Schema::create('correlateops_events', static function (Blueprint $table) use ($collation): void {
            $table->id();
            $table->char('event_id', 32)->unique();
            $table->string('schema_version', 16);
            $table->string('event_type', 64);
            $table->string('kind', 32);
            $table->string('fingerprint', 96)->nullable();
            $table->string('severity', 32)->nullable();
            $table->string('service', 128)->charset('utf8mb4')->collation($collation);
            $table->string('environment', 128)->charset('utf8mb4')->collation($collation);
            $table->string('release', 128)->nullable();
            $table->json('attributes');
            $table->json('payload');
            $table->dateTime('occurred_at', 6)->index();
            $table->index(['service', 'environment', 'occurred_at'], 'correlateops_events_scope_time');
            $table->index(['service', 'environment', 'kind', 'schema_version', 'id'], 'correlateops_events_monitor_cursor');
            $table->index(['fingerprint', 'occurred_at']);
            $table->index(['kind', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::drop('correlateops_events');
    }
};
