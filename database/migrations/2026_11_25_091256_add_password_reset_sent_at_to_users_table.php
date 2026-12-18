<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'password_reset_sent_at')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->timestamp('password_reset_sent_at')->nullable();
            });
        }

        // Previously issued reset codes expired five minutes after delivery.
        $pending = DB::table('challenges')->select('user_id', 'expires')->where('kind', 'password')->where('expires', '>', now());
        foreach ($pending->lazyById(100, 'user_id') as $challenge) {
            DB::table('users')->where('id', $challenge->user_id)->whereNull('password_reset_sent_at')->update([
                'password_reset_sent_at' => Carbon::parse($challenge->expires)->subMinutes(5),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('password_reset_sent_at');
        });
    }
};
