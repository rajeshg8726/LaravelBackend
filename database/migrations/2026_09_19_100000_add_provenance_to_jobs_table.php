<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores where a job posting actually came from, so legitimacy can be proven
 * rather than estimated.
 *
 * Every scraped job already carries this signal inside `joblink` (an official
 * Greenhouse/Lever/Ashby board URL, or the company's own careers domain) but we
 * were discarding it. Same for the years-of-experience the scraper parses out of
 * the description and then throws away.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('jobs', function (Blueprint $table) {
            // 'greenhouse' | 'lever' | 'ashby' | 'workday' | ... | 'company_site' | 'unknown'
            $table->string('ats_source', 40)->nullable()->after('joblink');

            // 'ats_verified' | 'company_domain' | 'unverified'
            $table->string('verification_tier', 24)->default('unverified')->after('ats_source');

            // Max years of experience demanded by the JD. NULL = none stated.
            $table->unsignedSmallInteger('experience_years_required')->nullable()->after('verification_tier');

            // True when the posting demands no prior professional experience.
            $table->boolean('is_fresher_friendly')->default(false)->after('experience_years_required');

            $table->index('verification_tier');
            $table->index('is_fresher_friendly');
        });
    }

    public function down()
    {
        Schema::table('jobs', function (Blueprint $table) {
            $table->dropIndex(['verification_tier']);
            $table->dropIndex(['is_fresher_friendly']);
            $table->dropColumn([
                'ats_source',
                'verification_tier',
                'experience_years_required',
                'is_fresher_friendly',
            ]);
        });
    }
};
