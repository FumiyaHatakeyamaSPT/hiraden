<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('name');
            $t->string('login_id', 80)->unique();
            $t->string('email');
            $t->string('password');
            $t->boolean('admin')->default(false);
            $t->boolean('active')->default(true);
            $t->unsignedInteger('auth_version')->default(1);
            $t->json('profile')->nullable();
            $t->text('mfa_secret')->nullable();
            $t->unsignedBigInteger('mfa_counter')->default(0);
            $t->timestamps();
        });
        Schema::create('login_names', function (Blueprint $t) {
            $t->string('name', 80)->primary();
            $t->foreignId('user_id')->constrained();
        });
        Schema::create('challenges', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->string('kind', 20);
            $t->string('digest');
            $t->string('destination');
            $t->timestamp('expires');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->primary(['user_id', 'kind']);
        });
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        foreach (['sessions', 'challenges', 'login_names', 'users', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
