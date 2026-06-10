<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    use HasFactory;

    protected $fillable = [
        'category_id',
        'type',
        'title',
        'options',
        'answer',
        'analysis',
        'difficulty',
        'score',
        'created_by',
        'status',
    ];

    protected $casts = [
        'category_id' => 'integer',
        'type' => 'string',
        'options' => 'array',
        'difficulty' => 'integer',
        'score' => 'decimal:2',
        'created_by' => 'integer',
        'status' => 'boolean',
    ];

    public const TYPE_SINGLE_CHOICE = 'single_choice';
    public const TYPE_MULTIPLE_CHOICE = 'multiple_choice';
    public const TYPE_TRUE_FALSE = 'true_false';
    public const TYPE_FILL_BLANK = 'fill_blank';
    public const TYPE_ESSAY = 'essay';

    public const TYPES = [
        self::TYPE_SINGLE_CHOICE,
        self::TYPE_MULTIPLE_CHOICE,
        self::TYPE_TRUE_FALSE,
        self::TYPE_FILL_BLANK,
        self::TYPE_ESSAY,
    ];

    public const DIFFICULTY_EASY = 1;
    public const DIFFICULTY_MEDIUM = 2;
    public const DIFFICULTY_HARD = 3;

    public const DIFFICULTIES = [
        self::DIFFICULTY_EASY => '简单',
        self::DIFFICULTY_MEDIUM => '中等',
        self::DIFFICULTY_HARD => '困难',
    ];

    protected static function booted()
    {
        static::created(function ($question) {
            $question->createInitialVersion();
        });
    }

    public function category()
    {
        return $this->belongsTo(QuestionCategory::class, 'category_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function examPapers()
    {
        return $this->belongsToMany(ExamPaper::class, 'exam_paper_questions')
            ->using(ExamPaperQuestion::class)
            ->withPivot('id', 'sort_order', 'score', 'question_version_id', 'version_number', 'version_locked', 'locked_at');
    }

    public function versions()
    {
        return $this->hasMany(QuestionVersion::class, 'question_id')
            ->orderBy('version_number', 'desc');
    }

    public function latestVersion()
    {
        return $this->hasOne(QuestionVersion::class, 'question_id')
            ->orderBy('version_number', 'desc');
    }

    public function getCurrentVersionNumberAttribute(): int
    {
        return $this->versions()->max('version_number') ?? 0;
    }

    public function getLatestVersionAttribute()
    {
        return $this->latestVersion;
    }

    public function getVersionByNumber(int $versionNumber)
    {
        return $this->versions()->where('version_number', $versionNumber)->first();
    }

    public function createInitialVersion(): ?QuestionVersion
    {
        if ($this->versions()->count() > 0) {
            return null;
        }

        return QuestionVersion::create([
            'question_id' => $this->id,
            'version_number' => 1,
            'category_id' => $this->category_id,
            'type' => $this->type,
            'title' => $this->title,
            'options' => $this->options,
            'answer' => $this->answer,
            'analysis' => $this->analysis,
            'difficulty' => $this->difficulty,
            'score' => $this->score,
            'created_by' => $this->created_by,
            'change_reason' => '初始版本',
        ]);
    }

    public function createNewVersion(?int $userId = null, ?string $changeReason = null): QuestionVersion
    {
        $nextVersion = $this->current_version_number + 1;

        return QuestionVersion::create([
            'question_id' => $this->id,
            'version_number' => $nextVersion,
            'category_id' => $this->category_id,
            'type' => $this->type,
            'title' => $this->title,
            'options' => $this->options,
            'answer' => $this->answer,
            'analysis' => $this->analysis,
            'difficulty' => $this->difficulty,
            'score' => $this->score,
            'created_by' => $userId ?? $this->created_by,
            'change_reason' => $changeReason,
        ]);
    }

    public function getAffectedExamPapers()
    {
        return ExamPaper::whereHas('questions', function ($query) {
            $query->where('questions.id', $this->id);
        })->with('examRecords')
            ->get();
    }

    public function getAffectedExamRecords()
    {
        return ExamRecord::whereHas('answers', function ($query) {
            $query->where('question_id', $this->id);
        })->with(['user', 'examPaper'])
            ->get();
    }

    public function hasVersionChanges(array $newData): bool
    {
        $versionableFields = ['category_id', 'type', 'title', 'options', 'answer', 'analysis', 'difficulty', 'score'];
        
        foreach ($versionableFields as $field) {
            if (array_key_exists($field, $newData)) {
                if ($field === 'options') {
                    if (json_encode($this->$field) !== json_encode($newData[$field])) {
                        return true;
                    }
                } else {
                    if ($this->$field != $newData[$field]) {
                        return true;
                    }
                }
            }
        }
        
        return false;
    }
}
