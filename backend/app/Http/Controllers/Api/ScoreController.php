<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamPaper;
use App\Models\ExamRecord;
use App\Models\ExamRecordAnswer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ScoreController extends Controller
{
    public function statistics(Request $request)
    {
        $user = $request->user();

        if (!$user->isAdmin() && !$user->isTeacher()) {
            return response()->json(['message' => '无权访问'], 403);
        }

        $totalUsers = User::where('status', 1)->count();
        $totalExams = ExamPaper::where('status', 1)->count();
        $totalRecords = ExamRecord::where('status', 'graded')->count();

        $avgScore = ExamRecord::where('status', 'graded')
            ->avg('score') ?? 0;

        $passCount = ExamRecord::where('status', 'graded')
            ->where('score', '>=', 60)
            ->count();
        $totalCount = ExamRecord::where('status', 'graded')->count();
        $passRate = $totalCount > 0 ? ($passCount / $totalCount) * 100 : 0;

        $retakeCount = ExamRecord::where('status', 'graded')
            ->where('is_retake', true)
            ->count();

        $lockedVersionCount = ExamRecord::where('status', 'graded')
            ->where('version_mode', 'locked')
            ->count();

        $recentRecords = ExamRecord::with(['user', 'examPaper'])
            ->where('status', 'graded')
            ->orderBy('updated_at', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($record) {
                return [
                    'id' => $record->id,
                    'user' => $record->user,
                    'exam_paper' => $record->examPaper,
                    'score' => $record->score,
                    'status' => $record->status,
                    'is_retake' => $record->is_retake,
                    'version_mode' => $record->version_mode,
                    'updated_at' => $record->updated_at,
                ];
            });

        return response()->json([
            'statistics' => [
                'total_users' => $totalUsers,
                'total_exams' => $totalExams,
                'total_records' => $totalRecords,
                'avg_score' => round($avgScore, 2),
                'pass_rate' => round($passRate, 2),
                'retake_count' => $retakeCount,
                'locked_version_count' => $lockedVersionCount,
                'latest_version_count' => $totalCount - $lockedVersionCount,
            ],
            'recent_records' => $recentRecords,
        ]);
    }

    public function ranking(Request $request, ExamPaper $examPaper)
    {
        $includeRetakes = $request->boolean('include_retakes', false);

        $query = ExamRecord::with('user')
            ->where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded');

        if (!$includeRetakes) {
            $query->where('is_retake', false);
        }

        $ranking = $query
            ->orderBy('score', 'desc')
            ->limit($request->input('limit', 50))
            ->get()
            ->map(function ($record, $index) {
                return [
                    'rank' => $index + 1,
                    'user' => [
                        'id' => $record->user->id,
                        'username' => $record->user->username,
                        'real_name' => $record->user->real_name,
                    ],
                    'score' => $record->score,
                    'submitted_at' => $record->updated_at,
                    'is_retake' => $record->is_retake,
                    'version_mode' => $record->version_mode,
                    'record_id' => $record->id,
                ];
            });

        $retakeRanking = $includeRetakes ? null : ExamRecord::with('user')
            ->where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->where('is_retake', true)
            ->orderBy('score', 'desc')
            ->limit($request->input('limit', 50))
            ->get()
            ->map(function ($record, $index) {
                return [
                    'rank' => $index + 1,
                    'user' => [
                        'id' => $record->user->id,
                        'username' => $record->user->username,
                        'real_name' => $record->user->real_name,
                    ],
                    'score' => $record->score,
                    'submitted_at' => $record->updated_at,
                    'is_retake' => true,
                    'version_mode' => $record->version_mode,
                    'parent_record_id' => $record->parent_record_id,
                    'record_id' => $record->id,
                ];
            });

        return response()->json([
            'exam_paper' => [
                'id' => $examPaper->id,
                'title' => $examPaper->title,
            ],
            'ranking' => $ranking,
            'retake_ranking' => $retakeRanking,
            'version_breakdown' => [
                'total_graded' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('status', 'graded')->count(),
                'locked_version_count' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('status', 'graded')->where('version_mode', 'locked')->count(),
                'latest_version_count' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('status', 'graded')->where('version_mode', 'latest')->count(),
                'retake_count' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('status', 'graded')->where('is_retake', true)->count(),
            ],
        ]);
    }

    public function analysis(Request $request, ExamPaper $examPaper)
    {
        $user = $request->user();

        if (!$user->isAdmin() && !$user->isTeacher()) {
            return response()->json(['message' => '无权访问'], 403);
        }

        $totalAttempts = ExamRecord::where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->count();

        if ($totalAttempts === 0) {
            return response()->json([
                'message' => '暂无考试数据',
                'analysis' => null,
            ]);
        }

        $avgScore = ExamRecord::where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->avg('score');

        $highScore = ExamRecord::where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->max('score');

        $lowScore = ExamRecord::where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->min('score');

        $scoreDistribution = [];
        $ranges = [
            '90-100' => [90, 100],
            '80-89' => [80, 89],
            '70-79' => [70, 79],
            '60-69' => [60, 69],
            '0-59' => [0, 59],
        ];

        foreach ($ranges as $range => [$min, $max]) {
            $count = ExamRecord::where('exam_paper_id', $examPaper->id)
                ->where('status', 'graded')
                ->whereBetween('score', [$min, $max])
                ->count();
            $scoreDistribution[$range] = $count;
        }

        $retakeAvgScore = ExamRecord::where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->where('is_retake', true)
            ->avg('score') ?? 0;

        $normalAvgScore = ExamRecord::where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->where('is_retake', false)
            ->avg('score') ?? 0;

        $questionStats = DB::table('exam_record_answers')
            ->join('exam_paper_questions', function ($join) {
                $join->on('exam_record_answers.question_id', '=', 'exam_paper_questions.question_id')
                    ->on('exam_record_answers.exam_record_id', '=', DB::raw('(SELECT id FROM exam_records WHERE id = exam_record_answers.exam_record_id)'));
            })
            ->where('exam_paper_questions.exam_paper_id', $examPaper->id)
            ->select(
                'exam_record_answers.question_id',
                'exam_record_answers.version_number',
                DB::raw('COUNT(*) as total_attempts'),
                DB::raw('SUM(IF(is_correct = 1, 1, 0)) as correct_count'),
                DB::raw('SUM(exam_record_answers.score) as total_scored')
            )
            ->groupBy('exam_record_answers.question_id', 'exam_record_answers.version_number')
            ->get()
            ->map(function ($stat) {
                return [
                    'question_id' => $stat->question_id,
                    'version_number' => $stat->version_number,
                    'version_label' => 'v' . $stat->version_number,
                    'total_attempts' => $stat->total_attempts,
                    'correct_count' => $stat->correct_count,
                    'correct_rate' => $stat->total_attempts > 0
                        ? round($stat->correct_count / $stat->total_attempts * 100, 2)
                        : 0,
                    'avg_score' => $stat->total_attempts > 0
                        ? round($stat->total_scored / $stat->total_attempts, 2)
                        : 0,
                ];
            });

        $versionDistribution = ExamRecord::where('exam_paper_id', $examPaper->id)
            ->where('status', 'graded')
            ->select(
                'version_mode',
                DB::raw('COUNT(*) as count'),
                DB::raw('AVG(score) as avg_score')
            )
            ->groupBy('version_mode')
            ->get()
            ->map(function ($row) {
                return [
                    'mode' => $row->version_mode,
                    'mode_label' => ExamRecord::VERSION_MODES[$row->version_mode] ?? '未知',
                    'count' => $row->count,
                    'avg_score' => round($row->avg_score, 2),
                ];
            });

        $outdatedVersionAnswers = ExamRecordAnswer::whereIn('exam_record_id', function ($query) use ($examPaper) {
                $query->select('id')
                    ->from('exam_records')
                    ->where('exam_paper_id', $examPaper->id)
                    ->where('status', 'graded');
            })
            ->join('exam_paper_questions', function ($join) {
                $join->on('exam_record_answers.question_id', '=', 'exam_paper_questions.question_id');
            })
            ->where('exam_paper_questions.exam_paper_id', $examPaper->id)
            ->whereColumn('exam_record_answers.version_number', '<', 'exam_paper_questions.version_number')
            ->distinct()
            ->count('exam_record_answers.id');

        return response()->json([
            'analysis' => [
                'total_attempts' => $totalAttempts,
                'avg_score' => round($avgScore, 2),
                'high_score' => $highScore,
                'low_score' => $lowScore,
                'score_distribution' => $scoreDistribution,
                'question_stats' => $questionStats,
                'version_analysis' => [
                    'normal_exam_avg_score' => round($normalAvgScore, 2),
                    'retake_avg_score' => round($retakeAvgScore, 2),
                    'retake_count' => ExamRecord::where('exam_paper_id', $examPaper->id)->where('status', 'graded')->where('is_retake', true)->count(),
                    'version_distribution' => $versionDistribution,
                    'outdated_version_usage_count' => $outdatedVersionAnswers,
                    'notice' => $outdatedVersionAnswers > 0
                        ? "检测到有 {$outdatedVersionAnswers} 人次使用了旧版本题目作答（多为补考时使用了老师修改后的新版本），详情请查看单题统计。"
                        : '所有考试题目版本与试卷锁定版本一致。',
                ],
            ],
        ]);
    }
}
