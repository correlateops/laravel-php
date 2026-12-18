<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlateops_incident_reviews', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('incident_id')->unique()->constrained('correlateops_incidents')->cascadeOnDelete();
            $table->unsignedInteger('incident_version');
            $table->dateTime('resolved_at', 6);
            $table->dateTime('closed_at', 6);
            // Keep historical admin references even after dashboard access is revoked.
            $table->unsignedBigInteger('reviewer_id');
            $table->string('root_cause', 500);
            $table->string('lessons', 500);
            $table->string('blocking_assessment', 500);
            $table->string('follow_up', 16);
            $table->string('follow_up_summary', 500);
            $table->unsignedBigInteger('follow_up_owner_id')->nullable();
            $table->string('reference', 120)->nullable();
        });
    }

    public function down(): void
    {
        // Restore the last state understood by hosts with only the Incidents migration.
        $db = Schema::getConnection();
        $db->transaction(static function () use ($db): void {
            $reviews = $db->table('correlateops_incident_reviews')->select('incident_id', 'incident_version', 'resolved_at');
            foreach ($reviews->lazyById(100, 'incident_id') as $review) {
                $db->table('correlateops_incident_timeline')->where('incident_id', $review->incident_id)
                    ->where('version', $review->incident_version)->where('action', 'close')->delete();
                $db->table('correlateops_incidents')->where('id', $review->incident_id)->where('status', 'closed')
                    ->update([
                        'status' => 'resolved', 'finished_at' => $review->resolved_at,
                        'updated_at' => $review->resolved_at, 'version' => $review->incident_version - 1,
                    ]);
            }
        });

        // MySQL and MariaDB implicitly commit when dropping a table.
        Schema::drop('correlateops_incident_reviews');
    }
};
