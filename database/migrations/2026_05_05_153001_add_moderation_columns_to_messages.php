<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->boolean('is_hidden')->default(false)->after('body');
            $table->timestamp('hidden_at')->nullable()->after('is_hidden');
            $table->foreignUuid('hidden_by')->nullable()->after('hidden_at')->constrained('users')->nullOnDelete();
            $table->index('is_hidden');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropForeign(['hidden_by']);
            $table->dropIndex(['is_hidden']);
            $table->dropColumn(['is_hidden', 'hidden_at', 'hidden_by']);
        });
    }
};
