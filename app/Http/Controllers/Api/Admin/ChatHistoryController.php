<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ChatHistoryController extends Controller
{
    public function index(): JsonResponse
    {
        $questions = DB::table('chat_messages as question')
            ->where('question.sender', 'user');

        $legacyReply = DB::table('chat_messages as older_reply')
            ->select('older_reply.message_id')
            ->whereColumn('older_reply.session_id', 'question.session_id')
            ->where('older_reply.sender', 'bot')
            ->whereNull('older_reply.reply_to_message_id')
            ->whereColumn('older_reply.message_id', '>', 'question.message_id')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('chat_messages as next_question')
                    ->whereColumn('next_question.session_id', 'question.session_id')
                    ->where('next_question.sender', 'user')
                    ->whereColumn('next_question.message_id', '>', 'question.message_id')
                    ->whereColumn('next_question.message_id', '<', 'older_reply.message_id');
            })
            ->orderBy('older_reply.message_id')->limit(1);

        $page = (clone $questions)
            ->leftJoin('chat_messages as reply', 'reply.reply_to_message_id', '=', 'question.message_id')
            ->leftJoin('chat_messages as legacy', function ($join) use ($legacyReply) {
                $join->whereNull('reply.message_id')->where('legacy.message_id', '=', $legacyReply);
            })
            ->orderByDesc('question.message_id')
            ->select(['question.message_id', 'question.created_at'])
            ->selectRaw('question.message as question, coalesce(reply.message, legacy.message) as answer')
            ->paginate(20)
            ->through(function ($row) {
                $row->created_at = Carbon::parse($row->created_at)->toIso8601String();

                return $row;
            });

        $normalized = "LOWER(TRIM(REPLACE(REPLACE(REPLACE(question.message, '?', ''), '!', ''), '.', '')))";
        $popular = $questions->where('question.created_at', '>=', now()->subDays(30))
            ->whereRaw("$normalized <> ''")
            ->selectRaw('MIN(question.message) as question, COUNT(*) as total')
            ->groupByRaw($normalized)
            ->orderByDesc('total')
            ->orderBy('question')
            ->limit(10)->get();

        $topics = DB::table('chat_messages as reply')
            ->join('chat_messages as question', 'question.message_id', '=', 'reply.reply_to_message_id')
            ->where('reply.sender', 'bot')
            ->where('question.sender', 'user')
            ->where('question.created_at', '>=', now()->subDays(30))
            ->whereNotIn('reply.topic', ['greeting', 'thanks', 'safety_crisis', 'out_of_scope', 'unknown', ''])
            ->selectRaw('LOWER(reply.topic) as topic, COUNT(DISTINCT question.message_id) as total')
            ->groupByRaw('LOWER(reply.topic)')
            ->orderByDesc('total')->orderBy('topic')->limit(10)->get();

        return response()->json([
            'success' => true,
            'data' => ['history' => $page, 'popular' => $popular, 'topics' => $topics],
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
