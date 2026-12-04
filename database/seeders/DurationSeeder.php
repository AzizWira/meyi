<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DurationSeeder extends Seeder
{
    public function run(): void
    {
        foreach (json_decode(file_get_contents(database_path('durations.json')), true) as $duration) {
            if (! DB::table('portal_catalog')->where('kind', 'duration')->where('name', $duration['name'])->exists()) {
                DB::table('portal_catalog')->insert(['kind' => 'duration', 'name' => $duration['name'], 'days' => $duration['days'], 'options' => '[]', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
