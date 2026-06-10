<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_paper_questions', function (Blueprint $table) {
            $table->unsignedBigInteger('question_version_id')->nullable()->after('question_id');
            $table->unsignedInteger('version_number')->default(1)->after('question_version_id');
            $table->boolean('version_locked')->default(false)->after('version_number');
            $table->timestamp('locked_at')->nullable()->after('version_locked');

            $table->foreign('question_version_id')
                ->references('id')
                ->on('question_versions')
                ->onDelete('set null');

            $table->index('question_version_id');
        });
    }

    public function down(): void
    {
        Schema::table('exam_paper_questions', function (Blueprint $table) {
            $table->dropForeign(['question_version_id']);
            $table->dropIndex(['question_version_id']);
            $table->dropColumn(['question_version_id', 'version_number', 'version_locked', 'locked_at']);
        });
    }
};
