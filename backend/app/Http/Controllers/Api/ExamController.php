<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamPaper;
use App\Models\ExamPaperQuestion;
use App\Models\ExamRecord;
use App\Models\ExamRecordAnswer;
use App\Models\Question;
use App\Models\QuestionVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ExamController extends Controller
{
    public function index(Request $request)
    {
        $examPapers = ExamPaper::with('creator')
            ->where('status', 1)
            ->orderBy('id', 'desc')
            ->paginate($perPage = $request->input('per_page', 15));

        $examPapers->getCollection()->transform(function ($paper) {
            $paper->has_active_exams = $paper->hasActiveExams();
            $paper->locked_question_count = $paper->examPaperQuestions->where('version_locked', true)->count();
            return $paper;
        });

        return response()->json([
            'exam_papers' => $examPapers,
        ]);
    }

    public function start(Request $request, ExamPaper $examPaper)
    {
        $existingRecord = ExamRecord::where('user_id', $request->user()->id)
            ->where('exam_paper_id', $examPaper->id)
            ->where('status', 'in_progress')
            ->first();

        if ($existingRecord) {
            $questionsData = $this->getQuestionsForExam($examPaper, ExamRecord::VERSION_MODE_LOCKED);

            return response()->json([
                'message' => '您已经开始这场考试',
                'exam_record' => $existingRecord,
                'exam_paper' => [
                    'id' => $examPaper->id,
                    'title' => $examPaper->title,
                    'total_time' => $examPaper->total_time,
                    'total_score' => $examPaper->total_score,
                ],
                'questions' => $questionsData,
                'version_info' => [
                    'mode' => $existingRecord->version_mode,
                    'mode_label' => ExamRecord::VERSION_MODES[$existingRecord->version_mode] ?? '未知',
                ],
            ]);
        }

        $record = ExamRecord::create([
            'user_id' => $request->user()->id,
            'exam_paper_id' => $examPaper->id,
            'start_time' => now(),
            'status' => 'in_progress',
            'is_retake' => false,
            'parent_record_id' => null,
            'version_mode' => ExamRecord::VERSION_MODE_LOCKED,
        ]);

        $questionsData = $this->getQuestionsForExam($examPaper, ExamRecord::VERSION_MODE_LOCKED);

        return response()->json([
            'message' => '考试开始',
            'exam_record' => $record,
            'exam_paper' => [
                'id' => $examPaper->id,
                'title' => $examPaper->title,
                'total_time' => $examPaper->total_time,
                'total_score' => $examPaper->total_score,
            ],
            'questions' => $questionsData,
            'version_info' => [
                'mode' => ExamRecord::VERSION_MODE_LOCKED,
                'mode_label' => ExamRecord::VERSION_MODES[ExamRecord::VERSION_MODE_LOCKED],
                'description' => '使用试卷发布时锁定的题目版本',
            ],
        ]);
    }

    public function startRetake(Request $request, ExamPaper $examPaper)
    {
        $existingInProgress = ExamRecord::where('user_id', $request->user()->id)
            ->where('exam_paper_id', $examPaper->id)
            ->where('status', 'in_progress')
            ->first();

        if ($existingInProgress) {
            return response()->json([
                'error' => '您有一场正在进行中的考试，请先完成或放弃',
                'exam_record_id' => $existingInProgress->id,
            ], 422);
        }

        $latestGradedRecord = ExamRecord::where('user_id', $request->user()->id)
            ->where('exam_paper_id', $examPaper->id)
            ->whereIn('status', ['submitted', 'graded'])
            ->orderBy('id', 'desc')
            ->first();

        if (!$latestGradedRecord) {
            return response()->json([
                'error' => '请先参加一次正式考试后再进行补考',
            ], 422);
        }

        $record = ExamRecord::create([
            'user_id' => $request->user()->id,
            'exam_paper_id' => $examPaper->id,
            'start_time' => now(),
            'status' => 'in_progress',
            'is_retake' => true,
            'parent_record_id' => $latestGradedRecord->id,
            'version_mode' => ExamRecord::VERSION_MODE_LATEST,
        ]);

        $questionsData = $this->getQuestionsForExam($examPaper, ExamRecord::VERSION_MODE_LATEST);

        return response()->json([
            'message' => '补考开始，将使用题目最新版本',
            'exam_record' => $record,
            'exam_paper' => [
                'id' => $examPaper->id,
                'title' => $examPaper->title . '（补考）',
                'total_time' => $examPaper->total_time,
                'total_score' => $examPaper->total_score,
            ],
            'questions' => $questionsData,
            'version_info' => [
                'mode' => ExamRecord::VERSION_MODE_LATEST,
                'mode_label' => ExamRecord::VERSION_MODES[ExamRecord::VERSION_MODE_LATEST],
                'is_retake' => true,
                'parent_record_id' => $latestGradedRecord->id,
                'description' => '补考使用题目最新版本，成绩页会标明版本差异',
            ],
        ]);
    }

    protected function getQuestionsForExam(ExamPaper $examPaper, string $versionMode): array
    {
        $useLatest = $versionMode === ExamRecord::VERSION_MODE_LATEST;
        $questions = $examPaper->getQuestionsWithVersion($useLatest);

        return $questions->map(function ($q) {
            $pq = $q->pivot;
            return [
                'id' => $q->id,
                'type' => $q->type,
                'title' => $q->title,
                'options' => $q->options,
                'score' => $pq ? $pq->score : $q->score,
                'version_number' => $q->version_number ?? 1,
                'question_version_id' => $q->question_version_id ?? null,
                'version_locked' => $q->version_locked ?? false,
                'version_mode' => $q->version_mode ?? 'unlocked',
            ];
        })->toArray();
    }

    public function getQuestions(Request $request, ExamPaper $examPaper)
    {
        $record = ExamRecord::where('user_id', $request->user()->id)
            ->where('exam_paper_id', $examPaper->id)
            ->where('status', 'in_progress')
            ->firstOrFail();

        $versionMode = $record->version_mode ?? ExamRecord::VERSION_MODE_LOCKED;
        $questionsData = $this->getQuestionsForExam($examPaper, $versionMode);

        return response()->json([
            'exam_record' => $record,
            'exam_paper' => [
                'id' => $examPaper->id,
                'title' => $examPaper->title . ($record->is_retake ? '（补考）' : ''),
                'total_time' => $examPaper->total_time,
                'total_score' => $examPaper->total_score,
            ],
            'questions' => $questionsData,
            'version_info' => [
                'mode' => $versionMode,
                'mode_label' => ExamRecord::VERSION_MODES[$versionMode] ?? '未知',
                'is_retake' => $record->is_retake,
            ],
        ]);
    }

    public function submit(Request $request, ExamPaper $examPaper)
    {
        $validator = Validator::make($request->all(), [
            'exam_record_id' => 'required|exists:exam_records,id',
            'answers' => 'required|array',
            'answers.*.question_id' => 'required|exists:questions,id',
            'answers.*.answer' => 'required|string',
            'answers.*.question_version_id' => 'nullable|exists:question_versions,id',
            'answers.*.version_number' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $record = ExamRecord::where('id', $request->exam_record_id)
            ->where('user_id', $request->user()->id)
            ->where('exam_paper_id', $examPaper->id)
            ->where('status', 'in_progress')
            ->firstOrFail();

        $versionMode = $record->version_mode ?? ExamRecord::VERSION_MODE_LOCKED;
        $useLatest = $versionMode === ExamRecord::VERSION_MODE_LATEST;
        $versionedQuestions = $examPaper->getQuestionsWithVersion($useLatest);
        $questionMap = $versionedQuestions->keyBy('id');

        $pqMap = $examPaper->examPaperQuestions->keyBy('question_id');

        $totalScore = 0;
        $answersCreated = [];

        foreach ($request->answers as $answerData) {
            $question = $questionMap->get($answerData['question_id']);
            if (!$question) {
                continue;
            }

            $pq = $pqMap->get($answerData['question_id']);
            $questionScore = $pq ? $pq->score : $question->score;

            $isCorrect = $this->checkAnswer($question, $answerData['answer']);
            $score = $isCorrect ? $questionScore : 0;

            $questionVersionId = $answerData['question_version_id'] ?? $question->question_version_id ?? null;
            $versionNumber = $answerData['version_number'] ?? $question->version_number ?? 1;

            if (!$questionVersionId) {
                $q = Question::find($answerData['question_id']);
                if ($q) {
                    $ver = $q->getVersionByNumber($versionNumber);
                    if ($ver) {
                        $questionVersionId = $ver->id;
                    }
                }
            }

            $answer = ExamRecordAnswer::create([
                'exam_record_id' => $record->id,
                'question_id' => $answerData['question_id'],
                'question_version_id' => $questionVersionId,
                'version_number' => $versionNumber,
                'answer' => $answerData['answer'],
                'is_correct' => $isCorrect,
                'score' => $score,
            ]);

            $answersCreated[] = $answer;
            $totalScore += $score;
        }

        $record->update([
            'end_time' => now(),
            'score' => $totalScore,
            'status' => 'graded',
        ]);

        $record->load('answers');

        return response()->json([
            'message' => '提交成功',
            'score' => $totalScore,
            'exam_record' => $record,
            'version_info' => [
                'mode' => $versionMode,
                'mode_label' => ExamRecord::VERSION_MODES[$versionMode] ?? '未知',
                'is_retake' => $record->is_retake,
                'questions_with_versions' => collect($answersCreated)->map(function ($a) {
                    return [
                        'question_id' => $a->question_id,
                        'question_version_id' => $a->question_version_id,
                        'version_number' => $a->version_number,
                        'score' => $a->score,
                        'is_correct' => $a->is_correct,
                    ];
                })->values(),
            ],
        ]);
    }

    public function myRecords(Request $request)
    {
        $records = ExamRecord::with(['examPaper', 'parentRecord'])
            ->where('user_id', $request->user()->id)
            ->orderBy('id', 'desc')
            ->paginate($perPage = $request->input('per_page', 15));

        $records->getCollection()->transform(function ($record) {
            $record->version_info_summary = [
                'mode' => $record->version_mode,
                'mode_label' => ExamRecord::VERSION_MODES[$record->version_mode] ?? '未知',
                'is_retake' => $record->is_retake,
                'retake_count' => $record->retakeRecords->count(),
            ];
            return $record;
        });

        return response()->json([
            'records' => $records,
        ]);
    }

    public function showRecord(Request $request, ExamRecord $record)
    {
        $user = $request->user();
        $canView = $record->user_id === $user->id || in_array($user->role, ['admin', 'teacher']);

        if (!$canView) {
            return response()->json(['message' => '无权查看此记录'], 403);
        }

        $record->load([
            'user',
            'examPaper.examPaperQuestions.questionVersion',
            'answers.questionVersion',
            'parentRecord',
            'retakeRecords',
        ]);

        $answersWithVersion = $record->answers->map(function ($answer) use ($record) {
            $questionWithVersion = $answer->getQuestionWithVersion();

            return [
                'exam_record_answer_id' => $answer->id,
                'question_id' => $answer->question_id,
                'question_version_id' => $answer->question_version_id,
                'version_number' => $answer->version_number,
                'version_label' => $answer->questionVersion ? $answer->questionVersion->versionLabel() : 'v' . $answer->version_number,
                'question' => $questionWithVersion ? [
                    'id' => $questionWithVersion->id,
                    'type' => $questionWithVersion->type,
                    'title' => $questionWithVersion->title,
                    'options' => $questionWithVersion->options,
                    'answer' => $questionWithVersion->answer,
                    'analysis' => $questionWithVersion->analysis,
                    'difficulty' => $questionWithVersion->difficulty,
                ] : null,
                'user_answer' => $answer->answer,
                'is_correct' => $answer->is_correct,
                'score' => $answer->score,
                'max_score' => $questionWithVersion ? $questionWithVersion->score : 0,
            ];
        });

        $versionInfo = $record->getVersionInfo();

        $retakeHistory = $record->is_retake ? null : $record->retakeRecords->map(function ($retake) {
            return [
                'record_id' => $retake->id,
                'score' => $retake->score,
                'status' => $retake->status,
                'created_at' => $retake->created_at,
                'version_mode' => $retake->version_mode,
                'is_retake' => true,
            ];
        });

        return response()->json([
            'record' => [
                'id' => $record->id,
                'user_id' => $record->user_id,
                'user' => $record->user,
                'exam_paper_id' => $record->exam_paper_id,
                'exam_paper_title' => $record->examPaper ? $record->examPaper->title : '未知试卷',
                'start_time' => $record->start_time,
                'end_time' => $record->end_time,
                'score' => $record->score,
                'total_score' => $record->examPaper ? $record->examPaper->total_score : 0,
                'status' => $record->status,
                'status_label' => ExamRecord::STATUSES[$record->status] ?? '未知',
                'is_retake' => $record->is_retake,
                'parent_record_id' => $record->parent_record_id,
            ],
            'answers' => $answersWithVersion,
            'version_info' => $versionInfo,
            'retake_history' => $retakeHistory,
        ]);
    }

    public function allRecords(Request $request, ExamPaper $examPaper)
    {
        $user = $request->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['message' => '无权访问'], 403);
        }

        if ($user->role === 'teacher' && $examPaper->created_by !== $user->id) {
            return response()->json(['message' => '只能查看自己创建的试卷记录'], 403);
        }

        $query = ExamRecord::with(['user', 'parentRecord'])
            ->where('exam_paper_id', $examPaper->id);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('is_retake')) {
            $query->where('is_retake', $request->boolean('is_retake'));
        }

        if ($request->filled('version_mode')) {
            $query->where('version_mode', $request->version_mode);
        }

        $perPage = $request->input('per_page', 20);
        $records = $query->orderBy('id', 'desc')->paginate($perPage);

        $records->getCollection()->transform(function ($record) {
            return [
                'id' => $record->id,
                'user_id' => $record->user_id,
                'username' => $record->user->username ?? '未知',
                'real_name' => $record->user->real_name ?? null,
                'score' => $record->score,
                'status' => $record->status,
                'is_retake' => $record->is_retake,
                'version_mode' => $record->version_mode,
                'start_time' => $record->start_time,
                'end_time' => $record->end_time,
                'parent_record_id' => $record->parent_record_id,
            ];
        });

        return response()->json([
            'exam_paper' => [
                'id' => $examPaper->id,
                'title' => $examPaper->title,
            ],
            'records' => $records,
            'statistics' => [
                'total_records' => $records->total(),
                'retake_count' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('is_retake', true)->count(),
                'locked_version_count' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('version_mode', 'locked')->count(),
                'latest_version_count' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('version_mode', 'latest')->count(),
            ],
        ]);
    }

    protected function checkAnswer(Question $question, string $userAnswer): bool
    {
        $correctAnswer = $question->answer;

        switch ($question->type) {
            case 'single_choice':
            case 'true_false':
                return strtoupper(trim($userAnswer)) === strtoupper(trim($correctAnswer));
            case 'multiple_choice':
                $userAnswers = explode(',', strtoupper(trim($userAnswer)));
                $correctAnswers = explode(',', strtoupper(trim($correctAnswer)));
                sort($userAnswers);
                sort($correctAnswers);
                return $userAnswers === $correctAnswers;
            case 'fill_blank':
                return strtoupper(trim($userAnswer)) === strtoupper(trim($correctAnswer));
            default:
                return false;
        }
    }
}
