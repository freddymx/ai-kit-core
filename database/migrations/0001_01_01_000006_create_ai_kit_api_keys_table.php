<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function connection(): ?string
    {
        return config('ai-kit.database.connection');
    }

    private function table(): string
    {
        return config('ai-kit.database.prefix', 'ai_kit_') . 'api_keys';
    }

    public function up(): void
    {
        Schema::connection($this->connection())->create($this->table(), function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->nullable()->index();
            $table->string('name');

            // Only the SHA-256 hash of the token is stored. The plaintext token
            // is returned once (create/rotate) and can never be recovered.
            $table->string('key_hash', 64)->unique();

            // Display prefix, e.g. "aik_4f8d2a" — enough to identify a key in
            // the panel/CLI without revealing the rest of the token.
            $table->string('prefix', 32);

            // Allowed collection slugs. NULL/empty = every knowledge base.
            $table->json('collections')->nullable();

            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection())->dropIfExists($this->table());
    }
};
