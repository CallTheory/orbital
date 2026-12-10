<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The full write-up of an AI-taken message: every field the caller
 * gave, laid out by the orchestration's Save Summary step (or one
 * field per line when there isn't one). `reason` stays as the short
 * "what's it about" line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->text('summary')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('summary');
        });
    }
};
