<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamPaper;
use App\Models\ExamPaperQuestion;
use App\Models\Question;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ExamPaperController extends Controller
{
    public function index(Request $request)
    {
        $query = ExamPaper::with('creator');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('keyword')) {
            $query->where('title', 'like', '%' . $request->keyword . '%');
        }

        $perPage = $request->input('per_page', 15);
        $examPapers = $query->orderBy('id', 'desc')->paginate($perPage);

        $examPapers->getCollection()->transform(function ($paper) {
            $paper->has_active_exams = $paper->hasActiveExams();
            $paper->locked_question_count = $paper->examPaperQuestions->where('version_locked', true)->count();
            $paper->total_question_count = $paper->examPaperQuestions->count();
            return $paper;
        });

        return response()->json([
            'exam_papers' => $examPapers,
        ]);
    }

    public function store(Request $request)
    {
        if (!in_array($request->user()->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限创建试卷'], 403);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:200',
            'description' => 'nullable|string',
            'total_time' => 'nullable|integer|min:1',
            'type' => 'nullable|in:fixed,random',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $examPaper = ExamPaper::create([
            'title' => $request->title,
            'description' => $request->description,
            'total_score' => 0,
            'total_time' => $request->total_time ?? 60,
            'question_count' => 0,
            'type' => $request->type ?? 'fixed',
            'created_by' => $request->user()->id,
            'status' => 1,
        ]);

        return response()->json([
            'message' => '创建成功',
            'exam_paper' => $examPaper,
        ], 201);
    }

    public function show(ExamPaper $examPaper)
    {
        $examPaper->load(['questions', 'creator', 'examPaperQuestions.questionVersion']);

        $questionsWithVersionInfo = $examPaper->examPaperQuestions->map(function ($pq) {
            $question = $pq->question;
            $latestVersion = $question ? $question->latestVersion : null;
            return [
                'exam_paper_question_id' => $pq->id,
                'question_id' => $pq->question_id,
                'question_title' => $question ? $question->title : '题目已删除',
                'locked_version' => $pq->version_number,
                'current_version' => $latestVersion ? $latestVersion->version_number : null,
                'version_locked' => $pq->version_locked,
                'locked_at' => $pq->locked_at,
                'is_latest' => $latestVersion ? $pq->version_number >= $latestVersion->version_number : null,
                'score' => $pq->score,
                'sort_order' => $pq->sort_order,
            ];
        });

        return response()->json([
            'exam_paper' => $examPaper,
            'version_info' => [
                'has_active_exams' => $examPaper->hasActiveExams(),
                'locked_count' => $examPaper->examPaperQuestions->where('version_locked', true)->count(),
                'unlocked_count' => $examPaper->examPaperQuestions->where('version_locked', false)->count(),
                'questions_version_detail' => $questionsWithVersionInfo,
            ],
        ]);
    }

    public function update(Request $request, ExamPaper $examPaper)
    {
        $user = $request->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限更新试卷'], 403);
        }

        if ($user->role !== 'admin' && $examPaper->created_by !== $user->id) {
            return response()->json(['error' => '只能编辑自己创建的试卷'], 403);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:200',
            'description' => 'nullable|string',
            'total_time' => 'nullable|integer|min:1',
            'type' => 'nullable|in:fixed,random',
            'status' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $hasActiveExams = $examPaper->hasActiveExams();
        $warning = null;

        if ($hasActiveExams && $request->filled('status') && !$request->status) {
            $warning = '警告：该试卷有正在进行的考试，禁用后新考生将无法参加，但已开考的考生不受影响。';
        }

        $examPaper->update([
            'title' => $request->title,
            'description' => $request->description,
            'total_time' => $request->total_time,
            'type' => $request->type,
            'status' => $request->status ?? $examPaper->status,
        ]);

        return response()->json([
            'message' => '更新成功',
            'exam_paper' => $examPaper,
            'warning' => $warning,
        ]);
    }

    public function publish(Request $request, ExamPaper $examPaper)
    {
        $user = $request->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限发布试卷'], 403);
        }

        if ($user->role !== 'admin' && $examPaper->created_by !== $user->id) {
            return response()->json(['error' => '只能发布自己创建的试卷'], 403);
        }

        if ($examPaper->examPaperQuestions->count() === 0) {
            return response()->json(['error' => '请先添加题目后再发布'], 422);
        }

        $examPaper->lockAllVersions();
        $examPaper->update(['status' => 1]);

        return response()->json([
            'message' => '试卷已发布，所有题目版本已锁定',
            'exam_paper' => $examPaper->fresh()->load('examPaperQuestions'),
            'lock_info' => [
                'total_questions' => $examPaper->examPaperQuestions->count(),
                'locked_count' => $examPaper->examPaperQuestions->where('version_locked', true)->count(),
            ],
        ]);
    }

    public function lockVersions(Request $request, ExamPaper $examPaper)
    {
        $user = $request->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限操作'], 403);
        }

        if ($user->role !== 'admin' && $examPaper->created_by !== $user->id) {
            return response()->json(['error' => '只能操作自己创建的试卷'], 403);
        }

        $examPaper->lockAllVersions();

        return response()->json([
            'message' => '题目版本已锁定',
            'exam_paper' => $examPaper->fresh()->load('examPaperQuestions'),
        ]);
    }

    public function destroy(ExamPaper $examPaper)
    {
        $user = request()->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限删除试卷'], 403);
        }

        if ($user->role !== 'admin' && $examPaper->created_by !== $user->id) {
            return response()->json(['error' => '只能删除自己创建的试卷'], 403);
        }

        $hasRecords = $examPaper->examRecords()->count() > 0;
        $warning = null;

        if ($hasRecords) {
            $warning = [
                'message' => '该试卷存在历史考试记录',
                'total_records' => $examPaper->examRecords()->count(),
                'in_progress' => $examPaper->examRecords()->where('status', 'in_progress')->count(),
                'graded' => $examPaper->examRecords()->where('status', 'graded')->count(),
            ];
        }

        $examPaper->questions()->detach();
        $examPaper->delete();

        return response()->json([
            'message' => '删除成功',
            'warning' => $warning,
        ]);
    }

    public function addQuestions(Request $request, ExamPaper $examPaper)
    {
        $user = $request->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限添加题目'], 403);
        }

        if ($user->role !== 'admin' && $examPaper->created_by !== $user->id) {
            return response()->json(['error' => '只能操作自己创建的试卷'], 403);
        }

        if ($examPaper->hasActiveExams()) {
            return response()->json(['error' => '该试卷有正在进行的考试，无法添加题目'], 422);
        }

        $validator = Validator::make($request->all(), [
            'question_ids' => 'required|array',
            'question_ids.*' => 'exists:questions,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $existingIds = $examPaper->questions->pluck('id')->toArray();
        $newIds = array_diff($request->question_ids, $existingIds);

        $sortOrder = $examPaper->questions()->max('exam_paper_questions.sort_order') ?? 0;
        $addedCount = 0;
        $warnings = [];

        foreach ($newIds as $questionId) {
            $question = Question::find($questionId);
            if (!$question) {
                continue;
            }

            if (!$question->status) {
                $warnings[] = "题目「{$question->title}」已被撤回，跳过添加";
                continue;
            }

            $latestVersion = $question->latestVersion;
            if (!$latestVersion) {
                $latestVersion = $question->createInitialVersion();
            }

            $shouldLock = $examPaper->status === 1 || $examPaper->hasActiveExams();

            $examPaper->questions()->attach($questionId, [
                'sort_order' => ++$sortOrder,
                'score' => $question->score,
                'question_version_id' => $latestVersion ? $latestVersion->id : null,
                'version_number' => $latestVersion ? $latestVersion->version_number : 1,
                'version_locked' => $shouldLock,
                'locked_at' => $shouldLock ? now() : null,
            ]);
            $addedCount++;
        }

        $examPaper->updateQuestionCountAndScore();

        return response()->json([
            'message' => "成功添加 {$addedCount} 道题目" . ($shouldLock ?? false ? '，版本已锁定' : ''),
            'exam_paper' => $examPaper->fresh()->load(['questions', 'examPaperQuestions.questionVersion']),
            'skipped_count' => count($warnings),
            'warnings' => $warnings,
        ]);
    }

    public function removeQuestion(ExamPaper $examPaper, $questionId)
    {
        $user = request()->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限移除题目'], 403);
        }

        if ($user->role !== 'admin' && $examPaper->created_by !== $user->id) {
            return response()->json(['error' => '只能操作自己创建的试卷'], 403);
        }

        if ($examPaper->hasActiveExams()) {
            return response()->json(['error' => '该试卷有正在进行的考试，无法移除题目'], 422);
        }

        $pq = ExamPaperQuestion::where('exam_paper_id', $examPaper->id)
            ->where('question_id', $questionId)
            ->first();

        $warning = null;
        if ($pq && $pq->version_locked) {
            $warning = '注意：被移除的题目版本之前已被锁定，该版本仍会保留供历史考试记录查询。';
        }

        $examPaper->questions()->detach($questionId);
        $examPaper->updateQuestionCountAndScore();

        return response()->json([
            'message' => '移除成功',
            'exam_paper' => $examPaper->fresh()->load('questions'),
            'warning' => $warning,
        ]);
    }

    public function updateQuestionVersion(Request $request, ExamPaper $examPaper, $questionId)
    {
        $user = $request->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限操作'], 403);
        }

        if ($user->role !== 'admin' && $examPaper->created_by !== $user->id) {
            return response()->json(['error' => '只能操作自己创建的试卷'], 403);
        }

        if ($examPaper->hasActiveExams()) {
            return response()->json(['error' => '该试卷有正在进行的考试，无法更新题目版本'], 422);
        }

        $pq = ExamPaperQuestion::where('exam_paper_id', $examPaper->id)
            ->where('question_id', $questionId)
            ->firstOrFail();

        if ($pq->version_locked) {
            return response()->json(['error' => '该题目版本已锁定，如需更新请先解锁或创建补考卷'], 422);
        }

        $question = $pq->question;
        $latestVersion = $question->latestVersion;

        $pq->update([
            'question_version_id' => $latestVersion ? $latestVersion->id : null,
            'version_number' => $latestVersion ? $latestVersion->version_number : 1,
            'score' => $question->score,
        ]);

        $examPaper->updateQuestionCountAndScore();

        return response()->json([
            'message' => '题目版本已更新到最新',
            'exam_paper_question' => $pq->fresh()->load('questionVersion'),
            'exam_paper' => $examPaper->fresh()->load('questions'),
        ]);
    }
}
