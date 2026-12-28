<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Extracurricular;
use App\Models\Gallery;
use App\Models\PageVisit;
use App\Models\Program;
use App\Models\Spmb;
use App\Models\Teacher;
use App\Services\SiteContentService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __construct(private readonly SiteContentService $siteContent) {}

    /**
     * Ringkasan status konten website sekolah + statistik trafik harian, per halaman, dan bulanan (SRS FR-21).
     */
    public function stats(): JsonResponse
    {
        $newsCounts = DB::table('news')
            ->selectRaw(
                "COUNT(*) as total, COALESCE(SUM(CASE WHEN status IN ('Terbit', 'published') AND (published_at IS NULL OR published_at <= ?) THEN 1 ELSE 0 END), 0) as published",
                [now()]
            )
            ->first();

        $totalNews = (int) ($newsCounts->total ?? 0);
        $publishedNews = (int) ($newsCounts->published ?? 0);

        $kbCounts = DB::table('knowledge_base')
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(CASE WHEN is_active = true THEN 1 ELSE 0 END), 0) as active')
            ->first();

        $contentSummary = [
            'news' => [
                'total' => $totalNews,
                'published' => $publishedNews,
                'draft' => $totalNews - $publishedNews,
            ],
            'programs' => [
                'total' => Program::count(),
            ],
            'extracurriculars' => [
                'total' => Extracurricular::count(),
            ],
            'galleries' => [
                'total' => Gallery::count(),
            ],
            'teachers' => [
                'total' => Teacher::count(),
            ],
            'knowledge_base' => [
                'total' => (int) ($kbCounts->total ?? 0),
                'active' => (int) ($kbCounts->active ?? 0),
            ],
            'spmb' => $this->spmbStats(),
            'website_traffic' => [
                'total_page_views' => PageVisit::count(),
                'unique_visitors' => PageVisit::distinct('visitor_hash')->count('visitor_hash'),
                'daily' => $this->buildDailyTraffic(7),
                'by_page' => $this->buildPageTraffic(),
                'monthly' => $this->buildMonthlyTraffic(6),
            ],
        ];

        return response()->json([
            'success' => true,
            'data' => $contentSummary,
        ]);
    }

    /** @return array{is_active: bool, active_academic_year: ?string, status_label: ?string, wave: ?string} */
    private function spmbStats(): array
    {
        $activeSpmb = Spmb::where('is_active', true)->orderByDesc('start_date')->first();
        $period = $this->siteContent->published();
        $status = $period[SiteContentService::SPMB_STATUS] ?? null;
        $year = $period[SiteContentService::SPMB_YEAR] ?? null;
        $wave = $period[SiteContentService::SPMB_WAVE] ?? null;
        $open = is_string($status) ? in_array(mb_strtolower(trim($status, " \t\r\n.!")), [
            'aktif', 'buka', 'dibuka', 'sedang dibuka', 'pendaftaran dibuka',
            'pendaftaran sedang dibuka', 'sedang berjalan', 'open',
        ], true) : $activeSpmb !== null;

        return [
            'is_active' => $open,
            'active_academic_year' => is_string($year) ? $year : $activeSpmb?->academic_year,
            'status_label' => is_string($status) ? $status : $activeSpmb?->status_label,
            'wave' => is_string($wave) ? $wave : null,
        ];
    }

    /**
     * Statistik dan tren interaksi AI Chatbot (SRS FR-22 & FR-24).
     */
    public function chatbotStats(): JsonResponse
    {
        $totalSessions = ChatSession::count();

        $messageSummary = DB::table('chat_messages')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN sender = 'user' THEN 1 ELSE 0 END), 0) as total_user_questions,
                 COALESCE(SUM(CASE WHEN sender = 'bot' THEN 1 ELSE 0 END), 0) as total_bot_responses,
                 COALESCE(SUM(CASE WHEN sender = 'bot' AND is_answered = true THEN 1 ELSE 0 END), 0) as answered_count,
                 COALESCE(SUM(CASE WHEN sender = 'bot' AND is_answered = false THEN 1 ELSE 0 END), 0) as unanswered_count,
                 COALESCE(SUM(tokens_used), 0) as total_tokens_used"
            )
            ->first();

        $totalUserQuestions = (int) ($messageSummary->total_user_questions ?? 0);
        $totalBotResponses = (int) ($messageSummary->total_bot_responses ?? 0);
        $answeredCount = (int) ($messageSummary->answered_count ?? 0);
        $unansweredCount = (int) ($messageSummary->unanswered_count ?? 0);

        $answeredRate = $totalBotResponses > 0
            ? round(($answeredCount / $totalBotResponses) * 100, 1)
            : 0.0;

        $totalTokensUsed = (int) ($messageSummary->total_tokens_used ?? 0);

        // Distribusi topik populer (SRS FR-22)
        $popularTopics = ChatMessage::whereNotNull('topic')
            ->where('topic', '!=', '')
            ->select('topic', DB::raw('count(*) as count'))
            ->groupBy('topic')
            ->orderByDesc('count')
            ->get();

        // 10 pertanyaan pengunjung terakhir yang belum terjawab / di luar konteks (tanpa N+1 query)
        $legacyQuestion = DB::table('chat_messages as older_question')
            ->select('older_question.message_id')
            ->whereColumn('older_question.session_id', 'bot.session_id')
            ->where('older_question.sender', 'user')
            ->whereColumn('older_question.created_at', '<=', 'bot.created_at')
            ->whereColumn('older_question.message_id', '<', 'bot.message_id')
            ->orderByDesc('older_question.message_id')
            ->limit(1);

        $recentUnanswered = DB::table('chat_messages as bot')
            ->leftJoin('chat_messages as direct_q', 'direct_q.message_id', '=', 'bot.reply_to_message_id')
            ->leftJoin('chat_messages as legacy_q', function ($join) use ($legacyQuestion) {
                $join->whereNull('direct_q.message_id')
                    ->where('legacy_q.message_id', '=', $legacyQuestion);
            })
            ->where('bot.sender', 'bot')
            ->where('bot.is_answered', false)
            ->whereIn('bot.topic', ['unknown', 'out_of_scope'])
            ->orderByDesc('bot.created_at')
            ->limit(10)
            ->select(['bot.message as bot_response', 'bot.topic', 'bot.created_at'])
            ->selectRaw('COALESCE(direct_q.message, legacy_q.message) as question')
            ->get()
            ->map(fn ($row) => [
                'question' => $row->question ?? '(Pertanyaan tidak tercatat)',
                'bot_response' => $row->bot_response,
                'topic' => $row->topic,
                'created_at' => Carbon::parse($row->created_at),
            ])
            ->all();

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => [
                    'total_sessions' => $totalSessions,
                    'total_user_questions' => $totalUserQuestions,
                    'total_bot_responses' => $totalBotResponses,
                    'answered_count' => $answeredCount,
                    'unanswered_count' => $unansweredCount,
                    'answered_rate_percentage' => $answeredRate,
                    'total_tokens_used' => $totalTokensUsed,
                ],
                'popular_topics' => $popularTopics,
                'recent_unanswered_questions' => $recentUnanswered,
            ],
        ]);
    }

    /**
     * Statistik kunjungan 7 hari terakhir.
     *
     * @return array<int, array{date: string, label: string, sub_label: string, views: int, unique_visitors: int}>
     */
    protected function buildDailyTraffic(int $days = 7): array
    {
        $start = now()->subDays($days - 1)->startOfDay();

        $rows = PageVisit::select(
            DB::raw('DATE(visited_at) as visit_date'),
            DB::raw('COUNT(*) as views'),
            DB::raw('COUNT(DISTINCT visitor_hash) as unique_visitors')
        )
            ->where('visited_at', '>=', $start)
            ->groupBy('visit_date')
            ->get()
            ->keyBy('visit_date');

        $dayNames = [
            0 => 'Minggu',
            1 => 'Senin',
            2 => 'Selasa',
            3 => 'Rabu',
            4 => 'Kamis',
            5 => 'Jumat',
            6 => 'Sabtu',
        ];

        $monthShort = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
            9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
        ];

        $result = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $dateObj = now()->subDays($i);
            $dateKey = $dateObj->format('Y-m-d');
            $row = $rows->get($dateKey);

            $result[] = [
                'date' => $dateKey,
                'label' => $dayNames[$dateObj->dayOfWeek],
                'sub_label' => $dateObj->format('d').' '.$monthShort[$dateObj->month],
                'views' => (int) ($row->views ?? 0),
                'unique_visitors' => (int) ($row->unique_visitors ?? 0),
            ];
        }

        return $result;
    }

    /**
     * Statistik kunjungan dikelompokkan per halaman/menu.
     *
     * @return array<int, array{page_path: string, label: string, views: int, unique_visitors: int}>
     */
    protected function buildPageTraffic(): array
    {
        $pageLabels = [
            '/' => 'Beranda',
            '/profil' => 'Profil Sekolah',
            '/guru' => 'Profil Guru',
            '/spmb' => 'Info SPMB',
            '/publikasi' => 'Galeri Kegiatan',
            '/galeri' => 'Galeri Foto',
            '/tanya-ai' => 'Tanya AI',
            '/kontak' => 'Kontak',
        ];

        $rows = PageVisit::select(
            'page_path',
            DB::raw('COUNT(*) as views'),
            DB::raw('COUNT(DISTINCT visitor_hash) as unique_visitors')
        )
            ->groupBy('page_path')
            ->get()
            ->keyBy(fn ($row) => '/'.ltrim((string) $row->page_path, '/'));

        // Setiap fitur tetap dikirim, termasuk ketika belum ada kunjungan (nilai 0).
        return collect($pageLabels)->map(function (string $label, string $path) use ($rows) {
            $row = $rows->get($path);

            return [
                'page_path' => $path,
                'label' => $label,
                'views' => (int) ($row->views ?? 0),
                'unique_visitors' => (int) ($row->unique_visitors ?? 0),
            ];
        })->values()->all();
    }

    /**
     * Statistik kunjungan 6 bulan terakhir.
     *
     * @return array<int, array{month: string, label: string, year: string, views: int, unique_visitors: int}>
     */
    protected function buildMonthlyTraffic(int $months = 6): array
    {
        $start = now()->subMonths($months - 1)->startOfMonth();

        $monthExpr = match (DB::connection()->getDriverName()) {
            'pgsql' => "TO_CHAR(visited_at, 'YYYY-MM')",
            'sqlite' => "strftime('%Y-%m', visited_at)",
            default => "DATE_FORMAT(visited_at, '%Y-%m')",
        };

        $rows = PageVisit::query()
            ->selectRaw("{$monthExpr} as visit_month, COUNT(*) as views, COUNT(DISTINCT visitor_hash) as unique_visitors")
            ->where('visited_at', '>=', $start)
            ->groupByRaw($monthExpr)
            ->get()
            ->keyBy('visit_month');

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        $result = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $dateObj = now()->subMonths($i);
            $monthKey = $dateObj->format('Y-m');
            $row = $rows->get($monthKey);

            $result[] = [
                'month' => $monthKey,
                'label' => $monthNames[$dateObj->month],
                'year' => $dateObj->format('Y'),
                'views' => (int) ($row->views ?? 0),
                'unique_visitors' => (int) ($row->unique_visitors ?? 0),
            ];
        }

        return $result;
    }
}
