<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExamRecordAnswer extends Model
{
    use HasFactory;

    protected $fillable = [
        'exam_record_id',
        'question_id',
        'question_version_id',
        'version_number',
        'answer',
        'is_correct',
        'score',
    ];

    protected $casts = [
        'exam_record_id' => 'integer',
        'question_id' => 'integer',
        'question_version_id' => 'integer',
        'version_number' => 'integer',
        'is_correct' => 'boolean',
        'score' => 'decimal:2',
    ];

    public function examRecord()
    {
        return $this->belongsTo(ExamRecord::class, 'exam_record_id');
    }

    public function question()
    {
        return $this->belongsTo(Question::class, 'question_id');
    }

    public function questionVersion()
    {
        return $this->belongsTo(QuestionVersion::class, 'question_version_id');
    }

    public function getQuestionWithVersion()
    {
        $question = $this->question;
        if (!$question) {
            return null;
        }

        $version = $this->questionVersion;
        if (!$version) {
            $version = $question->getVersionByNumber($this->version_number);
        }

        if ($version) {
            $questionData = $question->replicate();
            $questionData->category_id = $version->category_id;
            $questionData->type = $version->type;
            $questionData->title = $version->title;
            $questionData->options = $version->options;
            $questionData->answer = $version->answer;
            $questionData->analysis = $version->analysis;
            $questionData->difficulty = $version->difficulty;
            $questionData->score = $version->score;
            $questionData->setAttribute('id', $question->id);
            $question = $questionData;
        }

        $question->setAttribute('used_version_number', $this->version_number);
        $question->setAttribute('used_question_version_id', $this->question_version_id);
        $question->setAttribute('version_label', $version ? $version->versionLabel() : 'v' . $this->version_number);

        return $question;
    }
}
