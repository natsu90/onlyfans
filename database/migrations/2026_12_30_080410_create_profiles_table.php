<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->unsignedBigInteger('onlyfans_id')->nullable();
            $table->string('name')->nullable();
            $table->text('about')->nullable();
            $table->string('location')->nullable();
            $table->text('website')->nullable();
            $table->text('avatar_url')->nullable();
            $table->text('header_url')->nullable();
            $table->boolean('is_verified')->nullable();
            $table->date('joined_on')->nullable();
            $table->decimal('subscribe_price', 10, 2)->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('posts_count')->nullable();
            $table->unsignedBigInteger('photos_count')->nullable();
            $table->unsignedBigInteger('videos_count')->nullable();
            $table->json('payload')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->timestamp('observed_at')->nullable();
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->string('last_failure_reason')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
