<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('node_api_credentials')) return;
        Schema::create('node_api_credentials', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('node_type', 24);
            $table->unsignedBigInteger('node_id');
            $table->char('token_hash', 64);
            $table->string('status', 16)->default('active');
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('rotated_at')->nullable();
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->index(['node_type', 'node_id', 'status'], 'node_api_identity_status_index');
            $table->index('token_hash', 'node_api_token_hash_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_api_credentials');
    }
};
