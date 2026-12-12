<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records whether a posting is genuinely open to applicants anywhere.
 *
 * The site previously had only the free-text `location` string, so "Remote"
 * and "Remote — US only" were indistinguishable. Candidates could not filter
 * to roles they are actually eligible for, which is the same wasted-effort
 * problem the fresher-friendly flag was added to solve.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('jobs', function (Blueprint $table) {
            // 'remote_global' | 'remote_restricted' | 'onsite'
            $table->string('work_mode', 24)->default('onsite')->after('location');

            // Which country/region a restricted remote role is limited to.
            // NULL for global remote and for on-site roles.
            $table->string('remote_restriction', 60)->nullable()->after('work_mode');

            $table->index('work_mode');
        });
    }

    public function down()
    {
        Schema::table('jobs', function (Blueprint $table) {
            $table->dropIndex(['work_mode']);
            $table->dropColumn(['work_mode', 'remote_restriction']);
        });
    }
};
