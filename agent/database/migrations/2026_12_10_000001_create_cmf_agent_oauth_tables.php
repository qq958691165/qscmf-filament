<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cmf_agent_oauth_chains', function (Blueprint $table): void {
            $table->id();
            $table->string('chain_id', 64)->unique();
            $table->string('client_id', 64)->index();
            $table->unsignedBigInteger('user_id');
            $table->string('user_type');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cmf_agent_oauth_clients', function (Blueprint $table): void {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('name');
            $table->string('secret_hash', 128)->nullable();
            $table->json('redirect_uris');
            $table->json('grant_types');
            $table->string('token_endpoint_auth_method', 32)->default('none');
            $table->boolean('is_first_party')->default(false);
            $table->string('tenant_slug')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cmf_agent_oauth_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->string('client_id', 64)->index();
            $table->unsignedBigInteger('user_id');
            $table->string('user_type');
            $table->text('redirect_uri');
            $table->json('scopes');
            $table->json('tools');
            // The token abilities resolved (via AgentTokens::abilities) while the user is
            // authenticated on the consent screen. Stored so the token endpoint, which
            // carries no session, mints the exact same abilities.
            $table->json('abilities');
            // Stable identity of this one authorization, carried onto every token issued
            // from this code (and its rotations) so a replay revokes exactly this chain.
            $table->string('chain_id', 64)->nullable()->index();
            $table->string('code_challenge', 128);
            $table->string('code_challenge_method', 16)->default('S256');
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->timestamps();
        });

        Schema::create('cmf_agent_oauth_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('client_id', 64)->index();
            $table->unsignedBigInteger('user_id');
            $table->string('user_type');
            $table->unsignedBigInteger('access_token_id')->nullable()->index();
            $table->string('refresh_token_hash', 64)->nullable()->unique();
            $table->json('scopes');
            $table->json('tools');
            $table->json('abilities');
            // Shared by every token in one authorization chain (initial grant + rotations).
            $table->string('chain_id', 64)->nullable()->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            // Deliberately NO foreign key on access_token_id: an ON DELETE SET NULL would
            // clear the link before the deleting listener can mark the grant revoked,
            // which let a rotated refresh token stay usable after the PAT was deleted. The
            // plain index above keeps lookups fast while we manage the association here.
        });

        Schema::create('cmf_agent_oauth_events', function (Blueprint $table): void {
            $table->id();
            $table->string('type', 40)->index();
            $table->string('client_id', 64)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip', 64)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cmf_agent_oauth_events');
        Schema::dropIfExists('cmf_agent_oauth_tokens');
        Schema::dropIfExists('cmf_agent_oauth_codes');
        Schema::dropIfExists('cmf_agent_oauth_clients');
        Schema::dropIfExists('cmf_agent_oauth_chains');
    }
};
