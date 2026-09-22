<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lets a session's topics be saved through the API at all.
 *
 * session_topics.id is a non-null uuid with no default, and AttachSessionTopics
 * assigns through sync(), which writes pivot rows directly and never fills a
 * key. Every call to PUT /instructor/sessions/{session}/topics therefore failed
 * on a not-null violation — which is why the rows only ever came from a seeder
 * writing the model, and why nothing in the frontend called the endpoint.
 *
 * Defaulted in the database, as smart_group_practice_exams and the two pivots
 * beside it already are.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE session_topics ALTER COLUMN id SET DEFAULT gen_random_uuid()');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE session_topics ALTER COLUMN id DROP DEFAULT');
    }
};
