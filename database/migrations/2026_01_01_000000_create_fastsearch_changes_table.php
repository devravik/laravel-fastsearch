<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateFastsearchChangesTable extends Migration
{
    public function up(): void
    {
        Schema::create('fastsearch_changes', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('index_name', 64)->index();
            $table->string('record_id', 191);
            $table->string('operation', 16);
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['index_name', 'record_id']);
            $table->index(['attempts', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fastsearch_changes');
    }
}
