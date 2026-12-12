<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crowdsourced per-company interview intelligence.
 *
 * User research finding (the highest-value one): candidates who DO get
 * shortlisted still lose, because every company screens for something
 * different — "one interview would focus entirely on how clearly I
 * communicated, the next would grill me on core technical fundamentals,
 * and another expected me to be an AI-powered, fast-executing machine".
 *
 * No public dataset answers "what does company X actually test, in what
 * order". But our own users walk through those loops every week. Each row
 * here is one round that one user actually sat, logged from their tracker.
 * Aggregate enough of them and we can tell the next candidate what to expect.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('interview_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->foreignId('application_id')
                ->constrained('application_tracker')
                ->onDelete('cascade');

            // Normalised lowercase company key so "Zoho", "zoho " and "ZOHO"
            // aggregate together. Display name kept separately.
            $table->string('company_key', 150)->index();
            $table->string('company_name', 150);
            $table->string('job_title', 255)->nullable();

            // 1-based position in the loop.
            $table->unsignedTinyInteger('round_number');

            // 'oa' | 'dsa' | 'system_design' | 'project_deep_dive' | 'fundamentals'
            // | 'behavioural' | 'hiring_manager' | 'hr' | 'aptitude' | 'take_home' | 'other'
            $table->string('round_type', 32);

            // 'passed' | 'failed' | 'pending' | 'withdrew'
            $table->string('outcome', 16)->default('pending');

            $table->unsignedTinyInteger('difficulty')->nullable(); // 1-5, candidate reported
            $table->text('topics')->nullable();                    // free text, what was asked
            $table->text('notes')->nullable();

            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();

            $table->index(['company_key', 'round_number']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('interview_rounds');
    }
};
