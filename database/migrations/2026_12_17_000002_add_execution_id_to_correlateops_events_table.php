<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $db = Schema::getConnection();
        $sqlite = $db->getDriverName() === 'sqlite';
        $collation = match ($db->getDriverName()) {
            'mysql', 'mariadb' => 'utf8mb4_bin',
            'sqlsrv' => 'Latin1_General_100_BIN2',
            default => null,
        };
        Schema::table('correlateops_events', static function (Blueprint $table) use ($collation, $sqlite): void {
            $table->string('execution_id', 34)->charset('utf8mb4')->collation($collation)->nullable();
            if (! $sqlite) {
                $table->index(['execution_id', 'occurred_at', 'id'], 'correlateops_events_execution');
            }
        });
        if ($sqlite) {
            // Existing rows have no execution. Including them skews SQLite's ANALYZE statistics.
            $table = $db->getQueryGrammar()->wrapTable('correlateops_events');
            $db->statement("CREATE INDEX correlateops_events_execution ON {$table} (execution_id, occurred_at, id) WHERE execution_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        Schema::table('correlateops_events', static function (Blueprint $table): void {
            $table->dropIndex('correlateops_events_execution');
            $table->dropColumn('execution_id');
        });
    }
};
