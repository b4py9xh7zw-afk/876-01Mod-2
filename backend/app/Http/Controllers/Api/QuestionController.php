<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\QuestionCategory;
use App\Models\QuestionVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class QuestionController extends Controller
{
    public function index(Request $request)
    {
        $query = Question::with('category');

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->filled('difficulty')) {
            $query->where('difficulty', $request->difficulty);
        }

        if ($request->filled('keyword')) {
            $query->where('title', 'like', '%' . $request->keyword . '%');
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $perPage = $request->input('per_page', 15);
        $questions = $query->orderBy('id', 'desc')->paginate($perPage);

        $questions->getCollection()->transform(function ($q) {
            $q->current_version_number = $q->current_version_number;
            $q->latest_version = $q->latestVersion;
            return $q;
        });

        return response()->json([
            'questions' => $questions,
        ]);
    }

    public function store(Request $request)
    {
        if (!in_array($request->user()->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限创建题目'], 403);
        }

        $validator = Validator::make($request->all(), [
            'category_id' => 'required|exists:question_categories,id',
            'type' => 'required|in:single_choice,multiple_choice,true_false,fill_blank,essay',
            'title' => 'required|string',
            'options' => 'nullable|array',
            'answer' => 'required|string',
            'analysis' => 'nullable|string',
            'difficulty' => 'nullable|integer|min:1|max:3',
            'score' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $question = Question::create([
            'category_id' => $request->category_id,
            'type' => $request->type,
            'title' => $request->title,
            'options' => $request->options,
            'answer' => $request->answer,
            'analysis' => $request->analysis,
            'difficulty' => $request->difficulty ?? 1,
            'score' => $request->score ?? 1,
            'created_by' => $request->user()->id,
            'status' => 1,
        ]);

        $question->load('latestVersion');

        return response()->json([
            'message' => '创建成功',
            'question' => $question,
            'current_version_number' => $question->current_version_number,
        ], 201);
    }

    public function show(Question $question)
    {
        $question->load(['category', 'versions.creator']);

        return response()->json([
            'question' => $question,
            'current_version_number' => $question->current_version_number,
            'affected_exam_count' => $question->getAffectedExamPapers()->count(),
            'affected_record_count' => $question->getAffectedExamRecords()->count(),
        ]);
    }

    public function versions(Question $question)
    {
        return response()->json([
            'question' => [
                'id' => $question->id,
                'title' => $question->title,
            ],
            'versions' => $question->versions()->with('creator')->get(),
            'current_version_number' => $question->current_version_number,
        ]);
    }

    public function update(Request $request, Question $question)
    {
        if (!in_array($request->user()->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限更新题目'], 403);
        }

        if ($request->user()->role !== 'admin' && $question->created_by !== $request->user()->id) {
            return response()->json(['error' => '只能编辑自己创建的题目'], 403);
        }

        $validator = Validator::make($request->all(), [
            'category_id' => 'required|exists:question_categories,id',
            'type' => 'required|in:single_choice,multiple_choice,true_false,fill_blank,essay',
            'title' => 'required|string',
            'options' => 'nullable|array',
            'answer' => 'required|string',
            'analysis' => 'nullable|string',
            'difficulty' => 'nullable|integer|min:1|max:3',
            'score' => 'nullable|numeric|min:0',
            'change_reason' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $newData = [
            'category_id' => $request->category_id,
            'type' => $request->type,
            'title' => $request->title,
            'options' => $request->options,
            'answer' => $request->answer,
            'analysis' => $request->analysis,
            'difficulty' => $request->difficulty,
            'score' => $request->score,
        ];

        $hasChanges = $question->hasVersionChanges($newData);

        $affectedExams = [];
        if ($hasChanges) {
            $affectedExamPapers = $question->getAffectedExamPapers();
            $affectedRecords = $question->getAffectedExamRecords();

            $activeExamPapers = $affectedExamPapers->filter(function ($paper) {
                return $paper->hasActiveExams();
            });

            $affectedExams = [
                'affected_exam_papers' => $affectedExamPapers->count(),
                'active_exam_papers' => $activeExamPapers->count(),
                'affected_exam_records' => $affectedRecords->count(),
                'active_exam_records' => $affectedRecords->where('status', 'in_progress')->count(),
                'details' => $activeExamPapers->take(10)->map(function ($paper) {
                    return [
                        'exam_paper_id' => $paper->id,
                        'exam_paper_title' => $paper->title,
                        'active_records' => $paper->examRecords->where('status', 'in_progress')->count(),
                        'total_records' => $paper->examRecords->count(),
                    ];
                })->values(),
            ];

            $question->update($newData);

            $newVersion = $question->createNewVersion(
                $request->user()->id,
                $request->change_reason
            );
        } else {
            $question->update($newData);
        }

        $question->load('latestVersion');

        return response()->json([
            'message' => $hasChanges ? '更新成功，已创建新版本' : '更新成功，内容未变更无需新版本',
            'question' => $question,
            'current_version_number' => $question->current_version_number,
            'new_version_created' => $hasChanges,
            'affected_exams_warning' => $affectedExams,
        ]);
    }

    public function destroy(Question $question)
    {
        $user = request()->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限删除题目'], 403);
        }

        if ($user->role !== 'admin' && $question->created_by !== $user->id) {
            return response()->json(['error' => '只能删除自己创建的题目'], 403);
        }

        $affectedExamPapers = $question->getAffectedExamPapers();
        $affectedRecords = $question->getAffectedExamRecords();

        $activeExamPapers = $affectedExamPapers->filter(function ($paper) {
            return $paper->hasActiveExams();
        });

        $warning = [
            'affected_exam_papers' => $affectedExamPapers->count(),
            'active_exam_papers' => $activeExamPapers->count(),
            'affected_exam_records' => $affectedRecords->count(),
            'historical_records_count' => $affectedRecords->whereIn('status', ['submitted', 'graded'])->count(),
            'affected_details' => [
                'exam_papers' => $affectedExamPapers->take(20)->map(function ($paper) {
                    return [
                        'exam_paper_id' => $paper->id,
                        'exam_paper_title' => $paper->title,
                        'created_by' => $paper->creator->username ?? '未知',
                        'total_records' => $paper->examRecords->count(),
                        'active_records' => $paper->examRecords->where('status', 'in_progress')->count(),
                        'graded_records' => $paper->examRecords->whereIn('status', ['submitted', 'graded'])->count(),
                    ];
                })->values(),
                'historical_exam_records' => $affectedRecords->whereIn('status', ['submitted', 'graded'])->take(20)->map(function ($record) {
                    return [
                        'record_id' => $record->id,
                        'user_name' => $record->user->username ?? '未知',
                        'user_real_name' => $record->user->real_name ?? null,
                        'exam_paper_title' => $record->examPaper->title ?? '未知',
                        'score' => $record->score,
                        'status' => $record->status,
                        'submitted_at' => $record->end_time ?? $record->updated_at,
                    ];
                })->values(),
            ],
        ];

        $question->update(['status' => 0]);

        return response()->json([
            'message' => '题目已撤回（软删除）',
            'warning' => $warning,
            'notice' => '该题目涉及的历史考试记录如下，请评估影响。历史考试中已锁定的题目版本不会受影响。',
        ]);
    }

    public function checkImpact(Question $question)
    {
        if (!in_array(request()->user()->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限'], 403);
        }

        $affectedExamPapers = $question->getAffectedExamPapers();
        $affectedRecords = $question->getAffectedExamRecords();

        $activeExamPapers = $affectedExamPapers->filter(function ($paper) {
            return $paper->hasActiveExams();
        });

        $lockedExamPapers = $affectedExamPapers->filter(function ($paper) {
            return $paper->examPaperQuestions->contains(function ($pq) {
                return $pq->version_locked;
            });
        });

        return response()->json([
            'question' => [
                'id' => $question->id,
                'title' => $question->title,
                'current_version' => $question->current_version_number,
                'status' => $question->status ? '正常' : '已撤回',
            ],
            'impact_summary' => [
                'total_affected_exam_papers' => $affectedExamPapers->count(),
                'active_exam_papers' => $activeExamPapers->count(),
                'locked_version_exam_papers' => $lockedExamPapers->count(),
                'total_affected_exam_records' => $affectedRecords->count(),
                'in_progress_records' => $affectedRecords->where('status', 'in_progress')->count(),
                'graded_records' => $affectedRecords->where('status', 'graded')->count(),
            ],
            'affected_exam_papers' => $affectedExamPapers->map(function ($paper) use ($question) {
                $pq = $paper->examPaperQuestions->where('question_id', $question->id)->first();
                return [
                    'exam_paper_id' => $paper->id,
                    'exam_paper_title' => $paper->title,
                    'created_by' => $paper->creator->username ?? '未知',
                    'version_locked' => $pq ? $pq->version_locked : false,
                    'locked_version' => $pq ? $pq->version_number : null,
                    'locked_at' => $pq ? $pq->locked_at : null,
                    'total_records' => $paper->examRecords->count(),
                    'active_records' => $paper->examRecords->where('status', 'in_progress')->count(),
                ];
            })->values(),
            'affected_exam_records_sample' => $affectedRecords->take(20)->map(function ($record) use ($question) {
                $answer = $record->answers->where('question_id', $question->id)->first();
                return [
                    'record_id' => $record->id,
                    'user_name' => $record->user->username ?? '未知',
                    'user_real_name' => $record->user->real_name ?? null,
                    'exam_paper_title' => $record->examPaper->title ?? '未知',
                    'score' => $record->score,
                    'question_score' => $answer ? $answer->score : null,
                    'is_correct' => $answer ? $answer->is_correct : null,
                    'status' => $record->status,
                    'question_version_used' => $answer ? $answer->version_number : null,
                    'started_at' => $record->start_time,
                    'submitted_at' => $record->end_time ?? $record->updated_at,
                ];
            })->values(),
        ]);
    }

    public function restore(Question $question)
    {
        $user = request()->user();

        if (!in_array($user->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限恢复题目'], 403);
        }

        if ($user->role !== 'admin' && $question->created_by !== $user->id) {
            return response()->json(['error' => '只能恢复自己创建的题目'], 403);
        }

        $question->update(['status' => 1]);

        return response()->json([
            'message' => '题目已恢复',
            'question' => $question,
        ]);
    }

    public function categories()
    {
        $categories = QuestionCategory::where('status', 1)
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'categories' => $categories,
        ]);
    }

    public function storeCategory(Request $request)
    {
        if (!in_array($request->user()->role, ['admin', 'teacher'])) {
            return response()->json(['error' => '无权限创建分类'], 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:100',
            'parent_id' => 'nullable|exists:question_categories,id',
            'sort_order' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $category = QuestionCategory::create([
            'name' => $request->name,
            'parent_id' => $request->parent_id ?? 0,
            'sort_order' => $request->sort_order ?? 0,
            'status' => 1,
        ]);

        return response()->json([
            'message' => '创建成功',
            'category' => $category,
        ], 201);
    }
}
