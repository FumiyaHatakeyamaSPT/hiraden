<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('company_id')->constrained();
            $t->string('name');
            $t->string('location')->nullable();
            $t->json('settings');
            $t->unsignedInteger('version')->default(1);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });
        Schema::create('assignments', function (Blueprint $t) {
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('role', 12);
            $t->primary(['customer_id', 'user_id']);
        });
        Schema::create('connections', function (Blueprint $t) {
            $t->foreignId('company_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->primary(['company_id', 'user_id']);
        });
        Schema::create('reports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 12);
            $t->date('date');
            $t->boolean('complete')->default(false);
            $t->json('fields');
            $t->json('snapshot');
            $t->boolean('copied')->default(false);
            $t->foreignId('updated_by')->constrained('users');
            $t->unsignedInteger('version')->default(1);
            $t->timestamp('archived_at')->nullable();
            $t->boolean('parent_archived')->default(false);
            $t->timestamps();
            $t->index(['customer_id', 'kind', 'date']);
        });
        Schema::create('transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignUuid('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('source_company')->constrained('companies');
            $t->foreignId('target_company')->constrained('companies');
            $t->foreignId('recipient')->constrained('users');
            $t->json('categories');
            $t->string('status', 12)->default('pending');
            $t->uuid('result')->nullable();
            $t->timestamps();
        });
        Schema::create('changes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor')->constrained('users');
            $t->string('event');
            $t->string('subject');
            $t->longText('details')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('writes', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->uuid('token');
            $t->string('digest', 64);
            $t->string('subject');
            $t->unsignedInteger('version');
            $t->primary(['user_id', 'token']);
        });
    }

    public function down(): void
    {
        foreach (['writes', 'changes', 'transfers', 'reports', 'connections', 'assignments', 'customers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
