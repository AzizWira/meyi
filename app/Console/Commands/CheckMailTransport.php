<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class CheckMailTransport extends Command
{
    protected $signature = 'portal:check-mail';

    protected $description = 'Periksa koneksi TLS dan autentikasi SMTP tanpa mengirim email';

    public function handle(): int
    {
        try {
            $transport = Mail::mailer()->getSymfonyTransport();
            $transport->start();
            $transport->stop();
            $this->info('SMTP TLS dan autentikasi berhasil. Tidak ada email yang dikirim.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('SMTP belum dapat dihubungkan atau diautentikasi. Periksa koneksi dan app password pada .env.');

            return self::FAILURE;
        }
    }
}
