<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\KnowledgeBase;
use App\Models\News;
use App\Models\PageVisit;
use App\Models\Teacher;
use App\Services\ChatbotService;
use App\Services\GeminiService;
use App\Services\ImageUploadService;
use App\Services\SiteContentService;
use App\Services\SpmbStatusService;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class SiteContentFeatureTest extends TestCase
{
    use LazilyRefreshDatabase {
        refreshDatabase as private prepareTestDatabase;
    }

    public function refreshDatabase(): void
    {
        // The default PHPUnit configuration points to an existing school database.
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
        ]);

        $this->prepareTestDatabase();
    }

    public function test_public_read_has_empty_object_before_any_content_is_saved(): void
    {
        $response = $this->getJson('/api/site-content');

        $response->assertOk()->assertContent('{"success":true,"data":{}}');
    }

    public function test_content_and_document_admin_routes_require_authentication(): void
    {
        $this->getJson('/api/admin/site-content')->assertUnauthorized();
        $this->putJson('/api/admin/site-content', ['entries' => ['home.title' => 'Baru']])->assertUnauthorized();
        $this->postJson('/api/admin/documents')->assertUnauthorized();
    }

    public function test_editing_and_resetting_an_entry_preserves_other_content_and_json_types(): void
    {
        $this->authenticateAdmin();
        $photos = [['slot' => '1', 'image' => '/storage/gallery/foto.webp', 'alt' => '', 'position' => '50% 50%']];

        $this->putJson('/api/admin/site-content', [
            'entries' => [
                'spmb.hero.customTitle' => 'Penerimaan Murid Baru',
                'publikasi.collage.overrides' => $photos,
                'publikasi.collage.layout' => ['42', ''],
                'spmb.hero.subtitle' => '',
            ],
        ])->assertOk();
        $this->putJson('/api/admin/site-content', ['entries' => ['spmb.hero.customTitle' => null]])->assertOk();

        $response = $this->getJson('/api/site-content');
        $response->assertOk()->assertExactJson([
            'success' => true,
            'data' => [
                'publikasi.collage.overrides' => $photos,
                'publikasi.collage.layout' => ['42', ''],
                'spmb.hero.subtitle' => '',
            ],
        ]);
        $this->assertDatabaseMissing('site_content', ['key' => 'spmb.hero.customTitle']);
    }

    public function test_invalid_content_map_is_rejected_without_saving_a_partial_update(): void
    {
        $this->authenticateAdmin();

        $response = $this->putJson('/api/admin/site-content', [
            'entries' => ['spmb.period.year' => 'Tidak tersimpan', 'bad key' => 'Nilai'],
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('entries');
        $this->assertDatabaseMissing('site_content', ['key' => 'spmb.period.year']);
    }

    public function test_legacy_static_content_is_hidden_and_cannot_be_overwritten_by_admin(): void
    {
        DB::table('site_content')->insert([
            ['key' => 'home.hero.line1', 'value' => '"Judul lama"'],
            ['key' => 'contact.email', 'value' => '"legacy@example.test"'],
            ['key' => 'spmb.period.year', 'value' => '"2027/2028"'],
        ]);
        $expected = ['success' => true, 'data' => ['spmb.period.year' => '2027/2028']];

        $this->getJson('/api/site-content')->assertOk()->assertExactJson($expected);
        $this->authenticateAdmin();
        $this->getJson('/api/admin/site-content')->assertOk()->assertExactJson($expected);
        $this->putJson('/api/admin/site-content', ['entries' => [
            'home.hero.line1' => 'Judul berbeda',
            'spmb.period.year' => '2028/2029',
        ]])->assertUnprocessable()->assertJsonValidationErrors('entries');
        $this->assertDatabaseHas('site_content', ['key' => 'home.hero.line1', 'value' => '"Judul lama"']);
        $this->assertDatabaseHas('site_content', ['key' => 'spmb.period.year', 'value' => '"2027/2028"']);

        $contacts = new KnowledgeBase(['category' => 'kontak', 'title' => 'Email', 'content' => 'Kontak sekolah.']);
        $context = app(ChatbotService::class)->buildContext($contacts);
        $this->assertStringContainsString('smawdsby@gmail.com', $context);
        $this->assertStringNotContainsString('legacy@example.test', $context);
    }

    public function test_database_cache_preserves_json_content_for_announcement_round_trip(): void
    {
        $this->authenticateAdmin();
        config(['cache.default' => 'database', 'cache.serializable_classes' => false]);
        $key = 'announcement.popup';
        $announcement = [
            'enabled' => true,
            'image' => '/storage/announcements/banner.webp',
            'link' => '/spmb',
            'description' => 'Guru dan siswa belajar bersama.',
        ];
        DB::table('site_content')->insert(['key' => $key, 'value' => json_encode($announcement)]);
        Cache::store('database')->put('site_content.all', [$key => (object) $announcement], 600);

        $this->getJson('/api/admin/site-content')->assertOk()->assertExactJson(['success' => true, 'data' => [$key => $announcement]]);
        $cached = $this->getJson('/api/admin/site-content')->assertOk()->json('data')[$key];
        $this->assertSame($announcement, $cached);
        $this->putJson('/api/admin/site-content', ['entries' => [$key => $cached]])->assertOk();
        $this->getJson('/api/site-content')->assertExactJson(['success' => true, 'data' => [$key => $announcement]]);

        $cached['enabled'] = false;
        $this->putJson('/api/admin/site-content', ['entries' => [$key => $cached]])->assertOk();
        $this->getJson('/api/site-content')->assertExactJson(['success' => true, 'data' => [$key => $cached]]);
    }

    public function test_admin_can_publish_and_disable_an_announcement(): void
    {
        $this->authenticateAdmin();
        $key = 'announcement.popup';
        $announcement = ['enabled' => true, 'image' => '', 'link' => '/spmb', 'description' => 'Pendaftaran'];

        $this->putJson('/api/admin/site-content', ['entries' => [$key => $announcement]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('entries');

        $announcement['image'] = '/storage/announcements/banner.webp';
        $this->putJson('/api/admin/site-content', ['entries' => [$key => $announcement]])->assertOk();
        $this->getJson('/api/site-content')->assertExactJson(['success' => true, 'data' => [$key => $announcement]]);

        $announcement['enabled'] = false;
        $this->putJson('/api/admin/site-content', ['entries' => [$key => $announcement]])->assertOk();
        $this->getJson('/api/site-content')->assertExactJson(['success' => true, 'data' => [$key => $announcement]]);
    }

    public function test_dashboard_spmb_summary_uses_the_edited_period_before_legacy_data(): void
    {
        $admin = $this->authenticateAdmin();
        $admin->spmb()->create([
            'academic_year' => '2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-07-01',
            'is_active' => true,
        ]);

        $this->getJson('/api/admin/dashboard/stats')->assertOk()
            ->assertJsonPath('data.spmb.is_active', true)
            ->assertJsonPath('data.spmb.active_academic_year', '2026/2027');
        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.period.year' => '2027/2028',
            'spmb.period.status' => 'Segera dibuka',
            'spmb.period.wave' => 'Gelombang 2',
        ]])->assertOk();

        $response = $this->getJson('/api/admin/dashboard/stats');

        $response->assertOk()
            ->assertJsonPath('data.spmb.is_active', false)
            ->assertJsonPath('data.spmb.active_academic_year', '2027/2028')
            ->assertJsonPath('data.spmb.status_label', 'Segera dibuka')
            ->assertJsonPath('data.spmb.wave', 'Gelombang 2');
        $this->getJson('/api/spmb')->assertOk()->assertJsonPath('data.0.academic_year', '2026/2027');
    }

    public function test_edited_website_facts_only_supplement_the_matching_knowledge_topic(): void
    {
        $this->authenticateAdmin();
        $chatbot = app(ChatbotService::class);
        $admissions = new KnowledgeBase(['category' => 'spmb', 'title' => 'Jadwal', 'content' => 'Lihat jadwal sekolah.']);
        $original = "Kategori: spmb\nTopik: Jadwal\nInformasi Resmi:\nLihat jadwal sekolah.";
        $this->assertSame($original, $chatbot->buildContext($admissions));
        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.period.year' => '2027/2028',
            'spmb.help.email' => 'panitia@example.test',
            'publikasi.collage.layout' => ['42', ''],
        ]])->assertOk();

        $context = $chatbot->buildContext($admissions);

        $this->assertStringStartsWith($original, $context);
        $this->assertStringContainsString('"Tahun ajaran SPMB":"2027/2028"', $context);
        $this->assertStringNotContainsString('panitia@example.test', $context);
        $this->assertStringNotContainsString('42', $context);
    }

    public function test_spmb_updates_are_available_to_visitors_dashboard_and_ai(): void
    {
        $admin = $this->authenticateAdmin();
        $admin->spmb()->create([
            'academic_year' => '2026/2027',
            'start_date' => '2026-07-01',
            'end_date' => '2027-07-01',
            'description' => 'Informasi periode lama.',
            'is_active' => true,
        ]);

        $entries = [
            'spmb.period.year' => '2028/2029',
            'spmb.period.status' => 'Ditutup',
            'spmb.hero.customTitle' => 'Penerimaan Tahun Ajaran Baru',
            'spmb.help.email' => 'panitia@example.test',
            'spmb.requirements.items' => ['Syarat terbaru'],
            'spmb.schedule.rows' => [[
                'gelombang' => 'Gelombang 1', 'date' => '1 Juni 2028',
                'status' => 'Ditutup', 'quota' => '',
            ]],
            'spmb.workflow.steps' => [['title' => 'Langkah terbaru', 'desc' => 'Siapkan berkas.']],
            'spmb.documents.brochure' => '/storage/site-content/brosur.webp',
            'spmb.documents.url' => '/documents/contoh.pdf',
        ];

        DB::table('site_content')->insert([
            'key' => 'spmb.fees.registration',
            'value' => json_encode('Rp 125.000', JSON_THROW_ON_ERROR),
        ]);
        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.fees.registration' => 'Rp 150.000',
        ]])->assertUnprocessable();
        $submitted = $entries;
        $submitted['spmb.schedule.rows'][0]['discount'] = 'Potongan Rp 50.000';
        $this->putJson('/api/admin/site-content', ['entries' => $submitted])->assertOk();
        $this->getJson('/api/site-content')->assertExactJson(['success' => true, 'data' => $entries]);
        $this->assertSame(
            $entries['spmb.schedule.rows'],
            json_decode(DB::table('site_content')->where('key', 'spmb.schedule.rows')->value('value'), true, flags: JSON_THROW_ON_ERROR),
        );
        $this->getJson('/api/admin/dashboard/stats')->assertOk()
            ->assertJsonPath('data.spmb.is_active', false)
            ->assertJsonPath('data.spmb.active_academic_year', '2028/2029');

        $source = app(ChatbotService::class)->searchWebsiteContent('Berapa biaya dan jadwal SPMB?');
        $this->assertStringContainsString('Ditutup', $source['official_fallback']);
        $this->assertStringNotContainsString('Rp 125.000', $source['context']);
        $this->assertStringContainsString('1 Juni 2028', $source['context']);
        $this->assertStringNotContainsString('Informasi periode lama.', $source['context']);
    }

    public function test_spmb_document_card_settings_are_available_on_the_website_and_to_the_chatbot(): void
    {
        $this->authenticateAdmin();
        $entries = [
            'spmb.documents.label' => 'Dokumen Calon Siswa',
            'spmb.documents.title' => 'Siapkan dokumen ini',
            'spmb.documents.intro' => 'Bawa berkas saat verifikasi.',
            'spmb.documents.items' => ['Salinan kartu keluarga', 'Rapor terbaru'],
            'spmb.requirements.items' => ['Lulusan SMP atau sederajat'],
        ];

        $this->putJson('/api/admin/site-content', ['entries' => $entries])->assertOk();
        $this->getJson('/api/site-content')->assertOk()->assertExactJson(['success' => true, 'data' => $entries]);

        $chatbot = app(ChatbotService::class);
        $source = $chatbot->searchWebsiteContent('Berkas dan dokumen pendaftaran SPMB apa saja?');
        $this->assertStringContainsString('Salinan kartu keluarga; Rapor terbaru', $source['context']);
        $this->assertStringNotContainsString('latar biru', $source['context']);

        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.documents.items' => ['   ', 100],
        ]])->assertUnprocessable();
        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.documents.title' => 100,
        ]])->assertUnprocessable();
        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.documents.items' => [],
        ]])->assertOk();

        $entries['spmb.documents.items'] = [];
        $this->getJson('/api/site-content')->assertExactJson(['success' => true, 'data' => $entries]);
        $source = $chatbot->searchWebsiteContent('Berkas dan dokumen pendaftaran SPMB apa saja?');
        $this->assertStringContainsString('Daftar berkas belum dicantumkan', $source['context']);
        $this->assertStringNotContainsString('Fotokopi ijazah', $source['context']);
    }

    public function test_spmb_headline_photo_and_word_position_are_saved_for_the_public_page(): void
    {
        $this->authenticateAdmin();
        $entries = [
            'spmb.hero.customTitle' => 'Tiket menuju masa depanmu',
            'spmb.hero.inlineImage' => '/storage/site-content/abc123.webp',
            'spmb.hero.inlineAfterWord' => 1,
        ];

        $this->putJson('/api/admin/site-content', ['entries' => $entries])->assertOk();
        $this->getJson('/api/site-content')->assertOk()->assertExactJson(['success' => true, 'data' => $entries]);

        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.hero.inlineImage' => 'https://example.test/image.webp',
        ]])->assertUnprocessable();
        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.hero.inlineAfterWord' => -1,
        ]])->assertUnprocessable();

        $this->putJson('/api/admin/site-content', ['entries' => [
            'spmb.hero.inlineImage' => '',
            'spmb.hero.inlineAfterWord' => 0,
        ]])->assertOk();
        $this->getJson('/api/site-content')->assertExactJson(['success' => true, 'data' => [
            ...$entries,
            'spmb.hero.inlineImage' => '',
            'spmb.hero.inlineAfterWord' => 0,
        ]]);
    }

    public function test_teacher_directory_grows_past_twenty_and_supports_removal(): void
    {
        $this->authenticateAdmin();
        $this->postJson('/api/admin/teachers', ['name' => 'Overflow', 'sort_order' => 1700000000000])->assertUnprocessable();
        for ($i = 1; $i <= 101; $i++) {
            $id = $this->postJson('/api/admin/teachers', ['name' => "Guru $i"])->assertCreated()->json('data.teacher_id');
        }
        $this->getJson('/api/teachers')->assertJsonCount(101, 'data');
        $this->putJson("/api/admin/teachers/$id", ['role' => 'Guru Seni'])->assertOk();
        $this->getJson("/api/teachers/$id")->assertJsonPath('data.role', 'Guru Seni');
        $this->deleteJson("/api/admin/teachers/$id")->assertOk();
        $this->getJson("/api/teachers/$id")->assertNotFound();
        $this->getJson('/api/teachers')->assertJsonCount(100, 'data');
    }

    public function test_closed_wave_never_opens_registration_on_public_dashboard_or_chat(): void
    {
        $this->authenticateAdmin();
        $entries = ['spmb.period.year' => '2027/2028', 'spmb.period.status' => 'Buka', 'spmb.schedule.rows' => [['date' => '01 Jan – 28 Feb 2027', 'status' => 'Ditutup', 'gelombang' => 'I']]];
        $this->putJson('/api/admin/site-content', ['entries' => $entries])->assertUnprocessable();
        foreach ($entries as $key => $value) {
            DB::table('site_content')->insert(['key' => $key, 'value' => json_encode($value)]);
        }
        app(SiteContentService::class)->clearCache();
        $this->assertSame('Jadwal perlu konfirmasi', $this->getJson('/api/site-content')->json('data')['spmb.period.status']);
        $this->getJson('/api/admin/dashboard/stats')->assertJsonPath('data.spmb.is_active', false);
        $this->assertStringContainsString('perlu dikonfirmasi', app(ChatbotService::class)->searchWebsiteContent('Jadwal SPMB')['official_fallback']);
        $this->travelTo(now('Asia/Jakarta')->setDate(2027, 1, 15));
        $entries['spmb.schedule.rows'][0]['status'] = 'Aktif';
        $resolver = app(SpmbStatusService::class);
        $this->assertSame('Buka', $resolver->resolve($entries));
        $this->travel(60)->days();
        $this->assertSame('Jadwal perlu konfirmasi', $resolver->resolve($entries));
    }

    public function test_public_vision_and_chat_share_the_admin_value(): void
    {
        $this->authenticateAdmin();
        $key = 'profile.vision.quote';
        $this->putJson('/api/admin/site-content', ['entries' => [$key => '  ']])->assertUnprocessable();
        $vision = 'Visi sekolah untuk uji integrasi';
        $this->putJson('/api/admin/site-content', ['entries' => [$key => $vision]])->assertOk();
        $this->assertSame($vision, $this->getJson('/api/site-content?include_profile=1')->json('data')[$key]);
        $token = $this->postJson('/api/chat/session')->assertCreated()->json('data.token');
        $response = $this->postJson('/api/chat/send', ['message' => 'Apa visi sekolah?'], ['Authorization' => 'Bearer '.$token])->assertOk();
        $response->assertJsonPath('data.topic', 'visi_misi')->assertJsonPath('data.tokens_used', 0);
        $this->assertStringContainsString($vision, $response->json('data.bot_response'));
    }

    public function test_public_requirements_ignore_old_placeholder_but_accept_abbreviations(): void
    {
        $this->authenticateAdmin();
        $key = 'spmb.requirements.items';
        DB::table('site_content')->insert(['key' => $key, 'value' => json_encode(['ww'])]);
        $this->assertSame([], $this->getJson('/api/site-content')->json('data')[$key]);
        foreach (['ww', ' '] as $bad) {
            $this->putJson('/api/admin/site-content', ['entries' => [$key => [$bad]]])->assertUnprocessable();
        }
        $this->putJson('/api/admin/site-content', ['entries' => [$key => ['KK', 'KTP']]])->assertOk();
        $this->assertSame(['KK', 'KTP'], $this->getJson('/api/site-content')->json('data')[$key]);
    }

    public function test_news_timestamp_bounds_and_future_visibility(): void
    {
        $this->authenticateAdmin();
        $news = ['title' => 'Jadwal uji', 'content' => 'Contoh', 'status' => 'Terbit'];
        $this->postJson('/api/admin/news', $news + ['published_at' => '2099-01-01'])->assertUnprocessable()->assertJsonValidationErrors('published_at');
        $response = $this->postJson('/api/admin/news', $news + ['published_at' => now()->addDay()->toISOString()])->assertCreated();
        $this->assertFalse(News::published()->whereKey($response->json('data.news_id'))->exists());
        $this->travel(2)->days();
        $this->assertTrue(News::published()->whereKey($response->json('data.news_id'))->exists());
    }

    public function test_teacher_role_update_preserves_legacy_fields_and_updates_public_views(): void
    {
        $this->authenticateAdmin();
        $teacher = Teacher::create([
            'name' => 'Guru Uji',
            'role' => 'Guru Matematika',
            'code' => 'OLD',
            'bio' => 'Deskripsi lama',
        ]);

        $this->putJson('/api/admin/teachers/'.$teacher->getKey(), ['role' => 'Guru Seni Budaya'])
            ->assertOk()->assertJsonPath('data.role', 'Guru Seni Budaya');

        $this->assertDatabaseHas('teachers', [
            'teacher_id' => $teacher->getKey(),
            'role' => 'Guru Seni Budaya',
            'code' => 'OLD',
            'bio' => 'Deskripsi lama',
        ]);
        $this->getJson('/api/teachers/'.$teacher->getKey())->assertOk()
            ->assertJsonPath('data.role', 'Guru Seni Budaya')
            ->assertJsonMissingPaths(['data.code', 'data.bio']);
        $this->getJson('/api/teachers')->assertOk()
            ->assertJsonPath('data.0.role', 'Guru Seni Budaya')
            ->assertJsonMissingPaths(['data.0.code', 'data.0.bio']);
    }

    public function test_teacher_role_rejects_blank_or_overlong_values(): void
    {
        $this->authenticateAdmin();
        $teacher = Teacher::create(['name' => 'Guru Uji', 'role' => 'Guru Matematika']);

        foreach ([null, '  ', str_repeat('a', 256)] as $role) {
            $this->putJson('/api/admin/teachers/'.$teacher->getKey(), ['role' => $role])
                ->assertUnprocessable()->assertJsonValidationErrors('role');
        }

        $this->assertDatabaseHas('teachers', ['teacher_id' => $teacher->getKey(), 'role' => 'Guru Matematika']);
    }

    public function test_teacher_can_be_created_without_a_contact_email(): void
    {
        $this->authenticateAdmin();
        $teacher = $this->postJson('/api/admin/teachers', [
            'name' => 'Nama Guru',
            'role' => 'Guru Matematika',
        ])->assertCreated()->json('data');

        $this->assertArrayNotHasKey('status', $teacher);
        $this->assertDatabaseHas('teachers', ['teacher_id' => $teacher['teacher_id'], 'email' => null]);
        $this->getJson('/api/admin/teachers/'.$teacher['teacher_id'])->assertOk()
            ->assertJsonMissingPath('data.status')->assertJsonMissingPath('data.legacy_status');
        $this->getJson('/api/teachers/'.$teacher['teacher_id'])->assertOk()->assertJsonPath('data.role', 'Guru Matematika')
            ->assertJsonMissingPath('data.email');
    }

    public function test_article_visit_is_recorded_by_the_page_tracker_once(): void
    {
        $news = $this->authenticateAdmin()->news()->create([
            'title' => 'Kegiatan Sekolah', 'slug' => 'kegiatan-sekolah', 'content' => 'Isi kegiatan.',
            'status' => 'Terbit', 'published_at' => now(),
        ]);

        $this->getJson('/api/news/kegiatan-sekolah')->assertOk();
        $this->assertDatabaseCount('page_visits', 0);
        $this->postJson('/api/visits', [
            'page_path' => '/publikasi/kegiatan-sekolah',
            'visitor_id' => 'browser-uji',
        ])->assertCreated()->assertJsonPath('data.news_id', $news->getKey());
        $this->getJson('/api/news/kegiatan-sekolah')->assertOk()->assertJsonPath('data.visits_count', 1);
        $this->assertDatabaseCount('page_visits', 1);
    }

    public function test_admin_can_upload_and_visitors_can_download_a_pdf(): void
    {
        $this->authenticateAdmin();
        $disk = Storage::fake('local');
        $pdf = UploadedFile::fake()->createWithContent('pendaftaran.pdf', "%PDF-1.4\n%%EOF\n");

        $response = $this->post('/api/admin/documents', ['file' => $pdf], ['Accept' => 'application/json']);

        $response->assertCreated()->assertJsonPath('data.name', 'pendaftaran.pdf');
        $path = $response->json('data.path');
        $disk->assertExists('site-documents/'.basename($path));
        $this->get($path)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('dokumen-sekolah.pdf');
    }

    public function test_document_upload_checks_content_type(): void
    {
        $this->authenticateAdmin();
        $path = tempnam(sys_get_temp_dir(), 'site-document-');
        file_put_contents($path, 'Isi teks biasa.');
        $file = new UploadedFile($path, 'bukan-dokumen.pdf', test: true);

        try {
            $response = $this->post('/api/admin/documents', ['file' => $file], ['Accept' => 'application/json']);
        } finally {
            unlink($path);
        }

        $response->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_upload_rejects_an_unreadable_base64_image(): void
    {
        $this->authenticateAdmin();
        $disk = Storage::fake('public');

        $response = $this->postJson('/api/admin/upload', [
            'folder' => 'content',
            'image' => 'data:image/png;base64,'.base64_encode('bukan gambar'),
        ]);

        $response->assertUnprocessable();
        $this->assertSame([], $disk->allFiles());
    }

    public function test_public_teacher_list_and_detail_expose_only_profile_fields(): void
    {
        $teacher = Teacher::create([
            'name' => 'Guru Publik',
            'code' => 'OLD',
            'bio' => 'Deskripsi lama',
            'email' => 'pengajar@example.test',
            'nip' => '20001234',
            'phone' => '081234567890',
            'address' => 'Alamat pribadi',
        ]);
        $expectedFields = ['teacher_id', 'name', 'role', 'image', 'education'];

        $list = $this->getJson('/api/teachers')->assertOk()->json('data.0');
        $detail = $this->getJson('/api/teachers/'.$teacher->getKey())->assertOk()->json('data');

        $this->assertEqualsCanonicalizing($expectedFields, array_keys($list));
        $this->assertEqualsCanonicalizing($expectedFields, array_keys($detail));
    }

    public function test_draft_future_and_inactive_records_are_excluded_from_public_detail(): void
    {
        $this->freezeTime();
        $admin = $this->authenticateAdmin();
        $rows = [
            ['title' => 'Draf', 'slug' => 'artikel-draf', 'status' => 'Draf', 'published_at' => now()->subDay()],
            ['title' => 'Terjadwal', 'slug' => 'belum-terbit', 'status' => 'Terbit', 'published_at' => now()->addDay()],
            ['title' => 'Publik', 'slug' => 'sudah-terbit', 'status' => 'published', 'published_at' => now()->subDay()],
        ];
        foreach ($rows as $row) {
            $admin->news()->create([...$row, 'content' => 'Isi berita']);
        }
        $spmb = $admin->spmb()->create([
            'academic_year' => '2026/2027',
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'is_active' => false,
        ]);

        $this->getJson('/api/news')->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/news/artikel-draf')->assertNotFound();
        $this->getJson('/api/news/belum-terbit')->assertNotFound();
        $this->getJson('/api/news/sudah-terbit')->assertOk();
        $this->getJson('/api/spmb/'.$spmb->getKey())->assertNotFound();
    }

    public function test_news_saves_text_and_photo_changes_without_resetting_existing_photo_identity(): void
    {
        $admin = $this->authenticateAdmin();
        $disk = Storage::fake('public');
        $disk->put('gallery/awal.webp', 'foto awal');
        $disk->put('gallery/sampul-baru.webp', 'foto baru');
        $news = $admin->news()->create([
            'title' => 'Awal', 'slug' => 'berita', 'content' => 'Isi berita', 'image_url' => '/storage/gallery/awal.webp',
        ]);
        $first = $news->galleries()->create([
            'admin_id' => $admin->getKey(), 'title' => 'Pertama', 'image_url' => '/storage/gallery/awal.webp',
            'collage_order' => 4, 'sort_order' => 1, 'is_cover' => true, 'created_at' => now(),
        ]);
        $cover = $news->galleries()->create([
            'admin_id' => $admin->getKey(), 'title' => 'Kedua', 'image_url' => '/storage/gallery/sampul-baru.webp',
            'collage_order' => 19, 'sort_order' => 2, 'created_at' => now(),
        ]);
        $url = '/api/admin/news/'.$news->getKey();

        $this->putJson($url, ['title' => 'Judul baru', 'excerpt' => 'Ringkasan'])
            ->assertOk()->assertJsonPath('data.galleries.0.gallery_id', $first->getKey());
        $response = $this->putJson($url, [
            'photos' => [
                ['id' => $cover->getKey(), 'url' => $cover->image_url, 'caption' => 'Sampul baru', 'order' => 1],
                ['id' => $first->getKey(), 'url' => $first->image_url, 'caption' => 'Foto kedua', 'order' => 2],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('data.excerpt', 'Ringkasan')
            ->assertJsonPath('data.image_url', $cover->image_url)
            ->assertJsonPath('data.galleries.0.gallery_id', $cover->getKey())
            ->assertJsonPath('data.galleries.0.collage_order', 19)
            ->assertJsonPath('data.galleries.1.gallery_id', $first->getKey())
            ->assertJsonPath('data.galleries.1.collage_order', 4);
        $this->assertSame('Judul baru', News::findOrFail($news->getKey())->title);
        $disk->assertExists('gallery/awal.webp');
    }

    public function test_upload_rejects_oversized_base64_image_on_upload_and_crud_endpoints(): void
    {
        $this->authenticateAdmin();
        Storage::fake('public');
        $oversized = 'data:image/png;base64,'.str_repeat('A', ImageUploadService::MAX_BASE64_LENGTH);

        $this->postJson('/api/admin/upload', [
            'folder' => 'content',
            'image' => $oversized,
        ])->assertUnprocessable()->assertJsonPath('message', 'Ukuran gambar maksimal 5 MB.');

        $this->postJson('/api/admin/teachers', [
            'name' => 'Guru Uji',
            'image' => $oversized,
        ])->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    public function test_page_visit_deduplicates_recent_visits_and_applies_rate_limit(): void
    {
        $this->freezeTime();
        $payload = ['page_path' => '/profil', 'visitor_id' => 'visitor-dedup'];

        $this->postJson('/api/visits', $payload)->assertCreated();
        $this->postJson('/api/visits', $payload)->assertOk();
        $this->assertDatabaseCount('page_visits', 1);

        $this->travel(6)->minutes();
        $this->postJson('/api/visits', $payload)->assertCreated();
        $this->assertDatabaseCount('page_visits', 2);

        for ($i = 0; $i < 59; $i++) {
            $this->postJson('/api/visits', $payload)->assertOk();
        }

        $this->postJson('/api/visits', $payload)->assertTooManyRequests();
    }

    public function test_admin_login_escapes_sql_like_wildcards_in_username(): void
    {
        Admin::create([
            'name' => 'Admin Valid',
            'email' => 'admin@widyadarma.sch.id',
            'password' => Hash::make('password123'),
        ]);

        $this->postJson('/api/admin/login', [
            'username' => '%',
            'password' => 'password123',
        ])->assertUnauthorized();

        $this->postJson('/api/admin/login', [
            'username' => 'admin',
            'password' => 'password123',
        ])->assertOk();
    }

    public function test_two_seeded_admins_can_be_logged_in_simultaneously_without_conflict(): void
    {
        $this->seed(AdminSeeder::class);

        $login1 = $this->postJson('/api/admin/login', [
            'email' => 'admin@widyadarma.sch.id',
            'password' => 'password123',
        ])->assertOk();

        $login2 = $this->postJson('/api/admin/login', [
            'email' => 'admintest@test.com',
            'password' => 'admintest123',
        ])->assertOk();

        $token1 = $login1->json('data.token');
        $token2 = $login2->json('data.token');

        $this->assertNotEmpty($token1);
        $this->assertNotEmpty($token2);
        $this->assertNotSame($token1, $token2);

        $this->withHeader('Authorization', 'Bearer '.$token1)
            ->getJson('/api/admin/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'admin@widyadarma.sch.id');

        $this->withHeader('Authorization', 'Bearer '.$token2)
            ->getJson('/api/admin/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'admintest@test.com');

        $this->withHeader('Authorization', 'Bearer '.$token2)
            ->postJson('/api/admin/logout')
            ->assertOk();

        $this->withHeader('Authorization', 'Bearer '.$token2)
            ->getJson('/api/admin/me')
            ->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer '.$token1)
            ->getJson('/api/admin/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'admin@widyadarma.sch.id');
    }

    public function test_profile_updates_sync_to_site_content_and_chatbot_answers(): void
    {
        $this->authenticateAdmin();

        $this->putJson('/api/admin/profile', [
            'school_name' => 'SMA Widya Darma Surabaya',
            'address' => 'Jl. Baru Pendidikan No. 99, Surabaya',
            'phone' => '08111222333',
            'email' => 'halo@widyadarma.sch.id',
            'vision' => 'Visi terbaru dari profil',
            'mission' => "1. Misi pertama terbaru.\n2. Misi kedua terbaru.",
        ])->assertCreated();

        $contact = app(SiteContentService::class)->schoolContact();
        $this->assertSame('Jl. Baru Pendidikan No. 99, Surabaya', $contact['address']);
        $this->assertSame('08111222333', $contact['whatsapp']);
        $this->assertSame('halo@widyadarma.sch.id', $contact['email']);

        $profileData = $this->getJson('/api/site-content?include_profile=1')->assertOk()->json('data');
        $this->assertSame('Visi terbaru dari profil', $profileData['profile.vision.quote']);
        $this->assertSame('Misi pertama terbaru.', $profileData['profile.mission.points'][0]['description']);
        $this->assertSame('Misi kedua terbaru.', $profileData['profile.mission.points'][1]['description']);

        $this->mock(GeminiService::class, fn (MockInterface $mock) => $mock->shouldReceive('generateAnswer')
            ->once()->andReturn(['success' => false, 'tokens_used' => 0]));
        $token = $this->postJson('/api/chat/session')->assertCreated()->json('data.token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->postJson('/api/chat/send', ['message' => 'Apa alamat, email dan WA sekolah?'], $headers)
            ->assertOk()
            ->assertJsonPath('data.bot_response', 'Alamat sekolah: Jl. Baru Pendidikan No. 99, Surabaya. Email sekolah: halo@widyadarma.sch.id. WhatsApp resmi sekolah: 08111222333.');

        $missionReply = $this->postJson('/api/chat/send', ['message' => 'Apa misi sekolah?'], $headers)
            ->assertOk()->json('data.bot_response');
        $this->assertStringContainsString('Misi pertama terbaru.', $missionReply);
        $this->assertStringContainsString('Misi kedua terbaru.', $missionReply);
    }

    public function test_site_content_is_cached_and_invalidated_on_admin_update(): void
    {
        $this->authenticateAdmin();
        $this->putJson('/api/admin/site-content', [
            'entries' => [SiteContentService::SPMB_YEAR => '2027/2028'],
        ])->assertOk();

        // Warm cache
        $this->getJson('/api/site-content')->assertOk()
            ->assertJsonPath('data', [SiteContentService::SPMB_YEAR => '2027/2028']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/site-content')->assertOk()
            ->assertJsonPath('data', [SiteContentService::SPMB_YEAR => '2027/2028']);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $siteContentReads = array_filter($queries, fn (string $sql) => str_contains($sql, 'site_content'));
        $this->assertCount(0, $siteContentReads);

        // Update invalidates cache immediately
        $this->putJson('/api/admin/site-content', [
            'entries' => [SiteContentService::SPMB_YEAR => '2028/2029'],
        ])->assertOk();

        $this->getJson('/api/site-content')->assertOk()
            ->assertJsonPath('data', [SiteContentService::SPMB_YEAR => '2028/2029']);
    }

    public function test_dashboard_stats_aggregates_monthly_traffic_news_and_knowledge_base_counts(): void
    {
        $admin = $this->authenticateAdmin();
        $admin->news()->create([
            'title' => 'Terbit', 'slug' => 'terbit-1', 'content' => 'Isi',
            'status' => 'Terbit', 'published_at' => now()->subDay(),
        ]);
        $admin->news()->create([
            'title' => 'Draf', 'slug' => 'draf-1', 'content' => 'Isi',
            'status' => 'Draf', 'published_at' => null,
        ]);
        $admin->news()->create([
            'title' => 'Terjadwal', 'slug' => 'jadwal-1', 'content' => 'Isi',
            'status' => 'Terbit', 'published_at' => now()->addDay(),
        ]);
        KnowledgeBase::create([
            'admin_id' => $admin->admin_id, 'category' => 'spmb', 'title' => 'Aktif',
            'content' => 'Info', 'is_active' => true,
        ]);
        KnowledgeBase::create([
            'admin_id' => $admin->admin_id, 'category' => 'spmb', 'title' => 'Nonaktif',
            'content' => 'Info', 'is_active' => false,
        ]);

        $lastMonth = now()->subMonthNoOverflow()->startOfMonth()->addDays(2);
        PageVisit::create(['page_path' => '/', 'visitor_hash' => hash('sha256', 'u1'), 'visited_at' => now()]);
        PageVisit::create(['page_path' => '/profil', 'visitor_hash' => hash('sha256', 'u1'), 'visited_at' => now()]);
        PageVisit::create(['page_path' => '/', 'visitor_hash' => hash('sha256', 'u2'), 'visited_at' => $lastMonth]);

        $response = $this->getJson('/api/admin/dashboard/stats')->assertOk();
        $response->assertJsonPath('data.news.total', 3)
            ->assertJsonPath('data.news.published', 1)
            ->assertJsonPath('data.news.draft', 2)
            ->assertJsonPath('data.knowledge_base.total', 2)
            ->assertJsonPath('data.knowledge_base.active', 1);

        $monthly = collect($response->json('data.website_traffic.monthly'))->keyBy('month');
        $this->assertSame(2, $monthly->get(now()->format('Y-m'))['views']);
        $this->assertSame(1, $monthly->get(now()->format('Y-m'))['unique_visitors']);
        $this->assertSame(1, $monthly->get($lastMonth->format('Y-m'))['views']);
        $this->assertSame(1, $monthly->get($lastMonth->format('Y-m'))['unique_visitors']);
    }

    public function test_dashboard_chatbot_stats_avoids_n_plus_one_for_unanswered_questions(): void
    {
        $this->authenticateAdmin();
        $session = ChatSession::create(['visitor_token' => 'stats-n1', 'started_at' => now()]);

        // Direct reply_to_message_id pairs
        for ($i = 1; $i <= 5; $i++) {
            $user = ChatMessage::create([
                'session_id' => $session->session_id,
                'sender' => 'user',
                'message' => "Pertanyaan langsung {$i}",
                'created_at' => now()->subMinutes(20 - $i),
            ]);
            ChatMessage::create([
                'session_id' => $session->session_id,
                'reply_to_message_id' => $user->message_id,
                'sender' => 'bot',
                'message' => "Belum tahu {$i}",
                'topic' => 'unknown',
                'is_answered' => false,
                'tokens_used' => 10,
                'created_at' => now()->subMinutes(20 - $i),
            ]);
        }

        // Legacy pair without reply_to_message_id
        ChatMessage::create([
            'session_id' => $session->session_id,
            'sender' => 'user',
            'message' => 'Pertanyaan legacy',
            'created_at' => now()->subMinute(),
        ]);
        ChatMessage::create([
            'session_id' => $session->session_id,
            'sender' => 'bot',
            'message' => 'Luar topik legacy',
            'topic' => 'out_of_scope',
            'is_answered' => false,
            'tokens_used' => 0,
            'created_at' => now()->subMinute(),
        ]);

        // Answered pair
        $answeredUser = ChatMessage::create([
            'session_id' => $session->session_id,
            'sender' => 'user',
            'message' => 'Halo',
            'created_at' => now(),
        ]);
        ChatMessage::create([
            'session_id' => $session->session_id,
            'reply_to_message_id' => $answeredUser->message_id,
            'sender' => 'bot',
            'message' => 'Halo juga!',
            'topic' => 'greeting',
            'is_answered' => true,
            'tokens_used' => 25,
            'created_at' => now(),
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson('/api/admin/dashboard/chatbot-stats')->assertOk();
        $chatMessageQueries = array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql) => str_contains($sql, 'chat_messages')
        );
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(3, count($chatMessageQueries));
        $response->assertJsonPath('data.summary.total_sessions', 1)
            ->assertJsonPath('data.summary.total_user_questions', 7)
            ->assertJsonPath('data.summary.total_bot_responses', 7)
            ->assertJsonPath('data.summary.answered_count', 1)
            ->assertJsonPath('data.summary.unanswered_count', 6)
            ->assertJsonPath('data.summary.total_tokens_used', 75)
            ->assertJsonPath('data.recent_unanswered_questions.0.question', 'Pertanyaan legacy')
            ->assertJsonPath('data.recent_unanswered_questions.1.question', 'Pertanyaan langsung 5');
    }

    private function authenticateAdmin(): Admin
    {
        $token = Str::random(64);
        $admin = Admin::create([
            'name' => 'Editor Situs',
            'email' => 'editor@example.test',
            'password' => Str::random(36),
            'api_token' => hash('sha256', $token),
            'api_token_expires_at' => now()->addHour(),
        ]);
        $this->withToken($token);

        return $admin;
    }
}
