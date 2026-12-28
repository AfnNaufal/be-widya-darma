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

        DB::table('knowledge_base')
            ->where('title', 'Fasilitas SMA Widya Darma')
            ->update([
                'content' => 'Fasilitas SMA Widya Darma meliputi masjid/musholla, ruang kelas dilengkapi AC, Wi-Fi, dan LCD proyektor, laboratorium komputer, perpustakaan, poliklinik/UKS, serta lapangan olahraga.',
                'is_active' => true,
                'updated_at' => $now,
            ]);

        DB::table('knowledge_base')
            ->where('title', 'Ekstrakurikuler di SMA Widya Darma')
            ->update([
                'content' => 'SMA Widya Darma menyediakan 10 ekstrakurikuler: Karawitan, Tartil, PMR, Voli, Futsal, Pramuka, English Club, Music Club, KIR Club, dan Suporter.',
                'is_active' => true,
                'updated_at' => $now,
            ]);

        DB::table('extracurriculars')
            ->where('name', 'Seni Tari & Musik Modern')
            ->update([
                'name' => 'Music Club',
                'description' => 'Wadah ekspresi seni musik, paduan suara, dan ansambel siswa SMA Widya Darma.',
                'updated_at' => $now,
            ]);

        $missingExtracurriculars = [
            [
                'name' => 'Music Club',
                'description' => 'Wadah ekspresi seni musik, paduan suara, dan ansambel siswa SMA Widya Darma.',
            ],
            [
                'name' => 'KIR Club',
                'description' => 'Kelompok Ilmiah Remaja yang membina minat riset, penulisan karya ilmiah, dan eksperimen sains siswa.',
            ],
            [
                'name' => 'Suporter',
                'description' => 'Wadah kebersamaan dan kreativitas siswa untuk mendukung tim sekolah dalam berbagai kejuaraan dan kegiatan.',
            ],
        ];

        foreach ($missingExtracurriculars as $ekskul) {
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
