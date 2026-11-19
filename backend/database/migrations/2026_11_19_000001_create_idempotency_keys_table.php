<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Réponses mémorisées pour l'en-tête Idempotency-Key (docs/06-api.md §6.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->uuid('key');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('method', 10);
            $table->string('path', 500);
            $table->char('request_hash', 64);
            $table->string('status', 12)->default('PROCESSING'); // PROCESSING, COMPLETED
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->jsonb('response_headers')->nullable();
            $table->text('response_body')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('expires_at');

            $table->index('expires_at');
        });

        // Une clé est propre à un utilisateur ; NULLS NOT DISTINCT pour les appels anonymes.
        DB::statement('CREATE UNIQUE INDEX idempotency_keys_key_user_uniq ON idempotency_keys (key, user_id) NULLS NOT DISTINCT');
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
