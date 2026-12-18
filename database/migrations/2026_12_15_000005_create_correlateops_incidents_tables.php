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
        Schema::create('correlateops_incidents', static function (Blueprint $table) use ($collation): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('service', 128)->charset('utf8mb4')->collation($collation);
            $table->string('environment', 128)->charset('utf8mb4')->collation($collation);
            $table->foreignId('alert_id')->unique()->constrained('correlateops_alerts');
            $table->unsignedInteger('signal_count');
            $table->dateTime('first_seen', 6);
            $table->dateTime('last_seen', 6);
            $table->string('title', 120);
            $table->string('summary', 500);
            $table->string('severity', 16);
            $table->string('status', 20);
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->dateTime('declared_at', 6);
            $table->dateTime('acknowledged_at', 6)->nullable();
            $table->dateTime('updated_at', 6);
            $table->dateTime('finished_at', 6)->nullable();
            $table->foreignId('recovery_event_id')->nullable()->index()->constrained('correlateops_events')->nullOnDelete();
            // Retain the public reference with the recovery snapshot after the Event expires.
            $table->char('recovery_event_public_id', 32)->nullable();
            $table->string('recovery_kind', 32)->nullable();
            $table->dateTime('recovery_occurred_at', 6)->nullable();
            $table->string('recovery_release', 128)->nullable();
            $table->string('assessment', 500)->nullable();
            $table->index(['service', 'environment', 'updated_at'], 'correlateops_incident_scope');
        });
        Schema::create('correlateops_incident_timeline', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('incident_id')->constrained('correlateops_incidents')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->unique(['incident_id', 'version'], 'correlateops_timeline_version');
            // The actor reference survives revocation of a dashboard account.
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 24);
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->dateTime('recorded_at', 6);
        });
    }

    public function down(): void
    {
        Schema::drop('correlateops_incident_timeline');
        Schema::drop('correlateops_incidents');
    }
};
