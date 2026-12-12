<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Measured skill demand, computed from the job descriptions we actually hold.
 *
 * The frontend previously shipped hand-authored percentages rendered as facts
 * ("Appears in 92% of backend developer requisitions"). Nobody measured that.
 * For a product whose entire pitch is evidence over vibes, and whose sharpest
 * users are the ones most likely to notice, that was the biggest credibility
 * risk in the codebase.
 *
 * This table holds the real figure alongside the sample it came from, so every
 * number displayed can carry its own denominator.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('skill_prevalence', function (Blueprint $table) {
            $table->id();

            // Matches TARGET_ROLES[].id in lib/marketMatrix.ts
            $table->string('role_id', 60)->index();
            // Matches the skill's `name` within that role
            $table->string('skill_name', 150);

            // How many postings in the sample mentioned this skill, and how
            // large that sample was. Both stored so the UI can show the honest
            // "7 of 31 postings" rather than a bare percentage.
            $table->unsignedInteger('matched_postings')->default(0);
            $table->unsignedInteger('sample_size')->default(0);
            $table->unsignedTinyInteger('prevalence')->default(0);

            $table->timestamp('computed_at')->nullable();
            $table->timestamps();

            $table->unique(['role_id', 'skill_name']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('skill_prevalence');
    }
};
