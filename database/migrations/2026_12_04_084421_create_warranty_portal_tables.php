<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t): void {
            $t->string('phone')->nullable();
            $t->string('verification_status')->default('incomplete')->index();
            $t->text('verification_note')->nullable();
            $t->string('google_id')->nullable()->unique();
            $t->boolean('app_notifications')->default(false);
            $t->boolean('email_notifications')->default(true);
        });
        Schema::create('portal_catalog', function (Blueprint $t): void {
            $t->id();
            $t->string('kind')->index();
            $t->string('name');
            $t->json('options')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::create('warranty_tickets', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('code')->unique();
            $t->string('application');
            $t->string('account_type');
            $t->string('request_type')->default('garansi');
            $t->date('ordered_at');
            $t->unsignedInteger('duration_days');
            $t->date('expires_at');
            $t->integer('remaining_days');
            $t->text('credentials')->nullable();
            $t->text('problem');
            $t->string('proof_path');
            $t->unsignedBigInteger('proof_bytes');
            $t->string('status')->default('submitted')->index();
            $t->string('outcome')->nullable();
            $t->text('resolution')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamp('purge_at')->nullable()->index();
            $t->timestamps();
        });
        Schema::create('ticket_events', function (Blueprint $t): void {
            $t->id();
            $t->uuid('ticket_id');
            $t->foreign('ticket_id')->references('id')->on('warranty_tickets')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained();
            $t->string('title');
            $t->text('body')->nullable();
            $t->timestamps();
        });
        Schema::create('portal_notifications', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->text('body');
            $t->string('url');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
        Schema::create('push_subscriptions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('endpoint_hash')->unique();
            $t->text('subscription');
            $t->timestamps();
        });
        Schema::create('portal_otps', function (Blueprint $t): void {
            $t->id();
            $t->string('email');
            $t->string('purpose');
            $t->string('code');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['email', 'purpose']);
        });
        Schema::create('storage_usage', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('bytes')->default(0);
        });
    }

    public function down(): void
    {
        foreach (['storage_usage', 'portal_otps', 'push_subscriptions', 'portal_notifications', 'ticket_events', 'warranty_tickets', 'portal_catalog'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['phone', 'verification_status', 'verification_note', 'google_id', 'app_notifications', 'email_notifications']));
    }
};
