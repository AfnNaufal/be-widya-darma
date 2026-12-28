<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\KnowledgeBase;
use Illuminate\Database\Seeder;

class KnowledgeBaseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $admin = Admin::first();
        $adminId = $admin ? $admin->admin_id : 1;

        $knowledges = [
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
                'category' => 'visi_misi',
                'title' => 'Visi dan Misi SMA Widya Darma',
                'content' => 'Visi SMA Widya Darma adalah unggul dalam kepribadian optimal dalam intelektual.',
            ],
            [
                'category' => 'spmb',
                'title' => 'Informasi dan Persyaratan SPMB',
                'content' => 'Pendaftaran SPMB SMA Widya Darma dibuka secara berkala. Formulir dapat diambil di kantor TU (jam layanan 07.00–14.00 WIB) atau diunduh melalui halaman SPMB website. Persyaratan umum meliputi fotokopi ijazah/SKL SMP, kartu keluarga, akta kelahiran, dan pas foto terbaru.',
            ],
            [
                'category' => 'ekskul',
                'title' => 'Ekstrakurikuler di SMA Widya Darma',
                'content' => 'SMA Widya Darma menyediakan beragam ekstrakurikuler sesuai minat dan bakat siswa, antara lain Karawitan, Tartil, PMR, Voli, Futsal, Pramuka, English Club, serta Seni Tari & Musik.',
            ],
            [
                'category' => 'kontak',
                'title' => 'Kontak Resmi SMA Widya Darma',
                'content' => 'Untuk informasi lebih lengkap, Anda dapat menghubungi pihak sekolah melalui WhatsApp resmi 085921095353, email smawdsby@gmail.com, atau datang langsung ke Jl. Ketintang No. 147-151, Surabaya pada jam kerja 07.00–14.00 WIB.',
            ],
        ];

        foreach ($knowledges as $item) {
            KnowledgeBase::updateOrCreate(
                ['title' => $item['title']],
                [
                    'admin_id' => $adminId,
                    'category' => $item['category'],
                    'content' => $item['content'],
                    'is_active' => true,
                ]
            );
        }
    }
}
