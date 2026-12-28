<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $adminId = DB::table('admins')->value('admin_id');
        if (! $adminId) {
            return;
        }

        $now = now();

        DB::table('school_profile')
            ->where('phone', '+62 812-3456-7890')
            ->update([
                'phone' => '085921095353',
                'email' => 'smawdsby@gmail.com',
                'address' => 'Jl. Ketintang No. 147-151, Surabaya',
                'updated_at' => $now,
            ]);

        $knowledgeItems = [
            [
                'category' => 'profil',
                'title' => 'Profil, Akreditasi, dan Jumlah Siswa SMA Widya Darma',
                'content' => 'SMA Widya Darma beralamat di Jl. Ketintang No. 147-151, Surabaya. Sekolah memiliki Akreditasi B dengan sekitar 140 siswa aktif, menerapkan Kurikulum Merdeka, dan mengusung program EPIC School.',
            ],
            [
                'category' => 'fasilitas',
                'title' => 'Fasilitas SMA Widya Darma',
                'content' => 'Fasilitas SMA Widya Darma meliputi masjid/musholla, ruang kelas yang dilengkapi AC dan Wi-Fi, laboratorium komputer, perpustakaan, serta lapangan olahraga.',
            ],
            [
                'category' => 'program',
                'title' => 'Kurikulum Merdeka dan Program EPIC School',
                'content' => 'SMA Widya Darma menerapkan Kurikulum Merdeka dan menjalankan program unggulan EPIC School untuk mengembangkan kemampuan akademik, karakter, kreativitas, dan potensi siswa.',
            ],
            [
                'category' => 'ekskul',
                'title' => 'Ekstrakurikuler di SMA Widya Darma',
                'content' => 'SMA Widya Darma menyediakan beragam ekstrakurikuler sesuai minat dan bakat siswa, antara lain Karawitan, Tartil, PMR, Voli, Futsal, Pramuka, English Club, serta Seni Tari & Musik.',
            ],
        ];

        foreach ($knowledgeItems as $item) {
            $exists = DB::table('knowledge_base')->where('title', $item['title'])->exists();
            if ($exists) {
                DB::table('knowledge_base')->where('title', $item['title'])->update([
                    'category' => $item['category'],
                    'content' => $item['content'],
                    'is_active' => true,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('knowledge_base')->insert([
                    'admin_id' => $adminId,
                    'category' => $item['category'],
                    'title' => $item['title'],
                    'content' => $item['content'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $extracurriculars = [
            ['name' => 'Karawitan', 'description' => 'Pembinaan seni musik tradisional karawitan dan pelestarian budaya Nusantara.'],
            ['name' => 'Tartil', 'description' => 'Pembinaan membaca Al-Qur\'an secara tartil dan penguatan nilai religius siswa.'],
            ['name' => 'PMR', 'description' => 'Palang Merah Remaja yang membina keterampilan kepalangmerahan, P3K, dan kepedulian sosial.'],
            ['name' => 'Voli', 'description' => 'Latihan bola voli dan pengembangan sportivitas tim siswa SMA Widya Darma.'],
            ['name' => 'Futsal', 'description' => 'Pengembangan bakat olahraga futsal, kerja sama tim, dan kebugaran fisik siswa.'],
            ['name' => 'Pramuka', 'description' => 'Pembinaan kemandirian, kepemimpinan, dan kepedulian lingkungan melalui kegiatan kepramukaan.'],
            ['name' => 'English Club', 'description' => 'Wadah peningkatan kemampuan berbicara, menulis, dan komunikasi bahasa Inggris siswa.'],
        ];

        foreach ($extracurriculars as $ekskul) {
            if (! DB::table('extracurriculars')->where('name', $ekskul['name'])->exists()) {
                DB::table('extracurriculars')->insert([
                    'admin_id' => $adminId,
                    'name' => $ekskul['name'],
                    'description' => $ekskul['description'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Data sync migration is intentionally left intact on rollback.
    }
};
