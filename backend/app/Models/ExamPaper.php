<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExamPaper extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'total_score',
        'total_time',
        'question_count',
        'type',
        'created_by',
        'status',
    ];

    protected $casts = [
        'total_score' => 'decimal:2',
        'total_time' => 'integer',
        'question_count' => 'integer',
        'type' => 'string',
        'created_by' => 'integer',
        'status' => 'boolean',
    ];

    public const TYPE_FIXED = 'fixed';
    public const TYPE_RANDOM = 'random';

    public const TYPES = [
        self::TYPE_FIXED => '固定题目',
        self::TYPE_RANDOM => '随机抽题',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function questions()
    {
        return $this->belongsToMany(Question::class, 'exam_paper_questions')
            ->using(ExamPaperQuestion::class)
            ->withPivot('id', 'sort_order', 'score', 'question_version_id', 'version_number', 'version_locked', 'locked_at')
            ->orderBy('exam_paper_questions.sort_order');
    }

    public function examPaperQuestions()
    {
        return $this->hasMany(ExamPaperQuestion::class, 'exam_paper_id')
            ->orderBy('sort_order');
    }

    public function examRecords()
    {
        return $this->hasMany(ExamRecord::class, 'exam_paper_id');
    }

    public function updateQuestionCountAndScore()
    {
        $this->question_count = $this->questions()->count();
        $this->total_score = $this->questions()->sum('exam_paper_questions.score');
        $this->save();
    }

    public function hasActiveExams(): bool
    {
        return $this->examRecords()
            ->whereIn('status', [ExamRecord::STATUS_IN_PROGRESS, ExamRecord::STATUS_SUBMITTED])
            ->exists();
    }

    public function lockAllVersions()
    {
        $this->examPaperQuestions()->each(function (ExamPaperQuestion $pq) {
            if (!$pq->version_locked) {
                $question = $pq->question;
                if ($question) {
                    $latestVersion = $question->latestVersion;
                    if ($latestVersion) {
                        $pq->update([
                            'question_version_id' => $latestVersion->id,
                            'version_number' => $latestVersion->version_number,
                            'version_locked' => true,
                            'locked_at' => now(),
                        ]);
                    }
                }
            }
        });
    }

    public function getQuestionsWithVersion(bool $useLatest = false)
    {
        return $this->examPaperQuestions()->get()->map(function (ExamPaperQuestion $pq) use ($useLatest) {
            $question = $pq->question;
            if (!$question) {
                return null;
            }

            $versionData = null;
            $versionNumber = $pq->version_number;

            if ($useLatest || !$pq->version_locked || !$pq->question_version_id) {
                $latestVersion = $question->latestVersion;
                if ($latestVersion) {
                    $versionData = $latestVersion;
                    $versionNumber = $latestVersion->version_number;
                }
            } else {
                $versionData = $pq->questionVersion;
                if (!$versionData) {
                    $versionData = $question->getVersionByNumber($pq->version_number);
                }
            }

            if ($versionData) {
                $questionData = $question->replicate();
                $questionData->category_id = $versionData->category_id;
                $questionData->type = $versionData->type;
                $questionData->title = $versionData->title;
                $questionData->options = $versionData->options;
                $questionData->answer = $versionData->answer;
                $questionData->analysis = $versionData->analysis;
                $questionData->difficulty = $versionData->difficulty;
                $questionData->score = $versionData->score;
                $questionData->setAttribute('id', $question->id);
                $question = $questionData;
            }

            $question->setAttribute('pivot', $pq);
            $question->setAttribute('version_number', $versionNumber);
            $question->setAttribute('version_locked', $pq->version_locked);
            $question->setAttribute('question_version_id', $pq->question_version_id);
            $question->setAttribute('version_mode', $useLatest ? 'latest' : ($pq->version_locked ? 'locked' : 'unlocked'));

            return $question;
        })->filter();
    }
}
