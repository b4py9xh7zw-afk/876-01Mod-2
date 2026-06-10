<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExamRecord extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'exam_paper_id',
        'start_time',
        'end_time',
        'score',
        'status',
        'is_retake',
        'parent_record_id',
        'version_mode',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'exam_paper_id' => 'integer',
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'score' => 'decimal:2',
        'status' => 'string',
        'is_retake' => 'boolean',
        'parent_record_id' => 'integer',
        'version_mode' => 'string',
    ];

    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_GRADED = 'graded';

    public const STATUSES = [
        self::STATUS_IN_PROGRESS => '进行中',
        self::STATUS_SUBMITTED => '已提交',
        self::STATUS_GRADED => '已评分',
    ];

    public const VERSION_MODE_LOCKED = 'locked';
    public const VERSION_MODE_LATEST = 'latest';

    public const VERSION_MODES = [
        self::VERSION_MODE_LOCKED => '锁定版本',
        self::VERSION_MODE_LATEST => '最新版本',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function examPaper()
    {
        return $this->belongsTo(ExamPaper::class, 'exam_paper_id');
    }

    public function answers()
    {
        return $this->hasMany(ExamRecordAnswer::class, 'exam_record_id');
    }

    public function parentRecord()
    {
        return $this->belongsTo(ExamRecord::class, 'parent_record_id');
    }

    public function retakeRecords()
    {
        return $this->hasMany(ExamRecord::class, 'parent_record_id');
    }

    public function getVersionInfo()
    {
        $uniqueVersions = $this->answers()
            ->with('questionVersion')
            ->get()
            ->unique('question_version_id')
            ->map(function ($answer) {
                return [
                    'question_id' => $answer->question_id,
                    'question_version_id' => $answer->question_version_id,
                    'version_number' => $answer->version_number,
                    'version_label' => $answer->questionVersion ? $answer->questionVersion->versionLabel() : 'v' . $answer->version_number,
                    'created_at' => $answer->questionVersion ? $answer->questionVersion->created_at : null,
                ];
            })
            ->values();

        $latestVersions = [];
        foreach ($uniqueVersions as $v) {
            $question = Question::find($v['question_id']);
            if ($question) {
                $current = $question->current_version_number;
                $latestVersions[] = [
                    'question_id' => $v['question_id'],
                    'used_version' => $v['version_number'],
                    'current_version' => $current,
                    'is_latest' => $v['version_number'] >= $current,
                ];
            }
        }

        return [
            'mode' => $this->version_mode,
            'mode_label' => self::VERSION_MODES[$this->version_mode] ?? '未知',
            'is_retake' => $this->is_retake,
            'question_versions' => $uniqueVersions,
            'version_comparison' => $latestVersions,
        ];
    }
}
