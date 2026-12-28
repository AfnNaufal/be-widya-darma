<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('page_visits', function (Blueprint $table) {
            $table->index('visited_at', 'page_visits_visited_at_index');
            $table->index('page_path', 'page_visits_page_path_index');
            $table->index(['visitor_hash', 'visited_at'], 'page_visits_visitor_visited_index');
        });

        Schema::table('news', function (Blueprint $table) {
            $table->index(['status', 'published_at'], 'news_status_published_at_index');
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->index(['sender', 'created_at'], 'chat_messages_sender_created_index');
            $table->index(['sender', 'is_answered', 'topic'], 'chat_messages_sender_answered_topic_index');
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropIndex('chat_messages_sender_answered_topic_index');
            $table->dropIndex('chat_messages_sender_created_index');
        });

        Schema::table('news', function (Blueprint $table) {
            $table->dropIndex('news_status_published_at_index');
        });

        Schema::table('page_visits', function (Blueprint $table) {
            $table->dropIndex('page_visits_visitor_visited_index');
            $table->dropIndex('page_visits_page_path_index');
            $table->dropIndex('page_visits_visited_at_index');
        });
    }
};
