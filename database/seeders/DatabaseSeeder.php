<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('storage_usage')->insertOrIgnore(['id' => 1, 'bytes' => 0]);
        $this->call(DurationSeeder::class);
        $apps = json_decode(file_get_contents(database_path('catalog.json')), true);
        foreach ($apps as $name => $options) {
            DB::table('portal_catalog')->updateOrInsert(['kind' => 'application', 'name' => $name], ['options' => json_encode($options), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (['rejection' => ['No garansi', 'Lewat masa aktif', 'Tidak dapat diproses'], 'completion' => ['Akun diperbaiki', 'Akun pengganti', 'Renewal selesai']] as $kind => $names) {
            foreach ($names as $name) {
                DB::table('portal_catalog')->updateOrInsert(['kind' => $kind, 'name' => $name], ['options' => '[]', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
