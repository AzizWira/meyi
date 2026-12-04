<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class DeliverPortalNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $userId, public string $title, public string $body, public string $url, public string $channel = 'email') {}

    public function handle(): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }
        if ($this->channel === 'email' && $user->email_notifications) {
            Mail::send('emails.portal', ['title' => $this->title, 'body' => $this->body, 'actionUrl' => url($this->url), 'code' => null], function ($message) use ($user): void {
                $message->to($user->email)->subject($this->title.' · Store Meyi');
            });
        }
        if ($this->channel === 'push' && $user->app_notifications && config('portal.vapid_private')) {
            $push = new WebPush(['VAPID' => ['subject' => 'mailto:rusellhoney@gmail.com', 'publicKey' => config('portal.vapid_public'), 'privateKey' => config('portal.vapid_private')]]);
            foreach (DB::table('push_subscriptions')->where('user_id', $user->id)->get() as $row) {
                $push->queueNotification(Subscription::create(json_decode(decrypt($row->subscription), true)), json_encode(['title' => $this->title, 'body' => $this->body, 'url' => $this->url]));
            }
            foreach ($push->flush() as $report) {
                if ($report->isSubscriptionExpired()) {
                    DB::table('push_subscriptions')->where('endpoint_hash', hash('sha256', (string) $report->getRequest()->getUri()))->delete();
                }
            }
        }
    }
}
