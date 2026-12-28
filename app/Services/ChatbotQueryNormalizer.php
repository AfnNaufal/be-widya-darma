<?php

namespace App\Services;

class ChatbotQueryNormalizer
{
    /** @var array<int, string> */
    private const SCHOOL_ENTITY_WORDS = ['sma', 'widya', 'darma', 'sekolah', 'sekolahnya', 'smas'];

    /**
     * Kamus slang & singkatan bahasa Indonesia untuk kebutuhan pencarian/klasifikasi.
     *
     * @var array<string, string>
     */
    private const SLANG_MAP = [
        '/\b(?:yg)\b/iu' => 'yang',
        '/\b(?:gk|ga|gak|ngga|nggak|tdk)\b/iu' => 'tidak',
        '/\b(?:gmn|gmna)\b/iu' => 'gimana',
        '/\b(?:dmn|dmna)\b/iu' => 'dimana',
        '/\b(?:brp)\b/iu' => 'berapa',
        '/\b(?:kpn)\b/iu' => 'kapan',
        '/\b(?:utk|untk)\b/iu' => 'untuk',
        '/\b(?:dr)\b/iu' => 'dari',
        '/\b(?:tp)\b/iu' => 'tapi',
        '/\b(?:blh)\b/iu' => 'boleh',
        '/\b(?:mw|mo)\b/iu' => 'mau',
        '/\b(?:sm|ama)\b/iu' => 'sama',
        '/\b(?:pke|pake)\b/iu' => 'pakai',
        '/\b(?:jg)\b/iu' => 'juga',
        '/\b(?:dpt)\b/iu' => 'dapat',
        '/\b(?:ap)\b/iu' => 'apa',
        '/\b(?:aj)\b/iu' => 'aja',
        '/\b(?:bgt)\b/iu' => 'banget',
        '/\b(?:sklh|skolah)(nya)?\b/iu' => 'sekolah$1',
        '/\b(?:pendaftran|pendaftarn|pendftaran|pndaftaran|daftr|dftr)(nya)?\b/iu' => 'pendaftaran$1',
        '/\b(?:ortu)(nya)?\b/iu' => 'orang tua$1',
        '/\b(?:kepsek)(nya)?\b/iu' => 'kepala sekolah$1',
        '/\b(?:eskul|exkul|ekstra)(nya)?\b/iu' => 'ekskul$1',
        '/\b(?:ekstrakulikuler)(nya)?\b/iu' => 'ekstrakurikuler$1',
        '/\b(?:nmr|nomer)(nya)?\b/iu' => 'nomor$1',
        '/\b(?:tlp|telpon)(nya)?\b/iu' => 'telepon$1',
        '/\b(?:psb)\b/iu' => 'spmb',
        '/\b(?:visimisi)(nya)?\b/iu' => 'visi misi$1',
        '/\b(?:nanya)\b/iu' => 'tanya',
        '/\b(?:ngajar)\b/iu' => 'mengajar',
        '/\b(?:dbuka)\b/iu' => 'dibuka',
        '/\b(?:berlokasi)\b/iu' => 'lokasi',
        '/\b(?:beralamat)\b/iu' => 'alamat',
        '/\b(?:berprestasi)\b/iu' => 'prestasi',
        '/\b(?:terdaftar)\b/iu' => 'daftar',
    ];

    /**
     * Pemetaan sinonim bahasa Inggris ke istilah kanonik sekolah (hanya untuk pencarian DB).
     *
     * @var array<string, string>
     */
    private const ENGLISH_TO_ID_MAP = [
        '/\boffice\s+hours\b/iu' => 'jam kerja',
        '/\bwhere\b/iu' => 'dimana',
        '/\bwhen\b/iu' => 'kapan',
        '/\blocated\b/iu' => 'berada',
        '/\b(?:address|location)\b/iu' => 'alamat',
        '/\bphone\b/iu' => 'telepon',
        '/\bcontact\b/iu' => 'kontak',
        '/\b(?:registration|admission|enroll|enrollment|register|apply)\b/iu' => 'pendaftaran',
        '/\brequirements\b/iu' => 'syarat',
        '/\bdocuments\b/iu' => 'dokumen',
        '/\bschedule\b/iu' => 'jadwal',
        '/\b(?:facilities|facility)\b/iu' => 'fasilitas',
        '/\bextracurriculars?(nya)?\b/iu' => 'ekstrakurikuler$1',
        '/\b(?:teachers?|faculty)\b/iu' => 'guru',
        '/\b(?:teaches|teach)\b/iu' => 'mengajar',
        '/\b(?:principal|headmaster)\b/iu' => 'kepala sekolah',
        '/\bvision\b/iu' => 'visi',
        '/\bmission\b/iu' => 'misi',
        '/\baccreditation\b/iu' => 'akreditasi',
        '/\bcurriculum\b/iu' => 'kurikulum',
        '/\bstudents?\b/iu' => 'siswa',
        '/\b(?:tuition|fees?|cost)\b/iu' => 'biaya',
        '/\bphysics\b/iu' => 'fisika',
        '/\b(?:mathematics|math)\b/iu' => 'matematika',
        '/\bbiology\b/iu' => 'biologi',
        '/\bchemistry\b/iu' => 'kimia',
        '/\binformatics\b/iu' => 'informatika',
        '/\bachievements?\b/iu' => 'prestasi',
        '/\bnews\b/iu' => 'berita',
        '/\blibrary\b/iu' => 'perpustakaan',
        '/\bmosque\b/iu' => 'masjid',
        '/\b(?:laboratory|lab)\b/iu' => 'laboratorium',
    ];

    /**
     * Daftar istilah kanonik sekolah untuk koreksi typo otomatis berbasis Levenshtein.
     *
     * @var array<int, string>
     */
    private const CANONICAL_TERMS = [
        'pendaftaran', 'ekstrakurikuler', 'akreditasi', 'fasilitas', 'laboratorium',
        'perpustakaan', 'kurikulum', 'beasiswa', 'formulir', 'karawitan', 'pramuka',
        'paskibra', 'futsal', 'basket', 'tartil', 'suporter', 'poliklinik', 'proyektor',
        'komputer', 'lapangan', 'musholla', 'masjid', 'kantin', 'seragam', 'prestasi',
        'publikasi', 'pengumuman', 'gelombang', 'persyaratan', 'dokumen', 'ijazah',
        'alamat', 'lokasi', 'kontak', 'whatsapp', 'telepon', 'instagram', 'youtube',
        'sejarah', 'profil', 'program', 'jurusan', 'akademik', 'pelajaran', 'fisika',
        'matematika', 'biologi', 'kimia', 'informatika', 'sosiologi', 'pembina',
        'konseling', 'operasional', 'verifikasi', 'sekolah',
    ];

    /** @var array<int, string> */
    private const ENGLISH_MARKERS = [
        'hello', 'where', 'when', 'what', 'who', 'how', 'why', 'which', 'are', 'is',
        'does', 'do', 'can', 'could', 'please', 'thank', 'thanks', 'good', 'morning',
        'afternoon', 'evening', 'located', 'available', 'teaches', 'teach', 'apply',
        'register', 'registration', 'admission', 'extracurricular', 'extracurriculars',
        'facilities', 'facility', 'teacher', 'teachers', 'principal', 'students',
        'student', 'school', 'about', 'tell', 'make', 'coffee', 'self', 'harm', 'kill',
        'myself', 'help', 'your', 'you', 'with',
    ];

    /** @var array<int, string> */
    private const INDONESIAN_MARKERS = [
        'halo', 'hai', 'apa', 'siapa', 'kapan', 'dimana', 'berapa', 'gimana', 'bagaimana',
        'kenapa', 'mengapa', 'ada', 'yang', 'dan', 'atau', 'untuk', 'dengan', 'saya',
        'aku', 'kamu', 'kak', 'min', 'dong', 'aja', 'saja', 'gak', 'tidak', 'bisa',
        'boleh', 'mau', 'ingin', 'sekolah', 'guru', 'ekskul', 'pendaftaran', 'jadwal',
        'syarat', 'alamat', 'kontak', 'visi', 'misi', 'berita', 'prestasi', 'fasilitas',
        'cara', 'buat', 'resep', 'makan', 'malam', 'pagi', 'siang', 'sore', 'makasih',
        'terima', 'kasih', 'bundir', 'bunuh', 'diri',
    ];

    /**
     * Normalisasi query: kompresi huruf berulang, slang ID, sinonim EN->ID, dan koreksi typo.
     *
     * @param  array<int, string>  $stopwords
     */
    public function normalize(string $text, array $stopwords = []): string
    {
        $normalized = $this->compressElongation($text);
        $normalized = preg_replace(array_keys(self::SLANG_MAP), array_values(self::SLANG_MAP), $normalized) ?? $normalized;
        $normalized = preg_replace(array_keys(self::ENGLISH_TO_ID_MAP), array_values(self::ENGLISH_TO_ID_MAP), $normalized) ?? $normalized;

        return $this->correctTypos($normalized, $stopwords);
    }

    /**
     * Mengompresi pengulangan 3 huruf atau lebih (misal: "halooooo" -> "halo", "kaaaak" -> "kak").
     */
    public function compressElongation(string $text): string
    {
        return preg_replace('/(\p{L})\1{2,}/u', '$1', $text) ?? $text;
    }

    /**
     * Koreksi typo ringan terhadap istilah kanonik sekolah menggunakan jarak Levenshtein.
     *
     * @param  array<int, string>  $stopwords
     */
    public function correctTypos(string $text, array $stopwords = []): string
    {
        $canonicalSet = array_flip(self::CANONICAL_TERMS);
        $stopwordSet = array_flip($stopwords);

        return preg_replace_callback('/\b([a-zA-Z]{5,})\b/', function (array $matches) use ($canonicalSet, $stopwordSet): string {
            $original = $matches[1];
            $lower = strtolower($original);

            if (isset($canonicalSet[$lower]) || isset($stopwordSet[$lower])) {
                return $original;
            }

            $suffix = '';
            $stem = $lower;
            if (strlen($lower) > 7 && str_ends_with($lower, 'nya')) {
                $stem = substr($lower, 0, -3);
                $suffix = 'nya';
            }

            if (strlen($stem) < 5 || isset($canonicalSet[$stem]) || isset($stopwordSet[$stem])) {
                return $original;
            }

            $maxDist = strlen($stem) >= 8 ? 2 : 1;
            $bestMatch = null;
            $bestDist = $maxDist + 1;

            foreach (self::CANONICAL_TERMS as $term) {
                if ($stem[0] !== $term[0] || abs(strlen($stem) - strlen($term)) > $maxDist) {
                    continue;
                }

                $dist = levenshtein($stem, $term);
                if ($dist <= $maxDist && $dist < $bestDist) {
                    $bestDist = $dist;
                    $bestMatch = $term;
                }
            }

            return $bestMatch !== null ? $bestMatch.$suffix : $original;
        }, $text) ?? $text;
    }

    /**
     * Mengekstrak kata kunci bermakna beserta bentuk stemming bahasa Indonesia (suffix & prefix aman).
     *
     * @param  array<int, string>  $stopwords
     * @return array<int, string>
     */
    public function extractKeywords(string $cleanQuery, array $stopwords): array
    {
        $words = preg_split('/[\s,\.?!]+/', strtolower($cleanQuery)) ?: [];
        $meaningful = [];

        $addIfValid = static function (string $candidate, int $minLen) use (&$meaningful, $stopwords): void {
            if (mb_strlen($candidate) >= $minLen
                && ! in_array($candidate, $stopwords, true)
                && ! in_array($candidate, self::SCHOOL_ENTITY_WORDS, true)) {
                $meaningful[] = $candidate;
            }
        };

        foreach ($words as $word) {
            $word = trim($word);
            if (mb_strlen($word) <= 2 || in_array($word, $stopwords, true) || in_array($word, self::SCHOOL_ENTITY_WORDS, true)) {
                continue;
            }

            $meaningful[] = $word;

            // Suffix stemming (mendukung berantai seperti "ruangannya" -> "ruangan" -> "ruang")
            if (str_ends_with($word, 'nya') || str_ends_with($word, 'kah') || str_ends_with($word, 'lah')) {
                $stem = mb_substr($word, 0, -3);
                $addIfValid($stem, 3);
                if (str_ends_with($stem, 'an')) {
                    $addIfValid(mb_substr($stem, 0, -2), 4);
                } elseif (str_ends_with($stem, 'kan')) {
                    $addIfValid(mb_substr($stem, 0, -3), 4);
                }
            } elseif (str_ends_with($word, 'kan')) {
                $addIfValid(mb_substr($word, 0, -3), 4);
            } elseif (str_ends_with($word, 'an')) {
                $addIfValid(mb_substr($word, 0, -2), 4);
            } elseif (str_ends_with($word, 'ku') || str_ends_with($word, 'mu')) {
                $addIfValid(mb_substr($word, 0, -2), 3);
            }

            // Prefix stemming aman untuk kata >= 6 huruf
            if (mb_strlen($word) >= 6) {
                if (str_starts_with($word, 'meng')) {
                    $addIfValid(mb_substr($word, 4), 4);
                } elseif (str_starts_with($word, 'ber') || str_starts_with($word, 'ter') || str_starts_with($word, 'men') || str_starts_with($word, 'mem')) {
                    $addIfValid(mb_substr($word, 3), 4);
                } elseif (str_starts_with($word, 'di') || str_starts_with($word, 'me')) {
                    $addIfValid(mb_substr($word, 2), 4);
                }
            }
        }

        return array_values(array_unique($meaningful));
    }

    /**
     * Mendeteksi bahasa dominan pesan pengguna ('en' atau 'id').
     */
    public function detectLanguage(string $text): string
    {
        $words = preg_split('/[^\p{L}]+/u', strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return 'id';
        }

        $enCount = 0;
        $idCount = 0;

        foreach ($words as $word) {
            if (in_array($word, self::ENGLISH_MARKERS, true)) {
                $enCount++;
            }
            if (in_array($word, self::INDONESIAN_MARKERS, true)) {
                $idCount++;
            }
        }

        if (($enCount >= 1 && $idCount === 0) || ($enCount >= 3 && $enCount > $idCount * 2)) {
            return 'en';
        }

        return 'id';
    }
}
