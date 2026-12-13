<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatSession;
use App\Models\News;
use App\Services\ChatbotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ChatController extends Controller
{
    public function __construct(private readonly ChatbotService $chatbotService) {}

    public function start(): JsonResponse
    {
        $token = bin2hex(random_bytes(32));
        $now = now();
        $session = ChatSession::create([
            'visitor_token' => hash('sha256', $token),
            'started_at' => $now,
            'last_activity_at' => $now,
        ]);

        return $this->respond(['token' => $token, 'expires_at' => $session->expiresAt()], 201);
    }

    public function sendMessage(Request $request): JsonResponse
    {
        if ($request->has('question') && ! $request->has('message')) {
            $request->merge(['message' => $request->input('question')]);
        }
        $validated = $request->validate(['message' => ['required', 'string', 'max:2000']]);
        if ($this->chatbotService->concernsCredentials($validated['message'])) {
            return response()->json([
                'success' => false,
                'code' => 'chat_message_blocked',
                'message' => 'Akses ditolak. Chat ini hanya melayani pertanyaan seputar informasi SMA Widya Darma.',
            ], 403, ['Cache-Control' => 'no-store']);
        }

        $session = $this->activeSession($request, touch: true);
        if (! $session) {
            return $this->expired();
        }

        $lock = Cache::lock('chat:send:'.$session->session_id, 30);
        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'Pesan sebelumnya masih diproses. Tunggu sebentar sebelum mengirim lagi.',
            ], 429, ['Cache-Control' => 'no-store']);
        }

        try {
            $data = $this->chatbotService->handleQuestion($session, $validated['message']);

            return $this->respond([...$data, 'expires_at' => $session->expiresAt()]);
        } finally {
            $lock->release();
        }
    }

    public function history(Request $request): JsonResponse
    {
        $session = $this->activeSession($request);
        if (! $session) {
            return $this->expired();
        }

        $messages = $session->messages()->orderByDesc('message_id')->limit(100)
            ->get(['message_id', 'sender', 'message', 'reply_to_message_id', 'publication_ids'])->reverse()->values();
        $publicationIds = $messages->pluck('publication_ids')->flatten()->filter()->unique();
        $publications = $publicationIds->isEmpty()
            ? collect()
            : News::published()->whereKey($publicationIds->all())->get()->keyBy('news_id');
        $messages = $messages->map(fn ($message) => [
            ...$message->makeHidden('publication_ids')->toArray(),
            'publications' => collect($message->publication_ids)
                ->map(fn ($id) => $publications->get($id))
                ->filter()
                ->map($this->chatbotService->publicationCard(...))
                ->values()->all(),
        ]);

        return $this->respond(['messages' => $messages, 'expires_at' => $session->expiresAt()]);
    }

    public function end(Request $request): JsonResponse
    {
        $this->activeSession($request, close: true);

        return $this->respond([]);
    }

    private function activeSession(Request $request, bool $touch = false, bool $close = false): ?ChatSession
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }

        return DB::transaction(function () use ($token, $touch, $close) {
            $session = ChatSession::where('visitor_token', hash('sha256', $token))
                ->whereNotNull('last_activity_at')->lockForUpdate()->first();
            if (! $session || $session->ended_at) {
                return null;
            }

            $now = now();
            if ($session->expiresAt()->lte($now)) {
                $session->update(['ended_at' => $session->expiresAt()]);

                return null;
            }

            if ($close) {
                $session->update(['ended_at' => $now]);
            } elseif ($touch) {
                $session->update(['last_activity_at' => $now]);
            }

            return $session;
        }, attempts: 3);
    }

    private function respond(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status, ['Cache-Control' => 'no-store']);
    }

    private function expired(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Sesi percakapan telah berakhir.',
        ], 410, ['Cache-Control' => 'no-store']);
    }
}
