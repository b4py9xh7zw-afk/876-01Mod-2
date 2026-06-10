<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QuestionVersion extends Model
{
    use HasFactory;

    protected $fillable = [
        'question_id',
        'version_number',
        'category_id',
        'type',
        'title',
        'options',
        'answer',
        'analysis',
        'difficulty',
        'score',
        'created_by',
        'change_reason',
    ];

    protected $casts = [
        'question_id' => 'integer',
        'version_number' => 'integer',
        'category_id' => 'integer',
        'type' => 'string',
        'options' => 'array',
        'difficulty' => 'integer',
        'score' => 'decimal:2',
        'created_by' => 'integer',
    ];

    public function question()
    {
        return $this->belongsTo(Question::class, 'question_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function examPaperQuestions()
    {
        return $this->hasMany(ExamPaperQuestion::class, 'question_version_id');
    }

    public function examRecordAnswers()
    {
        return $this->hasMany(ExamRecordAnswer::class, 'question_version_id');
    }

    public function versionLabel(): string
    {
        return 'v' . $this->version_number;
    }
}
