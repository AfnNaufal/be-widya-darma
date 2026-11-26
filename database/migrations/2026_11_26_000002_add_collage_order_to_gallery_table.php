<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahkan urutan global khusus untuk susunan foto pada kolase publik.
     */
    public function up(): void
    {
        Schema::table('gallery', function (Blueprint $table) {
            $table->unsignedInteger('collage_order')->nullable()->index()->after('sort_order');
        });

        // Foto yang sudah ada tetap memperoleh urutan stabil saat fitur diaktifkan.
        $position = 1;
        DB::table('gallery')
            ->orderBy('created_at')
            ->orderBy('gallery_id')
            ->select('gallery_id')
            ->each(function (object $gallery) use (&$position): void {
                DB::table('gallery')
                    ->where('gallery_id', $gallery->gallery_id)
                    ->update(['collage_order' => $position++]);
            });
    }

    public function down(): void
    {
        Schema::table('gallery', function (Blueprint $table) {
            $table->dropIndex(['collage_order']);
            $table->dropColumn('collage_order');
        });
    }
};
