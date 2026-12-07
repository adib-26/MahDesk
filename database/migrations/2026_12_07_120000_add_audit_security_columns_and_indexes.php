<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('two_factor_last_timestep')->nullable();
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->string('reply_token', 32)->nullable()->unique();
        });

        foreach (DB::table('tickets')->whereNull('reply_token')->pluck('id') as $id) {
            DB::table('tickets')->where('id', $id)->update([
                'reply_token' => Str::lower(Str::random(32)),
            ]);
        }

        Schema::table('workspaces', function (Blueprint $table) {
            $table->timestamp('support_email_verified_at')->nullable();
            $table->boolean('help_center_public')->default(true);
        });

        DB::table('workspaces')->whereNotNull('support_email')->update([
            'support_email_verified_at' => now(),
        ]);

        Schema::table('tickets', function (Blueprint $table) {
            $table->index(['workspace_id', 'updated_at']);
            $table->index(['workspace_id', 'status', 'updated_at']);
            $table->index('contact_id');
            $table->index('team_id');
            $table->index('sla_policy_id');
            $table->index('created_at');
            $table->index('resolved_at');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->index('user_id');
        });

        Schema::table('workspace_members', function (Blueprint $table) {
            $table->index('user_id');
        });

        Schema::table('team_members', function (Blueprint $table) {
            $table->index('user_id');
        });

        Schema::table('ticket_messages', function (Blueprint $table) {
            $table->index(['ticket_id', 'created_at']);
            $table->index('author_id');
        });

        Schema::table('ticket_tag', function (Blueprint $table) {
            $table->index(['tag_id', 'ticket_id']);
        });

        Schema::table('ticket_attachments', function (Blueprint $table) {
            $table->index('ticket_message_id');
        });

        Schema::table('kb_articles', function (Blueprint $table) {
            $table->index('kb_category_id');
        });

        Schema::table('inbound_emails', function (Blueprint $table) {
            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('inbound_emails', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'created_at']);
        });
        Schema::table('kb_articles', function (Blueprint $table) {
            $table->dropIndex(['kb_category_id']);
        });
        Schema::table('ticket_attachments', function (Blueprint $table) {
            $table->dropIndex(['ticket_message_id']);
        });
        Schema::table('ticket_tag', function (Blueprint $table) {
            $table->dropIndex(['tag_id', 'ticket_id']);
        });
        Schema::table('ticket_messages', function (Blueprint $table) {
            $table->dropIndex(['ticket_id', 'created_at']);
            $table->dropIndex(['author_id']);
        });
        Schema::table('team_members', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
        });
        Schema::table('workspace_members', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
        });
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'updated_at']);
            $table->dropIndex(['workspace_id', 'status', 'updated_at']);
            $table->dropIndex(['contact_id']);
            $table->dropIndex(['team_id']);
            $table->dropIndex(['sla_policy_id']);
            $table->dropIndex(['created_at']);
            $table->dropIndex(['resolved_at']);
            $table->dropUnique(['reply_token']);
            $table->dropColumn('reply_token');
        });
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['support_email_verified_at', 'help_center_public']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('two_factor_last_timestep');
        });
    }
};
