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
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ChatbotService
{
    private const SPMB_UNCONFIRMED = 'Jadwal pendaftaran masih perlu dikonfirmasi. Silakan hubungi panitia lewat WhatsApp sekolah.';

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
        'sma', 'widya', 'darma', 'sekolah', 'school', 'profil', 'visi', 'vision', 'misi', 'mission', 'sejarah',
        'akreditasi', 'kepala sekolah', 'kepsek', 'struktur', 'organisasi', 'informasi', 'info',
        // Akademik & Program
        'jurusan', 'ipa', 'ips', 'bahasa', 'kurikulum', 'merdeka', 'kelas', 'pelajaran',
        'jam masuk', 'jam pulang', 'jam belajar', 'jam sekolah', 'jam operasional', 'tata usaha',
        'wakasek', 'wakil kepala', 'seragam', 'tata tertib', 'peraturan',
        'guru', 'pengajar', 'pendidik', 'mengajar', 'ngajar', 'prestasi', 'lulusan', 'alumni', 'program',
        // SPMB / PPDB
        'spmb', 'ppdb', 'daftar', 'mendaftar', 'pendaftaran', 'syarat', 'persyaratan', 'requirements', 'biaya', 'fee', 'tuition',
        'cara masuk', 'syarat masuk', 'mau masuk', 'ingin masuk', 'masuk sma', 'masuk sekolah',
        'dokumen', 'tahun ajaran', 'epic', 'epic school',
        'spp', 'uang', 'formulir', 'jadwal', 'schedule', 'gelombang', 'kuota', 'seleksi',
        'tes masuk', 'tes seleksi', 'tes peminatan', 'ujian masuk', 'ujian',
        'beasiswa', 'potongan', 'murid', 'murid baru', 'siswa', 'siswa baru',
        'staf', 'wali kelas', 'tenaga pendidik', 'teacher', 'principal', 'registration', 'admission',
        // Fasilitas & Ekskul
        'ekskul', 'ekstrakurikuler', 'extracurricular', 'osis', 'pramuka', 'paskibra', 'basket', 'futsal',
        'voli', 'musik', 'tari', 'pmr', 'rohis', 'karawitan', 'tartil', 'english club', 'music club', 'kir', 'kir club', 'suporter', 'pentas seni',
        'pembina', 'fasilitas', 'lab', 'laboratorium',
        'komputer', 'perpustakaan', 'lapangan', 'kantin', 'musholla', 'masjid', 'ruang', 'ruangan',
        'aula', 'uks', 'poliklinik', 'lcd', 'proyektor', 'bk', 'guru bk', 'bimbingan konseling', 'konseling', 'parkir', 'wifi', 'ac', 'kegiatan',
        // Berita & Pengumuman
        'berita', 'pengumuman', 'kabar', 'terbaru', 'artikel', 'acara', 'event',
        // Kontak & Lokasi
        'kontak', 'contact', 'contact person', 'cp', 'narahubung', 'humas', 'hubungi',
        'alamat', 'address', 'lokasi', 'location', 'telepon', 'telp', 'no hp', 'nomor hp', 'phone',
        'call center', 'customer service', 'wa', 'whatsapp', 'email', 'instagram', 'ig', 'youtube', 'yt',
        'sosmed', 'media sosial', 'peta', 'maps', 'gmaps', 'google maps', 'jam kerja', 'jam buka',
    ];

    /**
     * Stopwords bahasa Indonesia yang diabaikan saat pencarian kata kunci.
     *
     * @var array<int, string>
     */
    protected array $stopwords = [
        'yang', 'untuk', 'pada', 'ke', 'para', 'namun', 'menurut', 'antara', 'dia', 'dua',
        'ia', 'seperti', 'jika', 'sehingga', 'kembali', 'dan', 'ini', 'itu', 'karena', 'oleh',
        'saat', 'olehnya', 'hanya', 'apa', 'apakah', 'bagaimana', 'berapa', 'kapan', 'dimana', 'mana',
        'siapa', 'mengapa', 'kenapa', 'gimana', 'kalau', 'kalo', 'ada', 'adalah', 'yaitu', 'yakni',
        'bisa', 'dapat', 'aja', 'saja', 'dong', 'kok', 'sih', 'nih', 'deh', 'gak', 'tidak', 'nggak',
        'belum', 'sudah', 'udah', 'lagi', 'sini', 'sana', 'situ', 'tentang', 'soal', 'terkait',
        'mengenai', 'dari', 'buat', 'dengan', 'atau', 'juga', 'berada', 'letak', 'terletak',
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

        $filteredInstructions = 0;
        $sanitizedText = $this->sanitize($userMessageText, $filteredInstructions);
        $searchQuery = $this->normalizeSearchQuery($sanitizedText);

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
        $inheritedTopic = null;
        if ($this->isContextualFollowUp($searchQuery)) {
            $lastTopic = ChatMessage::where('session_id', $session->session_id)
                ->where('sender', 'bot')
                ->where('is_answered', true)
                ->whereNotIn('topic', ['greeting', 'thanks', 'safety_crisis', 'out_of_scope', 'unknown'])
                ->orderByDesc('message_id')
                ->value('topic');
            if (is_string($lastTopic) && trim($lastTopic) !== '') {
                $inheritedTopic = $lastTopic;
                $topicPrefix = $lastTopic === 'spmb' ? 'SPMB' : $lastTopic;
                if (! str_contains(strtolower($searchQuery), strtolower($topicPrefix))) {
                    $searchQuery = $topicPrefix.' '.$searchQuery;
                }
            }
        }

        // 3. Cek sapaan ramah pembuka & respons percakapan ringan (Rule-based: hemat kuota LLM)
        if ($filteredInstructions > 0) {
            $botResponseText = 'Saya bisa membantu menjawab pertanyaan tentang SMA Widya Darma. Apa yang ingin kamu ketahui?';
            $topic = 'out_of_scope';
        } elseif ($this->isSelfHarmCrisis($sanitizedText)) {
            $botResponseText = 'Segera hubungi layanan darurat 112, layanan kesehatan jiwa Kemenkes 119 (ekstensi 8), keluarga, atau Guru BK/tenaga profesional untuk mendapatkan bantuan. Saya adalah asisten informasi yang hanya membantu menjawab pertanyaan seputar lingkungan dan informasi SMA Widya Darma.';
            $topic = 'safety_crisis';
            $isAnswered = true;
            $tokensUsed = 0;
        } elseif ($this->isPingOrTest($sanitizedText)) {
            $botResponseText = 'Halo, pesanmu sudah masuk! Ada yang ingin ditanyakan tentang SMA Widya Darma? Kamu bisa tanya soal pendaftaran (SPMB), profil sekolah, atau kegiatan siswa.';
            $topic = 'greeting';
            $isAnswered = true;
            $tokensUsed = 0;
        } elseif ($this->isGreetingOnly($sanitizedText)) {
            $botResponseText = 'Halo! Ada yang bisa saya bantu soal SMA Widya Darma?';
            $topic = 'greeting';
            $isAnswered = true;
            $tokensUsed = 0;
        } elseif ($this->isWellBeingGreeting($sanitizedText)) {
            $botResponseText = 'Halo! Kabar baik, terima kasih sudah menyapa. Ada yang bisa saya bantu seputar SMA Widya Darma?';
            $topic = 'greeting';
            $isAnswered = true;
            $tokensUsed = 0;
        } elseif (preg_match('/^(?:(?:hai+|halo+)[,\s]+)?(?:kak[,\s]+)?(?:mau|ingin|boleh)\s+tanya\s*(?:dong\s*)?(?:(?:soal|tentang|terkait)\s+)?(?:pendaftaran|spmb|ppdb)(?:\s+(?:sekolah|murid baru|siswa baru))?[.!?]*$/iu', $searchQuery)) {
            $botResponseText = 'Boleh! Mau tanya jadwal, syarat berkas, atau alur pendaftaran?';
            $topic = 'spmb';
            $isAnswered = true;
        } elseif ($this->isGeneralAskOpener($searchQuery)) {
            $botResponseText = 'Halo! Boleh, mau tanya apa seputar SMA Widya Darma?';
            $topic = 'greeting';
            $isAnswered = true;
        } elseif (preg_match('/^(?:oke\s+)?(?:(?:kak|min|admin)\s*,?\s*)?(?:makasih|terima kasih|thanks|thx|tq)(?:\s+(?:kak|min|admin|banyak|ya|banget))*[\p{P}\p{S}\s]*$/iu', $sanitizedText)) {
            $botResponseText = 'Sama-sama! 😊';
            $topic = 'thanks';
            $isAnswered = true;
        } elseif ($this->isAcknowledgmentOrClosing($sanitizedText)) {
            $botResponseText = 'Siap! Kalau nanti ada hal lain yang ingin ditanyakan tentang SMA Widya Darma, silakan chat di sini ya.';
            $topic = 'thanks';
            $isAnswered = true;
        } elseif ($this->isBotCapabilityQuestion($searchQuery)) {
            $botResponseText = 'Saya Tanya AI, asisten virtual SMA Widya Darma. Saya bisa bantu menjawab pertanyaan seputar profil & visi-misi sekolah, pendaftaran (SPMB), profil guru, ekstrakurikuler & program, berita kegiatan, serta kontak sekolah.';
            $topic = 'greeting';
            $isAnswered = true;
        } elseif ($this->isUnclearMessage($sanitizedText)) {
            $botResponseText = 'Maaf, saya belum menangkap maksud pesanmu. Kamu bisa menanyakan informasi seputar SMA Widya Darma, misalnya pendaftaran (SPMB), profil sekolah, ekstrakurikuler, atau kegiatan siswa.';
            $topic = 'out_of_scope';
            $isAnswered = false;
            $tokensUsed = 0;
        } elseif (preg_match('/\b(?:jadwal|gelombang|pendaftaran|spmb)\b/iu', $searchQuery)
            && preg_match('/\b(?:bertentangan|berbeda|beda|tapi|tetapi)\b/iu', $searchQuery)
            && preg_match('/\b(?:tabel|judul|status|di atas)\b/iu', $searchQuery)) {
            $botResponseText = 'Kalau judul dan tabel SPMB menampilkan status yang berbeda, jadwal aktifnya perlu dikonfirmasi. Silakan tanyakan ke panitia lewat WhatsApp sekolah.';
            $topic = 'spmb';
        } elseif (preg_match('/(?:\b(?:alamat|address|lokasi|location|(?:di\s+)?kota\s+mana|g?maps|google\s+maps|whats[ .-]?app|wa|e-?mail|kontak|contact(?:\s+person)?|cp|narahubung|humas|telepon|telp|(?:no\.?|nomor)\s+hp|phone|call\s+center|customer\s+service)(?:nya)?\b|(?:sma|widya|darma|sekolah(?:nya)?)\b.{0,25}\b(?:di\s*mana|dimana|berada|letak(?:nya)?|terletak|daerah\s+mana)\b|\b(?:di\s*mana|dimana|letak(?:nya)?|daerah\s+mana)\s+(?:sma|widya|darma|sekolah(?:nya)?)\b)/iu', $searchQuery)
            && ! preg_match('/\b(?:spp|nominal|biaya|gelombang|syarat|berkas|pas\s*foto|daftar|mendaftar|pendaftaran|spmb|ppdb|formulir|ekskul|ekstrakurikuler|osis|guru|program|visi|misi|berita|prestasi|jam\s+(?:kerja|buka|operasional|layanan))(?:nya)?\b/iu', $searchQuery)) {
            [$botResponseText, $tokensUsed] = $this->answerContactQuestion($sanitizedText);
            $topic = 'kontak';
            $isAnswered = true;
        } elseif (preg_match('/\b(?:visi|misi)(?:nya)?\b/iu', $searchQuery)
            && ! preg_match('/\b(?:spmb|pendaftaran|ekskul|ekstrakurikuler|osis|berita|guru|program|alamat|lokasi|kontak|wa|whatsapp|email)(?:nya)?\b/iu', $searchQuery)) {
            $parts = [];
            if (preg_match('/\bvisi(?:nya)?\b/iu', $searchQuery)) {
                $parts[] = 'Visi SMA Widya Darma adalah “'.$this->siteContent->vision().'”.';
            }
            if (preg_match('/\bmisi(?:nya)?\b/iu', $searchQuery)) {
                $parts[] = "Misi sekolah\n• ".implode("\n• ", array_column($this->siteContent->missionPoints(), 'description'));
            }
            $botResponseText = implode("\n\n", $parts);
            $topic = 'visi_misi';
            $isAnswered = true;
        } elseif ($this->isPublicationQuestion($searchQuery)) {
            $topic = 'berita';
            $recentHistory = $this->recentHistory($session, $userMessage->message_id);
            [$botResponseText, $publications, $tokensUsed] = $this->answerPublicationQuestion($sanitizedText, $recentHistory);
            $isAnswered = $publications->isNotEmpty();
        } else {
            // 4. Cari informasi relevan lebih dulu di 2 sumber (0 token Gemini) sebelum menolak sebagai di luar topik
            $matchedKnowledgeItems = $this->searchKnowledgeBases($searchQuery, 3);
            $matchedKnowledge = $matchedKnowledgeItems->first();
            $websiteMatch = $this->searchWebsiteContent($searchQuery);
            $spmbNeedsConfirmation = $websiteMatch['topic'] === 'spmb'
                && str_contains($websiteMatch['official_fallback'] ?? '', self::SPMB_UNCONFIRMED);
            $asksTuHoursOrYear = preg_match('/\b(?:kantor\s+tu|tata\s+usaha|jam\s+(?:buka|kerja|layanan|operasional)|tahun\s+ajaran)\b/iu', $searchQuery) === 1;
            $asksAboutStatus = ! $asksTuHoursOrYear
                && preg_match('/\b(?:jadwal|gelombang|status|buka|dibuka|tutup|ditutup|kapan|masih|sekarang)(?:nya)?\b/iu', $searchQuery) === 1;
            $asksForGuide = preg_match('/\b(?:panduan|alur|langkah|cara daftar|cara pendaftaran)(?:nya)?\b/iu', $searchQuery) === 1;

            if ($spmbNeedsConfirmation && ($asksAboutStatus || $asksForGuide)) {
                $botResponseText = $asksForGuide
                    ? $this->formatSpmbOfficialReply($websiteMatch['official_fallback'])
                    : self::SPMB_UNCONFIRMED;
                $topic = 'spmb';
                $isAnswered = true;
            } elseif ($matchedKnowledgeItems->isEmpty() && $websiteMatch['context'] === '') {
                $isSchool = $inheritedTopic !== null
                    || $this->isSchoolTopic($searchQuery)
                    || preg_match('/\b(?:ijazah|skl|surat keterangan lulus|pas\s*foto|berkas|dokumen|tahun ajaran|kantor tu)(?:nya)?\b/iu', $searchQuery) === 1;

                // 5. Sesuai SDD: Jika tidak ada data di kedua sumber, jangan panggil Gemini (hemat token & hindari halusinasi)
                if ($isSchool) {
                    $botResponseText = 'Maaf, saya belum menemukan informasi resmi mengenai hal tersebut di data sekolah. Untuk memastikan, kamu bisa menghubungi pihak sekolah lewat halaman Kontak.';
                    $topic = 'unknown';
                } else {
                    $botResponseText = 'Maaf, saya belum bisa membantu pertanyaan di luar informasi SMA Widya Darma. Kalau mau tanya soal pendaftaran (SPMB), profil, ekstrakurikuler, atau kegiatan sekolah, silakan tulis di sini ya.';
                    $topic = 'out_of_scope';
                }
                $isAnswered = false;
                $tokensUsed = 0;
            } else {
                // 6. Konteks ditemukan: gabungkan kedua sumber yang tersedia dan minta Gemini menghasilkan jawaban natural
                $kbId = $matchedKnowledge?->kb_id;
                $topic = $websiteMatch['official_fallback'] ? $websiteMatch['topic'] : ($matchedKnowledge?->category ?? $websiteMatch['topic'] ?? $inheritedTopic);
                $kbForContext = $websiteMatch['official_fallback']
                    ? $matchedKnowledgeItems->reject(fn (KnowledgeBase $item) => strtolower($item->category) === strtolower((string) $websiteMatch['topic']))
                    : $matchedKnowledgeItems;
                $context = $this->buildCombinedContext($kbForContext, $websiteMatch['context']);

                // Ambil hingga 4 pesan sebelumnya untuk multi-turn context
                $recentHistory = $this->recentHistory($session, $userMessage->message_id);

                $question = str_starts_with($searchQuery, 'SPMB ') ? $searchQuery : $sanitizedText;
                $geminiResult = $this->geminiService->generateAnswer($question, $context, $recentHistory);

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

    /** @return array{string, int} */
    private function answerContactQuestion(string $question): array
    {
        $contact = $this->siteContent->schoolContact();
        $address = "Alamat sekolah: {$contact['address']}.";
        $email = "Email sekolah: {$contact['email']}.";
        $whatsapp = "WhatsApp resmi sekolah: {$contact['whatsapp']}.";
        $facts = array_filter([
            preg_match('/\b(?:alamat|address|lokasi|location|(?:di\s+)?kota\s+mana|di mana|dimana|berada|letak|terletak|daerah\s+mana|g?maps|google\s+maps)(?:nya)?\b/iu', $question) ? $address : null,
            preg_match('/\be-?mail(?:nya)?\b/iu', $question) ? $email : null,
            preg_match('/\b(?:wa|whats[ .-]?app|telepon|telp|(?:no\.?|nomor)\s+hp|phone|contact(?:\s+person)?|cp|narahubung|humas|call\s+center|customer\s+service)(?:nya)?\b/iu', $question) ? $whatsapp : null,
        ]);
        $facts = $facts ?: [$whatsapp];
        $fallback = implode(' ', $facts);
        $result = $this->geminiService->generateAnswer(
            $question,
            "Kontak resmi untuk menjawab pertanyaan ini:\n".implode("\n", $facts),
        );

        return [$result['success'] ? $result['text'] : $fallback, $result['tokens_used']];
    }

    private function isPublicationQuestion(string $question): bool
    {
        return preg_match('/\b(?:apa\s+kabar|(?:gimana|bagaimana)\s+kabarnya)\b/iu', $question) !== 1
            && preg_match('/\b(?:(?:berita|publikasi|galeri kegiatan|prestasi|juara|medali|penghargaan|jurnal|karya)(?:nya)?|kabar|kegiatan terbaru|acara terbaru)\b/iu', $question) === 1
            && preg_match('/\b(?:jalur prestasi|spmb|ppdb|syarat pendaftaran|beasiswa)\b/iu', $question) !== 1;
    }

    /**
     * Mengambil hingga 4 pesan terakhir dalam sesi untuk konteks percakapan multi-turn.
     *
     * @return array<int, array{role: string, message: string}>
     */
    private function recentHistory(ChatSession $session, int $excludeMessageId): array
    {
        return ChatMessage::where('session_id', $session->session_id)
            ->where('message_id', '!=', $excludeMessageId)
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
    }

    /**
     * Memeriksa apakah pertanyaan singkat merupakan kelanjutan dari topik percakapan sebelumnya.
     */
    protected function isContextualFollowUp(string $query): bool
    {
        $trimmed = trim($query);
        if ($trimmed === '' || mb_strlen($trimmed) > 100) {
            return false;
        }

        if (preg_match('/^(?:terus|lalu|kalau|kalo|dan)\b.{0,65}\b(?:foto\w*|latar\w*|berkas\w*|syarat\w*)\b/iu', $trimmed) === 1
            || preg_match('/\b(?:lebih\s+detail|detailnya|rinciannya|jelaskan\s+(?:lebih|lagi)|jelasin\s+(?:lebih|lagi)|maksudnya|contohnya|ada\s+lagi|apa\s+lagi|selain\s+itu|yang\s+tadi|yang\s+itu|soal\s+itu|terus\s+gimana|lalu\s+gimana|gimana\s+tuh|kalau\s+yang\s+lain|kalo\s+yang\s+lain|selanjutnya|berapa\s+lama|bisa\s+online|kapan\s+tutup|kapan\s+mulai|itu\s+apa|bagaimana\s+caranya|gimana\s+caranya|caranya\s+gimana|hari\s+apa|jam\s+berapa|kapan\s+(?:aja|saja|latihannya)|siapa\s+pembinanya|berapa\s+kuotanya|(?:di\s*mana)\s+tempatnya)\b/iu', $trimmed) === 1
            || preg_match('/^(?:terus|lalu)[\p{P}\s]*$/iu', $trimmed) === 1) {
            return true;
        }

        return mb_strlen($trimmed) <= 60
            && preg_match('/^(?:kalau|kalo|terus|lalu|trus|nah|itu|yang)\b/iu', $trimmed) === 1
            && preg_match('/\b(?:apa|siapa|kapan|dimana|di\s+mana|berapa|gimana|bagaimana|kenapa|bisa|boleh|ada)\b/iu', $trimmed) === 1;
    }

    /**
     * @param  array<int, array{role: string, message: string}>  $recentHistory
     * @return array{string, Collection<int, News>, int}
     */
    private function answerPublicationQuestion(string $question, array $recentHistory = []): array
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
            $recentHistory,
            selectPublications: true,
        );
        if (! $result['success']) {
            return ['Mohon maaf, layanan asisten sedang mengalami gangguan sementara. Silakan coba lagi beberapa saat atau lihat langsung halaman Galeri Kegiatan.', new Collection, 0];
        }

        $response = json_decode($result['text'], true);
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

        return [html_entity_decode($answer, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $selected, $result['tokens_used']];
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

    public function concernsCredentials(string $message): bool
    {
        $text = $this->sanitize($message);

        return preg_match('/\b(?:otp|kata\s+sandi|password|kode\s+verifikasi)\b/iu', $text) === 1
            || (preg_match('/\bpw\b/iu', $text) && preg_match('/\b(?:admin|login|akun|e-?mail)\b/iu', $text))
            || preg_match('/\b(?:e-?mail|username)\s+(?:(?:akun|login|panel)\s+)?admin\b/iu', $text) === 1;
    }

    /**
     * Menyanitasi input pertanyaan pengguna untuk mencegah injection & prompt manipulation (DC-20, DC-05).
     */
    public function sanitize(string $input, ?int &$filteredInstructions = null): string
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

        $cleaned = preg_replace($patterns, '[disaring]', $cleaned, -1, $filteredInstructions) ?? $cleaned;

        // 6. Rapikan whitespace berlebih
        $cleaned = preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    /**
     * Normalisasi typo umum & bahasa sehari-hari untuk kebutuhan pencocokan topik/pencarian.
     */
    protected function normalizeSearchQuery(string $text): string
    {
        $patterns = [
            '/\b(?:pendaftran|pendaftarn|pendftaran|daftr)(nya)?\b/iu' => 'pendaftaran$1',
            '/\b(?:registration|admission)\b/iu' => 'pendaftaran',
            '/\b(?:eskul|exkul)(nya)?\b/iu' => 'ekskul$1',
            '/\b(?:ekstrakulikuler|extracurriculars?)(nya)?\b/iu' => 'ekstrakurikuler$1',
            '/\bvisimisi(nya)?\b/iu' => 'visi misi$1',
            '/\bnomer(nya)?\b/iu' => 'nomor$1',
            '/\bpsb\b/iu' => 'spmb',
            '/\bnanya\b/iu' => 'tanya',
            '/\bngajar\b/iu' => 'mengajar',
            '/\bberlokasi\b/iu' => 'lokasi',
            '/\bberalamat\b/iu' => 'alamat',
            '/\bberprestasi\b/iu' => 'prestasi',
            '/\bterdaftar\b/iu' => 'daftar',
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? $text;
    }

    /**
     * Mendeteksi ungkapan krisis menyakiti diri / bunuh diri agar segera ditangani dengan arahan bantuan darurat.
     */
    protected function isSelfHarmCrisis(string $query): bool
    {
        return preg_match(
            '/\b(?:bunuh\s+diri|bundir|(?:ingin|mau|pengen|hendak)\s+(?:mati|mengakhiri\s+hidup|akhiri\s+hidup)|(?:tidak|tak|ga|gak|nggak)\s+(?:ingin|mau|kuat)\s+hidup|(?:menyakiti|nyakitin|melukai)\s+diri|gantung\s+diri|self[\s-]?harm|suicid\w*|kill\s+myself|end\s+my\s+life|overdosis)\b/iu',
            $query
        ) === 1;
    }

    /**
     * Menilai apakah pertanyaan seputar sekolah (Rule-based dengan batas kata).
     */
    public function isSchoolTopic(string $query): bool
    {
        $normalized = strtolower($query);

        // Jika mengandung kata kunci sekolah utuh (termasuk imbuhan -nya/-ku/-mu)
        foreach ($this->schoolKeywords as $keyword) {
            if (preg_match('/\b'.preg_quote($keyword, '/').'(?:nya|ku|mu)?\b/iu', $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Memeriksa apakah input berupa pesan uji koneksi / ping seperti "tes", "tes tes tes", "ping", atau "cek".
     */
    protected function isPingOrTest(string $query): bool
    {
        $cleaned = trim(strtolower($query), " \t\n\r!?.,:;\"'-");
        $words = preg_split('/\s+/', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) === 0 || count($words) > 4) {
            return false;
        }

        $allowed = ['tes', 'test', 'testing', 'ping', 'cek', 'check', 'p', '123', '1234', 'halo', 'hai'];
        $triggers = ['tes', 'test', 'testing', 'ping', 'cek', 'check', 'p'];
        $hasTrigger = false;

        foreach ($words as $word) {
            $normalizedWord = trim($word, '!?.,:;');
            if (! in_array($normalizedWord, $allowed, true)) {
                return false;
            }
            if (in_array($normalizedWord, $triggers, true)) {
                $hasTrigger = true;
            }
        }

        return $hasTrigger;
    }

    /**
     * Memeriksa apakah input hanya berupa sapaan tanpa pertanyaan spesifik (mendukung panggilan santai).
     */
    protected function isGreetingOnly(string $query): bool
    {
        $words = preg_split('/\s+/', trim(strtolower($query), " \t\n\r!?.,:; "), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) === 0 || count($words) > 5) {
            return false;
        }

        $greetingWords = ['pagi', 'siang', 'sore', 'malam', 'assalamualaikum', "assalamu'alaikum", 'permisi', 'punten'];
        $salutations = ['selamat', 'wr', 'wb', 'warahmatullahi', 'wabarakatuh', 'kak', 'min', 'admin', 'bot', 'ai', 'pak', 'bu', 'mas', 'mbak'];
        $hasGreeting = false;

        foreach ($words as $word) {
            $word = trim($word, '!?.,:;');
            if (preg_match('/^(?:halo+|hai+|hello+|hey+|hei+)$/', $word) === 1) {
                $hasGreeting = true;

                continue;
            }

            if (in_array($word, $greetingWords, true)) {
                $hasGreeting = true;

                continue;
            }

            if (! in_array($word, $salutations, true)) {
                return false;
            }
        }

        return $hasGreeting;
    }

    /**
     * Memeriksa sapaan menanyakan kabar agar tidak salah diarahkan ke katalog berita.
     */
    protected function isWellBeingGreeting(string $query): bool
    {
        return preg_match('/^(?:(?:halo+|hai+|permisi|pagi|siang|sore|malam|kak|min|admin)[,\s]+)*(?:apa\s+kabar|(?:gimana|bagaimana)\s+kabarnya)(?:\s+(?:kak|min|admin|hari\s+ini))?[\p{P}\s]*$/iu', trim($query)) === 1;
    }

    /**
     * Memeriksa apakah input berupa pembuka permintaan bertanya secara umum.
     */
    protected function isGeneralAskOpener(string $query): bool
    {
        return preg_match('/^(?:(?:hai+|halo+|permisi|min|admin|kak)[,\s]+)*(?:(?:kak|min|admin)[,\s]+)?(?:(?:saya|aku)\s+)?(?:boleh|mau|ingin)\s+tanya(?:\s+(?:dong|gak|ga|ya|nih|sebentar|dulu))*[\p{P}\s]*$/iu', trim($query)) === 1
            || preg_match('/^(?:permisi[,\s]+)?ada\s+yang\s+(?:mau|ingin)\s+(?:saya|aku)\s+tanyakan[\p{P}\s]*$/iu', trim($query)) === 1;
    }

    /**
     * Memeriksa apakah input berupa konfirmasi atau penutup singkat.
     */
    protected function isAcknowledgmentOrClosing(string $query): bool
    {
        $cleaned = trim(strtolower($query), " \t\n\r!?.,:; ");
        if ($cleaned === '') {
            return false;
        }

        $cleaned = preg_replace('/\boh\s+(?:gitu|begitu)\b/u', 'paham', $cleaned) ?? $cleaned;
        $words = preg_split('/\s+/', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) === 0 || count($words) > 5) {
            return false;
        }

        $acks = ['oke', 'ok', 'okey', 'siap', 'baik', 'sip', 'mantap', 'paham', 'mengerti', 'noted', 'daaah', 'dadah', 'bye'];
        $fillers = ['kak', 'min', 'admin', 'ya', 'deh', 'nih', 'dong'];
        $hasAck = false;

        foreach ($words as $word) {
            if (in_array($word, $acks, true)) {
                $hasAck = true;

                continue;
            }
            if (! in_array($word, $fillers, true)) {
                return false;
            }
        }

        return $hasAck;
    }

    /**
     * Memeriksa apakah pengunjung menanyakan identitas atau kemampuan chatbot.
     */
    protected function isBotCapabilityQuestion(string $query): bool
    {
        $cleaned = trim($query);

        return preg_match('/^(?:kamu\s+(?:ini\s+)?siapa|siapa\s+kamu|ini\s+(?:bot|ai)(?:\s+ya|\s+bukan)?|apa\s+itu\s+tanya\s+ai|tanya\s+ai\s+itu\s+apa)[\p{P}\s]*$/iu', $cleaned) === 1
            || preg_match('/\b(?:bisa\s+bantu\s+apa|bisa\s+tanya\s+apa|fitur\s+apa|menu\s+apa|apa\s+yang\s+bisa\s+kamu\s+bantu)\b/iu', $cleaned) === 1;
    }

    /**
     * Memeriksa apakah input tidak bermakna (hanya simbol/angka atau tawa saja).
     */
    protected function isUnclearMessage(string $query): bool
    {
        $trimmed = trim($query);
        if ($trimmed === '') {
            return true;
        }

        if (preg_match('/\p{L}/u', $trimmed) !== 1) {
            return true;
        }

        return preg_match('/^(?:(?:wk)+w?|(?:ha)+h?|(?:he)+h?|(?:hi)+h?)(?:\s+(?:(?:wk)+w?|(?:ha)+h?|(?:he)+h?|(?:hi)+h?))*[\p{P}\s]*$/iu', $trimmed) === 1;
    }

    /**
     * Pencarian cerdas di tabel Knowledge Base berdasarkan query, judul, atau kata kunci.
     */
    public function searchKnowledgeBase(string $query): ?KnowledgeBase
    {
        return $this->searchKnowledgeBases($query, 1)->first();
    }

    /**
     * Mengambil beberapa artikel Knowledge Base aktif paling relevan berdasarkan skor kata kunci dan waktu pembaruan.
     *
     * @return Collection<int, KnowledgeBase>
     */
    public function searchKnowledgeBases(string $query, int $limit = 3): Collection
    {
        $cleanQuery = strtolower(trim($query));

        // 1. Kata entitas sekolah umum yang tidak dijadikan penentu topik tunggal
        $schoolEntityWords = ['sma', 'widya', 'darma', 'sekolah', 'sekolahnya', 'smas'];

        // 2. Ekstrak kata kunci yang bermakna (termasuk stemming -nya dan -an)
        $meaningfulKeywords = $this->extractMeaningfulKeywords($cleanQuery);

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
                    ->orderByDesc('updated_at')
                    ->limit($limit)
                    ->get();
            }

            return new Collection;
        }

        // 3. Pencarian berbasis kata kunci terbobot pada seluruh artikel aktif
        $candidates = KnowledgeBase::where('is_active', true)
            ->where(function (Builder $q) use ($meaningfulKeywords) {
                foreach ($meaningfulKeywords as $keyword) {
                    $q->orWhereRaw('LOWER(title) LIKE ?', ["%{$keyword}%"])
                        ->orWhereRaw('LOWER(category) LIKE ?', ["%{$keyword}%"])
                        ->orWhereRaw('LOWER(content) LIKE ?', ["%{$keyword}%"]);
                }
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('kb_id')
            ->get();

        if ($candidates->isEmpty()) {
            return new Collection;
        }

        // Hitung skor relevansi sederhana; saat skor sama utamakan artikel terbaru
        $scored = [];

        foreach ($candidates as $kb) {
            $score = 0;
            $titleLower = strtolower($kb->title);
            $catLower = strtolower($kb->category);
            $contentLower = strtolower($kb->content);

            foreach ($meaningfulKeywords as $word) {
                if (str_contains($titleLower, $word)) {
                    $score += 6; // Bobot tinggi jika ada di judul
                }
                if ($catLower === $word) {
                    $score += 8; // Kecocokan kategori persis
                } elseif (str_contains($catLower, $word)) {
                    $score += 5; // Bobot tinggi jika ada di kategori
                }
                if (str_contains($contentLower, $word)) {
                    $score += 2;
                }
            }

            if ($score >= 2) {
                $scored[] = [
                    'kb' => $kb,
                    'score' => $score,
                    'updated_ts' => $kb->updated_at?->getTimestamp() ?? 0,
                    'kb_id' => $kb->kb_id,
                ];
            }
        }

        usort($scored, static fn (array $a, array $b): int => [$b['score'], $b['updated_ts'], $b['kb_id']] <=> [$a['score'], $a['updated_ts'], $a['kb_id']]);

        return new Collection(array_map(static fn (array $item): KnowledgeBase => $item['kb'], array_slice($scored, 0, $limit)));
    }

    /**
     * Menyusun format konteks Knowledge Base untuk dikirimkan ke model AI.
     */
    public function buildContext(KnowledgeBase $knowledgeBase): string
    {
        $context = "Kategori: {$knowledgeBase->category}\nTopik: {$knowledgeBase->title}\nInformasi Resmi:\n{$knowledgeBase->content}";
        $contact = $this->siteContent->schoolContact();
        $staticFacts = match ($knowledgeBase->category) {
            'kontak' => [
                'Alamat resmi' => $contact['address'],
                'Email resmi' => $contact['email'],
                'WhatsApp resmi' => $contact['whatsapp'],
            ],
            'profil' => ['Nama sekolah' => SiteContentService::SCHOOL_NAME],
            default => [],
        };
        if ($staticFacts !== []) {
            return $context."\nInformasi website terbaru: ".json_encode($staticFacts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        $fields = match ($knowledgeBase->category) {
            'spmb' => [
                SiteContentService::SPMB_YEAR => 'Tahun ajaran SPMB',
                SiteContentService::SPMB_STATUS => 'Status pendaftaran SPMB',
                SiteContentService::SPMB_WAVE => 'Gelombang pendaftaran',
            ],
            default => [],
        };

        if ($fields === []) {
            return $context;
        }

        $website = $this->siteContent->published();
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
     * Menggabungkan konteks dari Knowledge Base (satu atau beberapa artikel) dan Konten Website Profil Sekolah.
     *
     * @param  KnowledgeBase|Collection<int, KnowledgeBase>|null  $knowledgeBase
     */
    public function buildCombinedContext(KnowledgeBase|Collection|null $knowledgeBase, string $websiteContext): string
    {
        $sections = [];

        if ($knowledgeBase instanceof KnowledgeBase) {
            $sections[] = "[SUMBER 1: KNOWLEDGE BASE RESMI]\n".$this->buildContext($knowledgeBase);
        } elseif ($knowledgeBase instanceof Collection && $knowledgeBase->isNotEmpty()) {
            $kbBlocks = $knowledgeBase->map(fn (KnowledgeBase $item) => $this->buildContext($item))->all();
            $sections[] = "[SUMBER 1: KNOWLEDGE BASE RESMI]\n".implode("\n---\n", $kbBlocks);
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
            'guru' => fn () => $this->fetchTeacherContext($cleanQuery, $keywords),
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
        $schoolEntityWords = ['sma', 'widya', 'darma', 'sekolah', 'sekolahnya', 'smas'];
        $words = preg_split('/[\s,\.?!]+/', $cleanQuery) ?: [];
        $meaningful = [];

        foreach ($words as $word) {
            $word = trim($word);
            if (mb_strlen($word) > 2 && ! in_array($word, $this->stopwords, true) && ! in_array($word, $schoolEntityWords, true)) {
                $meaningful[] = $word;
                if (str_ends_with($word, 'nya')) {
                    $stem = mb_substr($word, 0, -3);
                    if (mb_strlen($stem) >= 3 && ! in_array($stem, $this->stopwords, true) && ! in_array($stem, $schoolEntityWords, true)) {
                        $meaningful[] = $stem;
                        if (str_ends_with($stem, 'an')) {
                            $baseStem = mb_substr($stem, 0, -2);
                            if (mb_strlen($baseStem) >= 4 && ! in_array($baseStem, $this->stopwords, true) && ! in_array($baseStem, $schoolEntityWords, true)) {
                                $meaningful[] = $baseStem;
                            }
                        }
                    }
                }
                if (str_ends_with($word, 'an')) {
                    $stem = mb_substr($word, 0, -2);
                    if (mb_strlen($stem) >= 4 && ! in_array($stem, $this->stopwords, true) && ! in_array($stem, $schoolEntityWords, true)) {
                        $meaningful[] = $stem;
                    }
                }
            }
        }

        return array_values(array_unique($meaningful));
    }

    /**
     * Memeriksa apakah query mengandung salah satu kata pemicu.
     *
     * @param  array<int, string>  $triggers
     */
    protected function containsAny(string $text, array $triggers): bool
    {
        foreach ($triggers as $trigger) {
            if (mb_strlen($trigger) <= 4) {
                if (preg_match('/\b'.preg_quote($trigger, '/').'(?:nya)?\b/iu', $text) === 1) {
                    return true;
                }
            } elseif (str_contains($text, $trigger)) {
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
            'berada', 'letak', 'terletak', 'dimana', 'di mana',
            'telepon', 'telp', 'wa', 'whatsapp', 'email', 'kontak', 'hubungi',
            'instagram', 'ig', 'youtube', 'yt', 'sosmed', 'media sosial', 'peta', 'maps',
        ];

        $hasSchoolEntity = $this->containsAny($cleanQuery, ['sma', 'widya', 'darma', 'sekolah']);
        if (! $this->containsAny($cleanQuery, $profileTriggers) && (! empty($keywords) || ! $hasSchoolEntity)) {
            return null;
        }

        $profile = SchoolProfile::first();
        $contact = $this->siteContent->schoolContact();
        $fields = [
            'Nama Sekolah' => filled($profile?->school_name) ? $profile->school_name : SiteContentService::SCHOOL_NAME,
            'Deskripsi' => filled($profile?->description)
                ? $profile->description
                : 'SMA Widya Darma adalah sekolah menengah atas di Ketintang, Surabaya. Sekolah mendampingi siswa mengembangkan kemampuan akademik, karakter, dan minat melalui pembelajaran di kelas dan kegiatan di luar kelas.',
            'Visi' => $this->siteContent->vision(),
            'Misi' => implode(' ', array_column($this->siteContent->missionPoints(), 'description')),
            'Sejarah' => filled($profile?->history)
                ? $profile->history
                : 'SMA Widya Darma didirikan untuk menyediakan pendidikan menengah yang dapat diakses masyarakat.',
            'Alamat' => $contact['address'],
            'Kontak' => $contact['whatsapp'],
            'Email' => $contact['email'],
            'Instagram' => $profile?->instagram_url,
            'YouTube' => $profile?->youtube_url,
        ];
        $lines = $this->websiteFactLines($fields);

        if ($lines === []) {
            return null;
        }

        return "Profil Sekolah:\n".implode("\n", $lines);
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
            'spmb', 'ppdb', 'mendaftar', 'pendaftaran', 'registration', 'admission', 'syarat', 'persyaratan',
            'cara daftar', 'syarat daftar', 'mau daftar', 'ingin daftar', 'daftar ulang',
            'daftar sekolah', 'daftar sma', 'daftar siswa', 'daftar spmb', 'daftar ppdb',
            'cara masuk', 'syarat masuk', 'mau masuk', 'ingin masuk', 'masuk sma', 'masuk sekolah',
            'biaya', 'spp', 'uang pangkal', 'uang gedung', 'uang sekolah', 'uang daftar', 'formulir', 'jadwal', 'gelombang', 'seleksi',
            'murid baru', 'siswa baru', 'beasiswa', 'ijazah', 'skl', 'surat keterangan lulus',
            'pas foto', 'pasfoto', 'berkas', 'dokumen', 'dokumen pendaftaran', 'tahun ajaran',
            'formulir', 'ambil formulir', 'kantor tu', 'tata usaha',
            'jam kerja', 'jam buka', 'jam operasional',
        ];

        $hasNonSpmbScheduleContext = $this->containsAny($cleanQuery, [
            'ekskul', 'ekstrakurikuler', 'pramuka', 'futsal', 'basket', 'karawitan',
            'tartil', 'pmr', 'voli', 'english club', 'latihan', 'pelajaran',
        ]);
        $hasExplicitSpmbContext = $this->containsAny($cleanQuery, [
            'spmb', 'ppdb', 'pendaftaran', 'gelombang', 'mendaftar', 'formulir', 'syarat daftar', 'cara daftar',
        ]);

        if (($hasNonSpmbScheduleContext && ! $hasExplicitSpmbContext) || ! $this->containsAny($cleanQuery, $spmbTriggers)) {
            return null;
        }

        $cms = $this->siteContent->published();
        $asksAboutDocuments = $this->containsAny($cleanQuery, ['panduan', 'syarat', 'dokumen', 'ijazah', 'skl', 'pas foto', 'pasfoto', 'berkas', 'latar']);
        $asksAboutSteps = $this->containsAny($cleanQuery, ['alur', 'panduan', 'cara', 'langkah', 'formulir', 'ambil', 'serah', 'berkas', 'kantor tu', 'tata usaha', 'buka jam', 'jam layanan', 'jam kerja', 'jam buka', 'jam operasional']);
        $asksAboutSchedule = $this->containsAny($cleanQuery, ['jadwal', 'gelombang', 'status', 'buka', 'dibuka', 'tutup', 'ditutup', 'kapan', 'masih', 'sekarang']);
        if ($cms !== [] || $asksAboutDocuments || $asksAboutSteps || $asksAboutSchedule) {
            $status = $cms[SiteContentService::SPMB_STATUS] ?? null;
            $year = $cms[SiteContentService::SPMB_YEAR] ?? null;
            $waves = array_slice((array) ($cms['spmb.schedule.rows'] ?? []), 0, 20);
            $scheduleNeedsConfirmation = ! $status || $status === SpmbStatusService::CONFIRM;
            $lines = $this->websiteFactLines([
                'Tahun ajaran' => $year,
                'Status pendaftaran' => $scheduleNeedsConfirmation
                    ? self::SPMB_UNCONFIRMED
                    : $status,
                'Gelombang' => $scheduleNeedsConfirmation ? null : ($cms[SiteContentService::SPMB_WAVE] ?? null),
                'WhatsApp panitia' => filled($cms['spmb.help.whatsapp'] ?? null)
                    ? $cms['spmb.help.whatsapp']
                    : $this->siteContent->schoolContact()['whatsapp'],
                'Email panitia' => $cms['spmb.help.email'] ?? null,
            ]);
            $requirements = $cms['spmb.requirements.items'] ?? null;
            if (is_array($requirements)) {
                $lines = [...$lines, ...$this->websiteFactLines([
                    'Persyaratan' => $requirements === [] ? 'Belum tersedia. Silakan konfirmasi ke panitia.' : implode('; ', $requirements),
                ])];
            }
            $documents = $cms[SiteContentService::SPMB_DOCUMENTS] ?? [
                'Fotokopi ijazah atau surat keterangan lulus yang dilegalisir',
                'Fotokopi SKHUN atau nilai ujian yang dilegalisir',
                'Fotokopi KK dan KTP orang tua atau wali',
                'Fotokopi akta kelahiran',
                'Pas foto terbaru ukuran 3×4, 4 lembar, latar biru',
                'Fotokopi rapor semester 1–5 yang dilegalisir',
                'Surat keterangan sehat dari dokter atau puskesmas',
            ];
            if ($asksAboutDocuments) {
                $details = $documents === []
                    ? 'Daftar berkas belum dicantumkan di halaman SPMB. Konfirmasikan kepada panitia.'
                    : implode('; ', $documents);
                $lines = [...$lines, ...$this->websiteFactLines(['Dokumen' => $details])];
            }
            foreach ($scheduleNeedsConfirmation ? [] : $waves as $wave) {
                if (! is_object($wave) || ! is_string($wave->gelombang ?? null)) {
                    continue;
                }
                $lines = [...$lines, ...$this->websiteFactLines([$wave->gelombang => implode(' | ', array_filter([
                    $wave->date ?? null, $wave->status ?? null, $wave->quota ?? null,
                ], 'is_string'))])];
            }
            $steps = $cms['spmb.workflow.steps'] ?? [
                (object) ['title' => 'Ambil Formulir', 'desc' => 'Ambil formulir di kantor TU atau unduh melalui halaman SPMB website, lalu isi dengan lengkap.'],
                (object) ['title' => 'Siapkan Dokumen', 'desc' => 'Lengkapi dokumen pendaftaran.'],
                (object) ['title' => 'Serahkan Berkas', 'desc' => 'Serahkan berkas ke kantor TU pada jam kerja 07.00–14.00 WIB.'],
                (object) ['title' => 'Verifikasi dan Seleksi', 'desc' => 'Panitia memeriksa kelengkapan berkas dan menghubungi calon siswa jika perlu.'],
                (object) ['title' => 'Pengumuman dan Daftar Ulang', 'desc' => 'Cek pengumuman resmi dan ikuti jadwal daftar ulang jika diterima.'],
            ];
            foreach ($asksAboutSteps ? array_slice((array) $steps, 0, 12) : [] as $step) {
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
     * Merapikan fallback panduan SPMB menjadi teks yang enak dibaca (bukan format key-value mentah).
     */
    protected function formatSpmbOfficialReply(string $rawContext): string
    {
        $lines = preg_split('/\R+/u', trim($rawContext)) ?: [];
        $infoLines = [];
        $stepLines = [];
        $stepNumber = 1;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed === 'Informasi SPMB resmi dari website:') {
                continue;
            }
            if (str_starts_with($trimmed, 'Status pendaftaran: ')) {
                $infoLines[] = substr($trimmed, strlen('Status pendaftaran: '));
            } elseif (str_starts_with($trimmed, 'Langkah ')) {
                $stepLines[] = $stepNumber++.'. '.substr($trimmed, strlen('Langkah '));
            } elseif (str_starts_with($trimmed, 'Lihat halaman SPMB')) {
                continue;
            } else {
                $infoLines[] = $trimmed;
            }
        }

        $sections = [];
        if ($infoLines !== []) {
            $sections[] = implode("\n", $infoLines);
        }
        if ($stepLines !== []) {
            $sections[] = "Alur pendaftaran:\n".implode("\n", $stepLines);
        }
        $sections[] = 'Untuk rincian lengkap, silakan cek halaman SPMB.';

        return implode("\n\n", $sections);
    }

    /**
     * Mengambil konteks publik direktori guru & tenaga pendidik (tanpa data pribadi).
     *
     * @param  array<int, string>  $keywords
     */
    protected function fetchTeacherContext(string $cleanQuery, array $keywords): ?string
    {
        $teacherTriggers = ['guru', 'pengajar', 'mengajar', 'ngajar', 'pendidik', 'tenaga pendidik', 'wali kelas', 'staf', 'kepala sekolah', 'kepsek', 'teacher', 'principal'];
        $isExplicit = $this->containsAny($cleanQuery, $teacherTriggers);

        if (! $isExplicit && empty($keywords)) {
            return null;
        }

        $total = Teacher::count();
        if ($total === 0) {
            return null;
        }

        $asksPrincipal = $this->containsAny($cleanQuery, ['kepala sekolah', 'kepsek', 'principal']);
        $ignoredWords = [
            'guru', 'pengajar', 'mengajar', 'ngajar', 'pendidik', 'tenaga', 'wali', 'kelas', 'staf',
            'kepala', 'kepsek', 'teacher', 'principal', 'daftar', 'profil',
            'nama', 'siapa', 'saja', 'berapa', 'jumlah', 'ada', 'yang', 'mapel', 'pelajaran', 'bidang',
        ];
        $specificKeywords = array_values(array_diff($keywords, $ignoredWords));

        if (! $isExplicit && $specificKeywords === []) {
            return null;
        }

        $prioritized = new Collection;
        if ($asksPrincipal || $specificKeywords !== []) {
            $prioritized = Teacher::query()
                ->where(function (Builder $q) use ($asksPrincipal, $specificKeywords) {
                    if ($asksPrincipal) {
                        $q->orWhereRaw('LOWER(role) LIKE ?', ['%kepala%']);
                    }
                    foreach ($specificKeywords as $word) {
                        $q->orWhereRaw('LOWER(name) LIKE ?', ["%{$word}%"])
                            ->orWhereRaw('LOWER(role) LIKE ?', ["%{$word}%"])
                            ->orWhereRaw('LOWER(subject) LIKE ?', ["%{$word}%"])
                            ->orWhereRaw('LOWER(bio) LIKE ?', ["%{$word}%"]);
                    }
                })
                ->orderBy('sort_order')
                ->orderBy('name')
                ->limit(15)
                ->get(['teacher_id', 'name', 'role', 'subject', 'bio']);
        }

        if (! $isExplicit && $prioritized->isEmpty()) {
            return null;
        }

        $items = $prioritized;
        if ($isExplicit && $items->count() < 15) {
            $excludeIds = $items->pluck('teacher_id')->all();
            $fallback = Teacher::query()
                ->when($excludeIds !== [], fn (Builder $q) => $q->whereNotIn('teacher_id', $excludeIds))
                ->orderBy('sort_order')
                ->orderBy('name')
                ->limit(15 - $items->count())
                ->get(['teacher_id', 'name', 'role', 'subject', 'bio']);
            $items = $items->concat($fallback);
        }

        $entries = [];
        foreach ($items as $item) {
            $parts = array_filter([
                $item->name,
                $item->role ? "Peran: {$item->role}" : null,
                $item->subject ? "Mapel: {$item->subject}" : null,
                $item->bio ? Str::limit(trim(strip_tags($item->bio)), 120) : null,
            ]);
            $entries[] = '- '.implode(' | ', $parts);
        }

        return "Daftar Guru & Tenaga Pendidik (Total terdaftar: {$total}):\n"
            .implode("\n", $entries)
            ."\nLihat halaman Profil Guru untuk daftar lengkapnya.";
    }

    /**
     * Mengambil konteks dari tabel extracurriculars jika pertanyaan terkait ekskul atau pembina.
     *
     * @param  array<int, string>  $keywords
     */
    protected function fetchExtracurricularContext(string $cleanQuery, array $keywords): ?string
    {
        $ekskulTriggers = [
            'ekskul', 'ekstrakurikuler', 'extracurricular', 'klub', 'club', 'organisasi siswa',
            'pembina', 'osis', 'pramuka', 'paskibra', 'basket', 'futsal', 'voli', 'musik', 'tari',
            'pmr', 'rohis', 'karawitan', 'tartil', 'english club', 'music club', 'kir', 'kir club', 'suporter',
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
