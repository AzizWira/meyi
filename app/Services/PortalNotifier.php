<?php

namespace App\Services;

use App\Jobs\DeliverPortalNotification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PortalNotifier
{
    public function send(User $user, string $title, string $body, string $url): void
    {
        DB::table('portal_notifications')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'title' => $title, 'body' => $body, 'url' => $url, 'created_at' => now(), 'updated_at' => now()]);
        DeliverPortalNotification::dispatch($user->id, $title, $body, $url, 'email')->afterCommit();
        DeliverPortalNotification::dispatch($user->id, $title, $body, $url, 'push')->afterCommit();
    }

    public function owners(string $title, string $body, string $url): void
    {
        User::whereIn('email', config('portal.owners'))->whereNotNull('email_verified_at')->each(fn (User $u) => $this->send($u, $title, $body, $url));
    }
}
