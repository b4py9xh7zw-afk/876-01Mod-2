<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\Pivot;

class ExamPaperQuestion extends Pivot
{
    use HasFactory;

    protected $table = 'exam_paper_questions';

    protected $fillable = [
        'exam_paper_id',
        'question_id',
        'question_version_id',
        'version_number',
        'version_locked',
        'locked_at',
        'sort_order',
        'score',
    ];

    protected $casts = [
        'exam_paper_id' => 'integer',
        'question_id' => 'integer',
        'question_version_id' => 'integer',
        'version_number' => 'integer',
        'version_locked' => 'boolean',
        'locked_at' => 'datetime',
        'sort_order' => 'integer',
        'score' => 'decimal:2',
    ];

    public function examPaper()
    {
        return $this->belongsTo(ExamPaper::class, 'exam_paper_id');
    }

    public function question()
    {
        return $this->belongsTo(Question::class, 'question_id');
    }

    public function questionVersion()
    {
        return $this->belongsTo(QuestionVersion::class, 'question_version_id');
    }

    public function lockVersion()
    {
        $this->update([
            'version_locked' => true,
            'locked_at' => now(),
        ]);
    }
}
