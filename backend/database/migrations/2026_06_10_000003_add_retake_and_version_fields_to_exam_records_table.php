<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_records', function (Blueprint $table) {
            $table->boolean('is_retake')->default(false)->after('status');
            $table->unsignedBigInteger('parent_record_id')->nullable()->after('is_retake');
            $table->string('version_mode')->default('locked')->after('parent_record_id');

            $table->foreign('parent_record_id')
                ->references('id')
                ->on('exam_records')
                ->onDelete('set null');

            $table->index('parent_record_id');
            $table->index('is_retake');
        });
    }

    public function down(): void
    {
        Schema::table('exam_records', function (Blueprint $table) {
            $table->dropForeign(['parent_record_id']);
            $table->dropIndex(['parent_record_id', 'is_retake']);
            $table->dropColumn(['is_retake', 'parent_record_id', 'version_mode']);
        });
    }
};
