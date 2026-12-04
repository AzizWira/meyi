<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('portal:purge', function (): void {
    $deleted = 0;
    foreach (DB::table('warranty_tickets')->whereNotNull('purge_at')->where('purge_at', '<=', now())->get() as $ticket) {
        DB::transaction(function () use ($ticket, &$deleted): void {
            DB::table('storage_usage')->where('id', 1)->lockForUpdate()->first();
            $current = DB::table('warranty_tickets')->where('id', $ticket->id)->first();
            if (! $current) {
                return;
            }
            if (Storage::disk('local')->exists($current->proof_path) && ! Storage::disk('local')->delete($current->proof_path)) {
                throw new RuntimeException('Bukti gagal dihapus: '.$current->id);
            }
            DB::table('storage_usage')->where('id', 1)->update(['bytes' => max(0, (int) DB::table('storage_usage')->value('bytes') - $current->proof_bytes)]);
            DB::table('portal_notifications')->where('url', '/app/tickets/'.$current->id)->delete();
            DB::table('warranty_tickets')->where('id', $current->id)->delete();
            $deleted++;
        });
    }
    DB::table('portal_otps')->where('expires_at', '<', now())->delete();
    $this->info($deleted.' pengajuan kedaluwarsa dan buktinya dihapus.');
})->purpose('Hapus pengajuan dan gambar tujuh hari setelah keputusan akhir');
Schedule::command('portal:purge')->everyMinute()->withoutOverlapping();
