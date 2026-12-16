<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spmb', function (Blueprint $table) {
            $table->renameColumn('registration_fee', 'legacy_registration_fee');
        });

        $this->moveContentKeys('spmb.', 'legacy.spmb.');
    }

    public function down(): void
    {
        $this->moveContentKeys('legacy.spmb.', 'spmb.');

        Schema::table('spmb', function (Blueprint $table) {
            $table->renameColumn('legacy_registration_fee', 'registration_fee');
        });
    }

    private function moveContentKeys(string $from, string $to): void
    {
        $keys = DB::table('site_content')
            ->where('key', 'like', $from.'fees.%')
            ->orWhere('key', 'like', $from.'scholarship.%')
            ->pluck('key');

        foreach ($keys as $key) {
            DB::table('site_content')->where('key', $key)->update([
                'key' => $to.substr($key, strlen($from)),
            ]);
        }
    }
};
