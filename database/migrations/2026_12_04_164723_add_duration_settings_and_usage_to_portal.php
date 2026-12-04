<?php

use Database\Seeders\DurationSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('portal_catalog', function (Blueprint $table): void {
            $table->unsignedInteger('days')->nullable();
        });
        Schema::table('warranty_tickets', function (Blueprint $table): void {
            $table->string('duration_label')->nullable();
            $table->unsignedInteger('used_days')->default(0);
        });
        DB::table('warranty_tickets')->update(['used_days' => DB::raw('CASE WHEN duration_days > remaining_days THEN duration_days - remaining_days ELSE 0 END')]);
        app(DurationSeeder::class)->run();
    }

    public function down(): void
    {
        DB::table('portal_catalog')->where('kind', 'duration')->delete();
        Schema::table('portal_catalog', fn (Blueprint $table) => $table->dropColumn('days'));
        Schema::table('warranty_tickets', fn (Blueprint $table) => $table->dropColumn(['duration_label', 'used_days']));
    }
};
