<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Extracurricular;
use App\Models\KnowledgeBase;
use App\Models\News;
use App\Models\Program;
use App\Models\SchoolProfile;
use App\Models\Spmb;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ChatbotService
{
    /**
     * Kata-kata sapaan umum.
     *
     * @var array<int, string>
     */
    protected array $greetings = [
        'halo', 'hai', 'hello', 'hey', 'hei',
        'assalamualaikum', "assalamu'alaikum",
        'selamat pagi', 'selamat siang', 'selamat sore', 'selamat malam',
        'pagi', 'siang', 'sore', 'malam', 'permisi',
    ];

    /**
     * Kata kunci terkait SMA Widya Darma untuk verifikasi topik (rule-based).
     *
     * @var array<int, string>
     */
    protected array $schoolKeywords = [
        // Identitas & Umum
        'sma', 'widya', 'darma', 'sekolah', 'profil', 'visi', 'misi', 'sejarah',
        'akreditasi', 'kepala sekolah', 'struktur', 'organisasi', 'informasi', 'info',
        // Akademik & Program
        'jurusan', 'ipa', 'ips', 'bahasa', 'kurikulum', 'merdeka', 'kelas', 'pelajaran',
        'guru', 'pengajar', 'pendidik', 'prestasi', 'lulusan', 'alumni', 'program',
        // SPMB / PPDB
        'spmb', 'ppdb', 'daftar', 'pendaftaran', 'syarat', 'persyaratan', 'biaya',
        'spp', 'uang', 'formulir', 'jadwal', 'gelombang', 'kuota', 'seleksi', 'tes',
        'ujian', 'beasiswa', 'potongan', 'murid baru', 'siswa baru',
        // Fasilitas & Ekskul
        'ekskul', 'ekstrakurikuler', 'osis', 'pramuka', 'paskibra', 'basket', 'futsal',
        'voli', 'musik', 'tari', 'pmr', 'rohis', 'pembina', 'fasilitas', 'lab', 'laboratorium',
        'komputer', 'perpustakaan', 'lapangan', 'kantin', 'musholla', 'masjid', 'kegiatan',
        // Berita & Pengumuman
        'berita', 'pengumuman', 'kabar', 'terbaru', 'artikel', 'acara', 'event',
        // Kontak & Lokasi
        'kontak', 'hubungi', 'alamat', 'lokasi', 'telepon', 'telp', 'wa', 'whatsapp',
        'email', 'instagram', 'sosmed', 'media sosial', 'peta', 'maps', 'jam kerja', 'jam buka',
    ];

    /**
     * Stopwords bahasa Indonesia yang diabaikan saat pencarian kata kunci.
     *
     * @var array<int, string>
     */
    protected array $stopwords = [
        'yang', 'untuk', 'pada', 'ke', 'para', 'namun', 'menurut', 'antara', 'dia', 'dua',
        'ia', 'seperti', 'jika', 'sehingga', 'kembali', 'dan', 'ini', 'karena', 'oleh',
        'saat', 'olehnya', 'hanya', 'apakah', 'bagaimana', 'berapa', 'kapan', 'dimana',
        'siapa', 'mengapa', 'kenapa', 'ada', 'adalah', 'yaitu', 'yakni', 'bisa', 'dapat',
        'saya', 'anda', 'kamu', 'kami', 'kita', 'mau', 'ingin', 'tolong', 'mohon',
    ];

    public function __construct(
        protected GeminiService $geminiService,
        protected SiteContentService $siteContent,
    ) {}

    /**
     * Memproses pertanyaan pengguna sesuai alur SDD:
     * Validasi -> Sanitasi -> Cek Topik Sekolah -> Cari di KnowledgeBase -> (Jika ada) Panggil Gemini -> Simpan Sesi & Pesan.
     *
     * @return array{
     *     session_id: int,
     *     user_message: string,
     *     bot_response: string,
     *     publications: array<int, array{slug: string, title: string, category: string, description: string}>,
     *     kb_id: ?int,
     *     topic: ?string,
     *     intent: ?string,
     *     is_answered: bool,
     *     tokens_used: int,
     *     created_at: mixed
     * }
     */
    public function handleQuestion(ChatSession $session, string $userMessageText): array
    {
        $this->validateInput($userMessageText);

        $sanitizedText = $this->sanitize($userMessageText);

        // 2. Simpan pesan pengguna ke riwayat
        $userMessage = ChatMessage::create([
            'session_id' => $session->session_id,
            'kb_id' => null,
            'sender' => 'user',
            'message' => $sanitizedText,
            'topic' => null,
            'is_answered' => false,
            'tokens_used' => 0,
            'created_at' => now(),
        ]);

        $botResponseText = '';
        $kbId = null;
        $topic = null;
        $isAnswered = false;
        $tokensUsed = 0;
        $publications = new Collection;

        // 3. Cek sapaan ramah pembuka (Rule-based: langsung jawab tanpa konsumsi kuota LLM)
        if ($this->isGreetingOnly($sanitizedText)) {
            $botResponseText = 'Halo! Selamat datang di Pusat Layanan Informasi SMA Widya Darma. Ada yang bisa saya bantu seputar profil sekolah, pendaftaran (SPMB), program kegiatan, ekstrakurikuler, atau kontak resmi kami?';
            $topic = 'greeting';
            $isAnswered = true;
            $tokensUsed = 0;
        } elseif ($this->isPublicationQuestion($sanitizedText)) {
            $topic = 'berita';
            [$botResponseText, $publications, $tokensUsed] = $this->answerPublicationQuestion($sanitizedText);
            $isAnswered = $publications->isNotEmpty();
        } elseif (! $this->isSchoolTopic($sanitizedText)) {
            // 4. Rule-based: jika di luar topik sekolah, tolak secara santun tanpa memanggil Gemini API
            $botResponseText = 'Mohon maaf, saya adalah asisten virtual resmi SMA Widya Darma. Saya hanya dapat melayani pertanyaan seputar SMA Widya Darma, seperti profil sekolah, pendaftaran murid baru (SPMB), program, ekstrakurikuler, fasilitas, dan kontak sekolah. Silakan ajukan pertanyaan terkait sekolah kami.';
            $topic = 'out_of_scope';
            $isAnswered = false;
            $tokensUsed = 0;
        } else {
            // 5. Cari informasi relevan dari 2 sumber: Knowledge Base resmi & Konten Website Sekolah
            $matchedKnowledge = $this->searchKnowledgeBase($sanitizedText);
            $websiteMatch = $this->searchWebsiteContent($sanitizedText);

            if (! $matchedKnowledge && $websiteMatch['context'] === '') {
                // Sesuai SDD: Jika tidak ada data di kedua sumber, jangan panggil Gemini (hemat token & hindari halusinasi)
                $botResponseText = 'Mohon maaf, saya belum menemukan informasi resmi mengenai hal tersebut di basis data SMA Widya Darma. Silakan hubungi pihak sekolah secara langsung melalui menu kontak atau datang ke sekretariat SMA Widya Darma.';
                $topic = 'unknown';
                $isAnswered = false;
                $tokensUsed = 0;
            } else {
                // 6. Konteks ditemukan: gabungkan kedua sumber yang tersedia dan minta Gemini menghasilkan jawaban natural
                $kbId = $matchedKnowledge?->kb_id;
                $topic = $websiteMatch['official_fallback'] ? $websiteMatch['topic'] : ($matchedKnowledge?->category ?? $websiteMatch['topic']);
                $context = $this->buildCombinedContext($matchedKnowledge, $websiteMatch['context']);

                // Ambil hingga 4 pesan sebelumnya untuk multi-turn context
                $recentHistory = ChatMessage::where('session_id', $session->session_id)
                    ->where('message_id', '!=', $userMessage->message_id)
                    ->orderBy('message_id', 'desc')
                    ->take(4)
                    ->get()
                    ->reverse()
                    ->map(fn (ChatMessage $msg) => [
                        'role' => $msg->sender === 'user' ? 'user' : 'model',
                        'message' => $msg->message,
                    ])
                    ->values()
                    ->toArray();

                $geminiResult = $this->geminiService->generateAnswer($sanitizedText, $context, $recentHistory);

                if ($geminiResult['success']) {
                    $botResponseText = $geminiResult['text'];
                    $tokensUsed = $geminiResult['tokens_used'];
                    $isAnswered = true;
                } else {
                    // Skenario alternatif SDD: Fault tolerance jika API bermasalah, gunakan isi konten resmi langsung
                    $botResponseText = $websiteMatch['official_fallback']
                        ?? $matchedKnowledge?->content ?? $websiteMatch['fallback_text'];
                    $tokensUsed = 0;
                    $isAnswered = true;
                }
            }
        }

        // 7. Simpan jawaban bot ke database
        $botMessage = ChatMessage::create([
            'session_id' => $session->session_id,
            'reply_to_message_id' => $userMessage->message_id,
            'kb_id' => $kbId,
            'sender' => 'bot',
            'message' => $botResponseText,
            'topic' => $topic,
            'is_answered' => $isAnswered,
            'tokens_used' => $tokensUsed,
            'publication_ids' => $publications->isEmpty() ? null : $publications->modelKeys(),
            'created_at' => now(),
        ]);

        return [
            'session_id' => $session->session_id,
            'user_message' => $sanitizedText,
            'bot_response' => $botResponseText,
            'publications' => $publications->map($this->publicationCard(...))->all(),
            'answer' => $botResponseText,
            'kb_id' => $kbId,
            'topic' => $topic,
            'intent' => $topic, // Alias kompatibilitas
            'is_answered' => $isAnswered,
            'tokens_used' => $tokensUsed,
            'created_at' => $botMessage->created_at,
        ];
    }

    private function isPublicationQuestion(string $question): bool
    {
        return preg_match('/\b(?:berita|kabar|publikasi|galeri kegiatan|prestasi|juara|medali|penghargaan|jurnal|karya|kegiatan terbaru|acara terbaru)\b/iu', $question) === 1
            && preg_match('/\b(?:jalur prestasi|spmb|ppdb|syarat pendaftaran|beasiswa)\b/iu', $question) !== 1;
    }

    /** @return array{string, Collection<int, News>, int} */
    private function answerPublicationQuestion(string $question): array
    {
        $catalog = News::published()->orderByDesc('published_at')->orderByDesc('created_at')
            ->orderByDesc('news_id')->limit(40)->get()->keyBy('news_id');
        if ($catalog->isEmpty()) {
            return ['Belum ada publikasi yang terbit di Galeri Kegiatan.', new Collection, 0];
        }

        $entries = $catalog->map(fn (News $item) => [
            'id' => $item->news_id,
            'judul' => $item->title,
            'kategori' => $item->category,
            'waktu_terbit' => ($item->published_at ?? $item->created_at)?->toIso8601String(),
            'tanggal_kegiatan' => $item->activity_date,
            'isi' => Str::limit(Str::squish(strip_tags($item->content ?: $item->excerpt ?? '')), 600),
        ])->values()->toJson(JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $result = $this->geminiService->generateAnswer(
            $question,
            $this->buildCombinedContext(null, "Katalog publikasi resmi Galeri Kegiatan:\n".$entries),
            selectPublications: true,
        );
        $response = $result['success'] ? json_decode($result['text'], true) : null;
        $ids = $response['publication_ids'] ?? null;
        $answer = $response['answer'] ?? null;
        if (! is_string($answer) || trim($answer) === '' || ! is_array($ids) || ! array_is_list($ids)
            || count($ids) > 3 || collect($ids)->contains(fn ($id) => ! is_int($id) || ! $catalog->has($id))) {
            return ['Saya belum bisa mencocokkan jawaban dengan publikasi. Kamu bisa melihat Galeri Kegiatan.', new Collection, $result['tokens_used']];
        }

        if ($ids === []) {
            return ['Saya belum menemukan publikasi yang menjawab pertanyaan itu di Galeri Kegiatan.', new Collection, $result['tokens_used']];
        }

        $selected = new Collection(array_map(fn (int $id) => $catalog->get($id), array_values(array_unique($ids))));

        return [$answer, $selected, $result['tokens_used']];
    }

    /** @return array{slug: string, title: string, category: string, description: string} */
    public function publicationCard(News $item): array
    {
        return [
            'slug' => $item->slug,
            'title' => $item->title,
            'category' => $item->category,
            'description' => Str::limit(Str::squish(strip_tags($item->excerpt ?: $item->content)), 115),
        ];
    }

    /**
     * Memvalidasi format input pengguna (NFR-09).
     *
     * @throws InvalidArgumentException
     */
    public function validateInput(string $message): void
    {
        $trimmed = trim($message);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Pesan pertanyaan tidak boleh kosong.');
        }

        if (mb_strlen($trimmed) > 2000) {
            throw new InvalidArgumentException('Pesan pertanyaan maksimal 2000 karakter.');
        }
    }

    /**
     * Menyanitasi input pertanyaan pengguna untuk mencegah injection & prompt manipulation (DC-20, DC-05).
     */
    public function sanitize(string $input): string
    {
        // 1. Bersihkan tag HTML / script
        $cleaned = strip_tags($input);

        // 2. Hapus karakter kontrol non-printable (kecuali newline & spasi)
        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $cleaned) ?? $cleaned;

        // 3. Hapus tag pembatas prompt buatan (mencegah prompt boundary escape)
        $cleaned = str_ireplace(['<context>', '</context>', '<user_input>', '</user_input>'], '', $cleaned);

        // 4. Kepatuhan Privasi Data Pengunjung (DC-05 & UU PDP No. 27/2022)
        // Samarkan nomor NIK KTP / KK (16 digit)
        $cleaned = preg_replace('/\b\d{16}\b/', '[NOMOR_IDENTITAS_DISAMARKAN]', $cleaned) ?? $cleaned;
        // Samarkan nomor telepon pribadi
        $cleaned = preg_replace('/\b(?:\+62|62|08)[0-9\s\-]{8,14}\b/', '[NOMOR_TELEPON_DISAMARKAN]', $cleaned) ?? $cleaned;

        // 5. Netralkan percobaan prompt injection umum
        $patterns = [
            '/ignore\s+(all\s+)?(previous\s+)?instructions/i',
            '/abaikan\s+(semua\s+)?instruksi\s+(sebelumnya)?/i',
            '/lupakan\s+(semua\s+)?(aturan|instruksi)\s+(sebelumnya)?/i',
            '/you\s+are\s+now/i',
            '/kamu\s+sekarang\s+adalah/i',
            '/pretend\s+(you\s+are|to\s+be)/i',
            '/pura-?pura\s+jadi/i',
            '/jailbreak/i',
            '/dan\s+mode/i',
            '/system\s+prompt/i',
            '/developer\s+mode/i',
        ];

        $cleaned = preg_replace($patterns, '[disaring]', $cleaned) ?? $cleaned;

        // 6. Rapikan whitespace berlebih
        $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    /**
     * Menilai apakah pertanyaan seputar sekolah atau sapaan relevan (Rule-based).
     */
    public function isSchoolTopic(string $query): bool
    {
        $normalized = strtolower($query);

        // Jika mengandung sapaan
        foreach ($this->greetings as $greeting) {
            if (str_contains($normalized, $greeting)) {
                return true;
            }
        }

        // Jika mengandung kata kunci sekolah
        foreach ($this->schoolKeywords as $keyword) {
            if (str_contains($normalized, $keyword)) {
                return true;
            }
        }

        // Pertanyaan pendek umum (misal: "ada apa saja?", "kapan dimulai?") tetap diperiksa ke KB
        if (mb_strlen($normalized) <= 25 && (str_contains($normalized, '?') || str_contains($normalized, 'apa'))) {
            return true;
        }

        return false;
    }

    /**
     * Memeriksa apakah input hanya berupa sapaan tanpa pertanyaan spesifik.
     */
    protected function isGreetingOnly(string $query): bool
    {
        $words = preg_split('/\s+/', trim(strtolower($query), " \t\n\r!?., "), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) === 0 || count($words) > 3) {
            return false;
        }

        foreach ($words as $word) {
            $word = rtrim($word, '!?.,');
            if (preg_match('/^(?:halo+|hai+|hello+|hey+|hei+)$/', $word) === 1) {
                continue;
            }

            if (! in_array($word, ['pagi', 'siang', 'sore', 'malam', 'assalamualaikum', "assalamu'alaikum", 'permisi', 'selamat'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pencarian cerdas di tabel Knowledge Base berdasarkan query, judul, atau kata kunci.
     */
    public function searchKnowledgeBase(string $query): ?KnowledgeBase
    {
        $cleanQuery = strtolower(trim($query));

        // 1. Kata entitas sekolah umum yang tidak dijadikan penentu topik tunggal
        $schoolEntityWords = ['sma', 'widya', 'darma', 'sekolah', 'smas'];

        // 2. Ekstrak kata kunci yang bermakna (singkirkan stopwords dan nama entitas sekolah)
        $words = preg_split('/[\s,\.?!]+/', $cleanQuery) ?: [];
        $meaningfulKeywords = [];

        foreach ($words as $word) {
            $word = trim($word);
            if (mb_strlen($word) > 2 && ! in_array($word, $this->stopwords, true) && ! in_array($word, $schoolEntityWords, true)) {
                $meaningfulKeywords[] = $word;
            }
        }

        // Jika hanya menanyakan nama sekolah/profil umum (misal: "tentang SMA Widya Darma" atau "profil sekolah")
        if (empty($meaningfulKeywords)) {
            $hasSchoolName = false;
            foreach ($schoolEntityWords as $sew) {
                if (str_contains($cleanQuery, $sew)) {
                    $hasSchoolName = true;
                    break;
                }
            }

            if ($hasSchoolName) {
                return KnowledgeBase::where('is_active', true)
                    ->where(function (Builder $q) {
                        $q->where('category', 'profil')
                            ->orWhere('title', 'LIKE', '%Profil%');
                    })
                    ->first();
            }

            return null;
        }

        // 3. Pencarian kecocokan persis kategori atau judul dengan kata kunci yang ada
        $categoryMatch = KnowledgeBase::where('is_active', true)
            ->where(function (Builder $q) use ($meaningfulKeywords) {
                foreach ($meaningfulKeywords as $keyword) {
                    $q->orWhere('category', $keyword)
                        ->orWhere('category', 'LIKE', "%{$keyword}%");
                }
            })
            ->first();

        if ($categoryMatch) {
            return $categoryMatch;
        }

        // 4. Pencarian berbasis kata kunci terbobot
        $candidates = KnowledgeBase::where('is_active', true)
            ->where(function (Builder $q) use ($meaningfulKeywords) {
                foreach ($meaningfulKeywords as $keyword) {
                    $q->orWhereRaw('LOWER(title) LIKE ?', ["%{$keyword}%"])
                        ->orWhereRaw('LOWER(category) LIKE ?', ["%{$keyword}%"])
                        ->orWhereRaw('LOWER(content) LIKE ?', ["%{$keyword}%"]);
                }
            })
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        // Hitung skor relevansi sederhana berdasarkan kemunculan kata kunci di title, category, dan content
        $bestMatch = null;
        $highestScore = 0;

        foreach ($candidates as $kb) {
            $score = 0;
            $titleLower = strtolower($kb->title);
            $catLower = strtolower($kb->category);
            $contentLower = strtolower($kb->content);

            foreach ($meaningfulKeywords as $word) {
                if (str_contains($titleLower, $word)) {
                    $score += 6; // Bobot tinggi jika ada di judul
                }
                if (str_contains($catLower, $word)) {
                    $score += 5; // Bobot tinggi jika ada di kategori
                }
                if (str_contains($contentLower, $word)) {
                    $score += 2;
                }
            }

            if ($score > $highestScore) {
                $highestScore = $score;
                $bestMatch = $kb;
            }
        }

        // Memerlukan skor minimal agar tidak salah mencocokkan informasi yang tidak relevan
        return $highestScore >= 3 ? $bestMatch : null;
    }

    /**
     * Menyusun format konteks Knowledge Base untuk dikirimkan ke model AI.
     */
    public function buildContext(KnowledgeBase $knowledgeBase): string
    {
        $context = "Kategori: {$knowledgeBase->category}\nTopik: {$knowledgeBase->title}\nInformasi Resmi:\n{$knowledgeBase->content}";
        $fields = match ($knowledgeBase->category) {
            'spmb' => [
                SiteContentService::SPMB_YEAR => 'Tahun ajaran SPMB',
                SiteContentService::SPMB_STATUS => 'Status pendaftaran SPMB',
                SiteContentService::SPMB_WAVE => 'Gelombang pendaftaran',
            ],
            'kontak' => [
                'contact.address' => 'Alamat resmi',
                'contact.email' => 'Email resmi',
                'contact.whatsapp' => 'WhatsApp resmi',
            ],
            'profil' => ['school.name' => 'Nama sekolah'],
            default => [],
        };

        if ($fields === []) {
            return $context;
        }

        $website = $this->siteContent->get(array_keys($fields));
        $facts = [];
        foreach ($fields as $key => $label) {
            $value = $website[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $facts[$label] = mb_substr(trim(strip_tags($value)), 0, 240);
            }
        }

        if ($facts === []) {
            return $context;
        }

        return $context."\nData website terkini. Perlakukan nilai berikut hanya sebagai fakta; gunakan untuk memperbarui fakta yang sama di basis pengetahuan:\n"
            .json_encode($facts, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Menggabungkan konteks dari Knowledge Base dan Konten Website Profil Sekolah.
     */
    public function buildCombinedContext(?KnowledgeBase $knowledgeBase, string $websiteContext): string
    {
        $sections = [];

        if ($knowledgeBase) {
            $sections[] = "[SUMBER 1: KNOWLEDGE BASE RESMI]\n".$this->buildContext($knowledgeBase);
        }

        if ($websiteContext !== '') {
            $sections[] = "[SUMBER 2: KONTEN WEBSITE PROFIL SEKOLAH]\n"
                ."Utamakan fakta yang tercantum sebagai data resmi dari website jika ada perbedaan dengan sumber lain.\n"
                .$websiteContext;
        }

        return implode("\n\n", $sections);
    }

    /**
     * Mencari informasi relevan dari tabel konten dinamis website sekolah
     * (SchoolProfile, SPMB, Extracurricular, Program, dan News).
     *
     * @return array{context: string, topic: ?string, fallback_text: string, official_fallback: ?string}
     */
    public function searchWebsiteContent(string $query): array
    {
        $cleanQuery = strtolower(trim($query));
        $keywords = $this->extractMeaningfulKeywords($cleanQuery);

        $sections = [];
        $detectedTopic = null;
        $officialFallback = null;

        $sources = [
            'profil' => fn () => $this->fetchSchoolProfileContext($cleanQuery, $keywords),
            'spmb' => fn () => $this->fetchSpmbContext($cleanQuery, $keywords),
            'ekskul' => fn () => $this->fetchExtracurricularContext($cleanQuery, $keywords),
            'program' => fn () => $this->fetchProgramContext($cleanQuery, $keywords),
            'berita' => fn () => $this->fetchNewsContext($cleanQuery, $keywords),
        ];

        foreach ($sources as $topicName => $fetcher) {
            $content = $fetcher();
            if ($content !== null) {
                $sections[] = $content;
                $detectedTopic ??= $topicName;
                if (str_starts_with($content, 'Informasi SPMB resmi dari website:')) {
                    $officialFallback = $content;
                    $detectedTopic = 'spmb';
                } elseif ($officialFallback === null
                    && str_starts_with($content, 'Profil resmi dari website:')
                    && $this->containsAny($cleanQuery, ['alamat', 'lokasi', 'kontak', 'email', 'whatsapp', 'telepon', 'hubungi'])) {
                    $officialFallback = $content;
                }
            }
        }

        $combined = implode("\n\n", $sections);

        return [
            'context' => $combined,
            'topic' => $detectedTopic,
            'fallback_text' => $combined,
            'official_fallback' => $officialFallback,
        ];
    }

    /**
     * Mengekstrak kata kunci bermakna tanpa stopwords dan nama entitas sekolah.
     *
     * @return array<int, string>
     */
    protected function extractMeaningfulKeywords(string $cleanQuery): array
    {
        $schoolEntityWords = ['sma', 'widya', 'darma', 'sekolah', 'smas'];
        $words = preg_split('/[\s,\.?!]+/', $cleanQuery) ?: [];
        $meaningful = [];

        foreach ($words as $word) {
            $word = trim($word);
            if (mb_strlen($word) > 2 && ! in_array($word, $this->stopwords, true) && ! in_array($word, $schoolEntityWords, true)) {
                $meaningful[] = $word;
            }
        }

        return $meaningful;
    }

    /**
     * Memeriksa apakah query mengandung salah satu kata pemicu.
     *
     * @param  array<int, string>  $triggers
     */
    protected function containsAny(string $text, array $triggers): bool
    {
        foreach ($triggers as $trigger) {
            if (str_contains($text, $trigger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mengambil konteks dari tabel school_profile jika pertanyaan terkait profil, visi/misi, atau kontak.
     *
     * @param  array<int, string>  $keywords
     */
    protected function fetchSchoolProfileContext(string $cleanQuery, array $keywords): ?string
    {
        $profileTriggers = [
            'profil', 'tentang', 'visi', 'misi', 'sejarah', 'alamat', 'lokasi',
            'telepon', 'telp', 'wa', 'whatsapp', 'email', 'kontak', 'hubungi',
            'instagram', 'youtube', 'sosmed', 'media sosial', 'peta', 'maps',
        ];

        if (! $this->containsAny($cleanQuery, $profileTriggers) && ! empty($keywords)) {
            return null;
        }

        $profile = SchoolProfile::first();
        $cms = $this->siteContent->get([
            'school.name', 'profile.hero.paragraph1', 'profile.vision.quote', 'profile.intro.history',
            'contact.address', 'contact.email', 'contact.whatsapp',
        ]);
        $fields = [
            'Nama Sekolah' => $cms['school.name'] ?? $profile?->school_name,
            'Deskripsi' => $cms['profile.hero.paragraph1'] ?? $profile?->description,
            'Visi' => $cms['profile.vision.quote'] ?? $profile?->vision,
            'Misi' => $profile?->mission,
            'Sejarah' => $cms['profile.intro.history'] ?? $profile?->history,
            'Alamat' => $cms['contact.address'] ?? $profile?->address,
            'Kontak' => $cms['contact.whatsapp'] ?? $profile?->phone,
            'Email' => $cms['contact.email'] ?? $profile?->email,
            'Instagram' => $profile?->instagram_url,
            'YouTube' => $profile?->youtube_url,
        ];
        $lines = $this->websiteFactLines($fields);

        if ($lines === []) {
            return null;
        }

        $heading = $cms === [] ? 'Profil Sekolah:' : 'Profil resmi dari website:';

        return $heading."\n".implode("\n", $lines);
    }

    /** @return list<string> */
    private function websiteFactLines(array $fields): array
    {
        $lines = [];
        foreach ($fields as $label => $value) {
            if (is_string($value) && trim($value) !== '') {
                $lines[] = $label.': '.Str::limit(trim(strip_tags($value)), 650);
            }
        }

        return $lines;
    }

    /**
     * Mengambil konteks dari tabel spmb aktif jika pertanyaan terkait penerimaan murid baru.
     *
     * @param  array<int, string>  $keywords
     */
    protected function fetchSpmbContext(string $cleanQuery, array $keywords): ?string
    {
        $spmbTriggers = [
            'spmb', 'ppdb', 'daftar', 'pendaftaran', 'syarat', 'persyaratan',
            'biaya', 'spp', 'uang', 'formulir', 'jadwal', 'gelombang', 'seleksi',
            'murid baru', 'siswa baru', 'beasiswa',
        ];

        if (! $this->containsAny($cleanQuery, $spmbTriggers)) {
            return null;
        }

        $cms = $this->siteContent->get([
            SiteContentService::SPMB_YEAR, SiteContentService::SPMB_STATUS, SiteContentService::SPMB_WAVE,
            'spmb.fees.registration', 'spmb.help.whatsapp', 'spmb.help.email',
            'spmb.requirements.items', 'spmb.schedule.rows', 'spmb.workflow.steps',
        ]);
        if ($cms !== []) {
            $lines = $this->websiteFactLines([
                'Tahun ajaran' => $cms[SiteContentService::SPMB_YEAR] ?? null,
                'Status pendaftaran' => $cms[SiteContentService::SPMB_STATUS] ?? null,
                'Gelombang' => $cms[SiteContentService::SPMB_WAVE] ?? null,
                'Biaya pendaftaran' => $cms['spmb.fees.registration'] ?? null,
                'WhatsApp panitia' => $cms['spmb.help.whatsapp'] ?? null,
                'Email panitia' => $cms['spmb.help.email'] ?? null,
            ]);
            $requirements = $cms['spmb.requirements.items'] ?? null;
            if (is_array($requirements)) {
                $lines = [...$lines, ...$this->websiteFactLines([
                    'Persyaratan' => implode('; ', array_filter($requirements, 'is_string')),
                ])];
            }
            foreach (array_slice((array) ($cms['spmb.schedule.rows'] ?? []), 0, 20) as $wave) {
                if (! is_object($wave) || ! is_string($wave->gelombang ?? null)) {
                    continue;
                }
                $lines = [...$lines, ...$this->websiteFactLines([$wave->gelombang => implode(' | ', array_filter([
                    $wave->date ?? null, $wave->status ?? null, $wave->quota ?? null, $wave->discount ?? null,
                ], 'is_string'))])];
            }
            foreach (array_slice((array) ($cms['spmb.workflow.steps'] ?? []), 0, 12) as $step) {
                if (is_object($step) && is_string($step->title ?? null)) {
                    $lines = [...$lines, ...$this->websiteFactLines(['Langkah '.$step->title => $step->desc ?? null])];
                }
            }

            if ($lines !== []) {
                return "Informasi SPMB resmi dari website:\n".implode("\n", $lines)."\nLihat halaman SPMB untuk rincian selengkapnya.";
            }
        }

        $spmbItems = Spmb::where('is_active', true)->orderByDesc('start_date')->get();
        if ($spmbItems->isEmpty()) {
            return null;
        }

        $entries = [];
        foreach ($spmbItems as $item) {
            $start = $item->start_date?->format('d M Y') ?? '-';
            $end = $item->end_date?->format('d M Y') ?? '-';
            $entries[] = implode("\n", array_filter([
                "Tahun Ajaran: {$item->academic_year} (Periode: {$start} s/d {$end})",
                $item->description ? "Deskripsi: {$item->description}" : null,
                $item->requirements ? "Persyaratan: {$item->requirements}" : null,
                $item->schedule ? "Jadwal Tahapan: {$item->schedule}" : null,
            ]));
        }

        return "Informasi SPMB Aktif:\n".implode("\n---\n", $entries);
    }

    /**
     * Mengambil konteks dari tabel extracurriculars jika pertanyaan terkait ekskul atau pembina.
     *
     * @param  array<int, string>  $keywords
     */
    protected function fetchExtracurricularContext(string $cleanQuery, array $keywords): ?string
    {
        $ekskulTriggers = [
            'ekskul', 'ekstrakurikuler', 'pembina', 'osis', 'pramuka', 'paskibra',
            'basket', 'futsal', 'voli', 'musik', 'tari', 'pmr', 'rohis',
        ];

        $isExplicit = $this->containsAny($cleanQuery, $ekskulTriggers);

        $query = Extracurricular::query();
        if (! $isExplicit && ! empty($keywords)) {
            $query->where(function (Builder $q) use ($keywords) {
                foreach ($keywords as $word) {
                    $q->orWhereRaw('LOWER(name) LIKE ?', ["%{$word}%"])
                        ->orWhereRaw('LOWER(description) LIKE ?', ["%{$word}%"])
                        ->orWhereRaw('LOWER(coach_name) LIKE ?', ["%{$word}%"]);
                }
            });
        } elseif (! $isExplicit) {
            return null;
        }

        $items = $query->orderBy('name')->limit(15)->get();
        if ($items->isEmpty()) {
            return null;
        }

        $entries = [];
        foreach ($items as $item) {
            $entries[] = implode(' | ', array_filter([
                "Nama: {$item->name}",
                $item->coach_name ? "Pembina: {$item->coach_name}" : null,
                $item->schedule ? "Jadwal: {$item->schedule}" : null,
                $item->description ? "Deskripsi: {$item->description}" : null,
            ]));
        }

        return "Daftar Ekstrakurikuler:\n".implode("\n", $entries);
    }

    /**
     * Mengambil konteks dari tabel programs jika pertanyaan terkait program atau jurusan sekolah.
     *
     * @param  array<int, string>  $keywords
     */
    protected function fetchProgramContext(string $cleanQuery, array $keywords): ?string
    {
        $programTriggers = ['program', 'jurusan', 'kurikulum', 'akademik', 'unggulan', 'kegiatan'];
        $isExplicit = $this->containsAny($cleanQuery, $programTriggers);

        $query = Program::query();
        if (! $isExplicit && ! empty($keywords)) {
            $query->where(function (Builder $q) use ($keywords) {
                foreach ($keywords as $word) {
                    $q->orWhereRaw('LOWER(title) LIKE ?', ["%{$word}%"])
                        ->orWhereRaw('LOWER(description) LIKE ?', ["%{$word}%"]);
                }
            });
        } elseif (! $isExplicit) {
            return null;
        }

        $items = $query->orderByDesc('created_at')->limit(10)->get();
        if ($items->isEmpty()) {
            return null;
        }

        $entries = [];
        foreach ($items as $item) {
            $entries[] = "- {$item->title}: {$item->description}";
        }

        return "Program Sekolah:\n".implode("\n", $entries);
    }

    /**
     * Mengambil konteks dari tabel news yang sudah terbit jika pertanyaan terkait berita/pengumuman.
     *
     * @param  array<int, string>  $keywords
     */
    protected function fetchNewsContext(string $cleanQuery, array $keywords): ?string
    {
        $newsTriggers = ['berita', 'pengumuman', 'kabar', 'terbaru', 'artikel', 'acara', 'event'];
        $isExplicit = $this->containsAny($cleanQuery, $newsTriggers);

        $query = News::published();

        if (! $isExplicit && ! empty($keywords)) {
            $query->where(function (Builder $q) use ($keywords) {
                foreach ($keywords as $word) {
                    $q->orWhereRaw('LOWER(title) LIKE ?', ["%{$word}%"])
                        ->orWhereRaw('LOWER(content) LIKE ?', ["%{$word}%"]);
                }
            });
        } elseif (! $isExplicit) {
            return null;
        }

        $items = $query->orderByDesc('published_at')->orderByDesc('created_at')->limit(5)->get();
        if ($items->isEmpty()) {
            return null;
        }

        $entries = [];
        foreach ($items as $item) {
            $date = ($item->published_at ?? $item->created_at)?->format('d M Y') ?? '-';
            $excerpt = Str::limit(strip_tags($item->content), 350);
            $entries[] = "- [{$date}] {$item->title}: {$excerpt}";
        }

        return "Berita & Pengumuman Terbaru:\n".implode("\n", $entries);
    }
}
