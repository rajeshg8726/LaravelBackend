<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns the tracker from a list into a feedback loop.
 *
 * User research finding: the loudest complaint was the absence of any signal
 * after applying ("rejected without any solid reason", "lack of feedback after
 * assessments makes it harder to improve"). Silence is the most common outcome
 * and the old enum had no way to record it — everything stayed 'applied'
 * forever, so no pattern could ever be computed.
 */
return new class extends Migration
{
    public function up()
    {
        // 'ghosted' = applied, no response, silence past the threshold. This is
        // an outcome in its own right, not a pending application.
        // Raw ALTER because modifying an ENUM through the schema builder needs
        // doctrine/dbal, which this project does not install.
        DB::statement("ALTER TABLE application_tracker MODIFY COLUMN status
            ENUM('applied','interviewing','offered','rejected','ghosted') NOT NULL DEFAULT 'applied'");

        Schema::table('application_tracker', function (Blueprint $table) {
            // How far they actually got before it ended. This is the axis the
            // autopsy reports on: dying at screening is a resume problem,
            // dying at round 3 is an interview problem. Completely different fix.
            $table->string('rejection_stage', 32)->nullable()->after('status');

            // Where the application came from, so we can compare channels
            // (our board vs LinkedIn vs referral) on response rate.
            $table->string('source', 40)->nullable()->after('rejection_stage');

            // Links back to our own listing when they applied through us.
            $table->unsignedBigInteger('job_id')->nullable()->after('source');

            // First time the company responded at all. NULL + an old applied_at
            // is what makes an application 'ghosted'.
            $table->timestamp('first_response_at')->nullable()->after('applied_at');

            $table->index(['user_id', 'status']);
            $table->index('job_id');
        });
    }

    public function down()
    {
        Schema::table('application_tracker', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'status']);
            $table->dropIndex(['job_id']);
            $table->dropColumn([
                'rejection_stage',
                'source',
                'job_id',
                'first_response_at',
            ]);
        });

        DB::statement("UPDATE application_tracker SET status = 'rejected' WHERE status = 'ghosted'");
        DB::statement("ALTER TABLE application_tracker MODIFY COLUMN status
            ENUM('applied','interviewing','offered','rejected') NOT NULL DEFAULT 'applied'");
    }
};
