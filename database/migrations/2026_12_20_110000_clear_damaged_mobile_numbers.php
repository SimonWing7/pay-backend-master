<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Excel turned long mobile numbers into "9.72E+11" before saving a CSV, and
        // earlier uploads kept that text. The real digits are gone, so blank them
        // rather than show a payer a number that was never theirs.
        DB::table('consumers')
            ->where('mobile_number', 'like', '%E%')
            ->orderBy('id')
            ->each(function ($consumer) {
                if (preg_match('/^\d(\.\d+)?E[+-]?\d+$/i', trim((string) $consumer->mobile_number))) {
                    DB::table('consumers')->where('id', $consumer->id)->update(['mobile_number' => null]);
                }
            });
    }

    public function down(): void
    {
        // The original text cannot be recovered.
    }
};
