<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\PortalNotifier;
use App\Services\ProofStorage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalController extends Controller
{
    public function __construct(private PortalNotifier $notifier, private ProofStorage $proofs) {}

    private function verified(Request $r): void
    {
        abort_unless($r->user()->email_verified_at, 403, 'Verifikasi email terlebih dahulu.');
    }

    private function owner(Request $r): void
    {
        abort_unless($r->user()->isOwner(), 403);
    }

    private function ticket(Request $r, string $id): object
    {
        $t = DB::table('warranty_tickets')->where('id', $id)->first();
        abort_unless($t, 404);
        abort_unless($r->user()->isOwner() || $t->user_id === $r->user()->id, 403);
        abort_if($t->purge_at && now()->greaterThanOrEqualTo($t->purge_at), 410, 'Pengajuan ini sudah melewati masa simpan tujuh hari.');

        return $t;
    }

    public function bootstrap(Request $r): mixed
    {
        $u = $r->user();
        $owner = $u->isOwner();
        $tickets = DB::table('warranty_tickets')->join('users', 'users.id', '=', 'warranty_tickets.user_id')
            ->when(! $owner, fn ($q) => $q->where('user_id', $u->id))
            ->where(fn ($q) => $q->whereNull('purge_at')->orWhere('purge_at', '>', now()))
            ->select('warranty_tickets.id', 'code', 'application', 'account_type', 'status', 'outcome', 'warranty_tickets.created_at', 'ordered_at', 'remaining_days', 'users.name as reseller', 'purge_at')
            ->latest('warranty_tickets.created_at')->get();
        $catalog = DB::table('portal_catalog')->when(! $owner, fn ($q) => $q->where('active', true))->orderBy('name')->get()->map(function ($x) {
            $x->options = json_decode($x->options ?? '[]');

            return $x;
        });

        return response()->json(['user' => array_merge($u->toArray(), ['is_owner' => $owner, 'can_submit' => $u->canSubmit()]), 'tickets' => $tickets, 'catalog' => $catalog,
            'resellers' => $owner ? User::whereNotIn('email', config('portal.owners'))->select('id', 'name', 'email', 'phone', 'verification_status', 'verification_note', 'created_at')->get() : [],
            'notifications' => DB::table('portal_notifications')->where('user_id', $u->id)->latest()->limit(60)->get(),
            'storage' => $owner ? ['used' => (int) (DB::table('storage_usage')->value('bytes') ?? 0), 'limit' => config('portal.storage_limit')] : null,
            'vapid_key' => config('portal.vapid_public'), 'report_date' => now()->toDateString()]);
    }

    public static function normalizePhone(string $phone): string
    {
        if (! preg_match('/^[+\d\s().-]+$/', $phone)) {
            throw ValidationException::withMessages(['phone' => 'Gunakan nomor WhatsApp Indonesia yang valid.']);
        }
        $phone = preg_replace('/[\s().-]/', '', $phone);
        if (str_starts_with($phone, '+62')) {
            $phone = substr($phone, 1);
        } elseif (str_starts_with($phone, '08')) {
            $phone = '62'.substr($phone, 1);
        }
        if (! preg_match('/^628[1-9][0-9]{7,10}$/', $phone)) {
            throw ValidationException::withMessages(['phone' => 'Contoh nomor yang benar: 081234567890 atau +6281234567890.']);
        }

        return $phone;
    }

    public function verification(Request $r): mixed
    {
        $this->verified($r);
        abort_if($r->user()->isOwner(), 403);
        $data = $r->validate(['name' => 'required|string|max:100', 'phone' => 'required|string|max:30']);
        $phone = self::normalizePhone($data['phone']);
        abort_if($r->user()->verification_status === 'pending', 409, 'Permintaan kamu sedang diperiksa.');
        $r->user()->update(['name' => $data['name'], 'phone' => $phone, 'verification_status' => 'pending', 'verification_note' => null]);
        $this->notifier->owners('Permintaan verifikasi reseller', $data['name'].' menunggu pengecekan nomor WhatsApp.', '/app/resellers/'.$r->user()->id);

        return response()->json(['message' => 'Permintaan terkirim. Owner akan mencocokkan data kamu.']);
    }

    public function verifyReseller(Request $r, int $id): mixed
    {
        $this->owner($r);
        $r->validate(['decision' => 'required|in:approved,rejected', 'note' => 'required_if:decision,rejected|nullable|string|max:2000']);
        $u = User::findOrFail($id);
        abort_if($u->isOwner(), 403);
        abort_unless($u->email_verified_at && $u->phone && $u->verification_status === 'pending', 409, 'Permintaan sudah berubah atau belum lengkap.');
        $u->update(['verification_status' => $r->decision, 'verification_note' => $r->note]);
        $this->notifier->send($u, $r->decision === 'approved' ? 'Akses reseller sudah aktif' : 'Verifikasi perlu diperbaiki', $r->note ?: 'Sekarang kamu bisa mengajukan garansi.', '/app/verification');

        return response()->json(['message' => 'Keputusan verifikasi tersimpan.']);
    }

    public function create(Request $r): mixed
    {
        abort_unless($r->user()->canSubmit(), 403, 'Akun reseller harus diverifikasi terlebih dahulu.');
        $d = $r->validate(['application_id' => 'required|integer', 'account_type' => 'required|string|max:100', 'request_type' => 'required|in:garansi,renewal',
            'ordered_at' => 'required|date|before_or_equal:today', 'duration_id' => 'required|integer',
            'problem' => 'required|string|min:5|max:5000', 'email' => 'nullable|email|max:250', 'password' => 'nullable|string|max:250',
            'profile' => 'nullable|string|max:100', 'pin' => 'nullable|string|max:100', 'team' => 'nullable|string|max:200',
            'renew_month' => 'required_if:request_type,renewal|nullable|integer|min:2|max:120', 'new_email' => 'nullable|email|max:250',
            'proof' => 'required|file|max:20480']);
        $app = DB::table('portal_catalog')->where('id', $d['application_id'])->where('kind', 'application')->where('active', true)->first();
        abort_unless($app && in_array($d['account_type'], json_decode($app->options ?? '[]', true), true), 422, 'Aplikasi atau tipe akun tidak tersedia.');
        $duration = DB::table('portal_catalog')->where('id', $d['duration_id'])->where('kind', 'duration')->where('active', true)->first();
        abort_unless($duration && $duration->days > 0, 422, 'Pilih durasi aktif yang tersedia.');
        $durationDays = (int) $duration->days;
        $orderedAt = Carbon::parse($d['ordered_at'])->startOfDay();
        $usedDays = min($durationDays, max(0, (int) $orderedAt->diffInDays(now()->startOfDay(), false)));
        $proof = $this->proofs->convert($r->file('proof'));
        $expiry = $orderedAt->copy()->addDays($durationDays);
        $id = (string) Str::uuid();
        $code = 'MY-'.strtoupper(substr(str_replace('-', '', $id), 0, 8));
        try {
            DB::transaction(function () use ($r, $d, $app, $proof, $expiry, $duration, $durationDays, $usedDays, $id, $code): void {
                $usage = DB::table('storage_usage')->where('id', 1)->lockForUpdate()->first();
                if (($usage->bytes ?? 0) + $proof['size'] > config('portal.storage_limit')) {
                    abort(507, 'Penyimpanan penuh. Silakan hubungi Kak Awi 081215750925.');
                }
                $this->proofs->save($proof);
                DB::table('storage_usage')->where('id', 1)->increment('bytes', $proof['size']);
                DB::table('warranty_tickets')->insert(['id' => $id, 'user_id' => $r->user()->id, 'code' => $code, 'application' => $app->name, 'account_type' => $d['account_type'], 'request_type' => $d['request_type'],
                    'ordered_at' => $d['ordered_at'], 'duration_label' => $duration->name, 'duration_days' => $durationDays, 'used_days' => $usedDays, 'expires_at' => $expiry->toDateString(), 'remaining_days' => $durationDays - $usedDays,
                    'credentials' => encrypt(json_encode(collect($d)->only(['email', 'password', 'profile', 'pin', 'team', 'renew_month', 'new_email'])->all())),
                    'problem' => $d['problem'], 'proof_path' => $proof['path'], 'proof_bytes' => $proof['size'], 'status' => 'submitted', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('ticket_events')->insert(['ticket_id' => $id, 'user_id' => $r->user()->id, 'title' => 'Pengajuan dikirim', 'body' => 'Bukti dan data sudah diterima.', 'created_at' => now(), 'updated_at' => now()]);
                $this->notifier->owners('Garansi baru · '.$code, $r->user()->name.' mengajukan '.$app->name.'.', '/app/tickets/'.$id);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($proof['path']);
            throw $e;
        }

        return response()->json(['id' => $id, 'message' => 'Pengajuan berhasil dikirim.'], 201);
    }

    public function detail(Request $r, string $id): mixed
    {
        $t = $this->ticket($r, $id);
        $t->credentials = json_decode(decrypt($t->credentials ?? encrypt('{}')), true);
        $t->reseller = User::find($t->user_id)?->only('name', 'phone', 'email');
        unset($t->proof_path);
        $t->events = DB::table('ticket_events')->where('ticket_id', $id)->oldest()->get();

        return response()->json($t);
    }

    public function decision(Request $r, string $id): mixed
    {
        $r->validate(['action' => 'required|in:processing,completed,rejected,cancelled', 'outcome' => 'nullable|string|max:250', 'resolution' => 'nullable|string|max:5000']);
        $t = $this->ticket($r, $id);
        $owner = $r->user()->isOwner();
        if (! $owner) {
            abort_unless($r->action === 'cancelled' && $t->status === 'submitted', 403, 'Pengajuan yang sudah diproses tidak dapat dibatalkan.');
        } else {
            abort_unless(in_array($t->status, ['submitted', 'processing'], true), 409, 'Pengajuan sudah memiliki keputusan akhir.');
        }
        if (in_array($r->action, ['completed', 'rejected'], true)) {
            $r->validate(['outcome' => 'required|string', 'resolution' => 'required|string|min:3|max:5000']);
            abort_unless(DB::table('portal_catalog')->where('kind', $r->action === 'rejected' ? 'rejection' : 'completion')->where('name', $r->outcome)->where('active', true)->exists(), 422, 'Pilih hasil yang tersedia.');
        }
        $final = in_array($r->action, ['completed', 'rejected', 'cancelled'], true);
        if ($owner && $r->action === 'cancelled') {
            $r->validate(['resolution' => 'required|string|min:3|max:5000']);
        }
        $titles = ['processing' => 'Sedang diproses', 'completed' => 'Pengajuan selesai', 'rejected' => 'Pengajuan ditolak', 'cancelled' => 'Pengajuan dibatalkan'];
        DB::transaction(function () use ($r, $id, $t, $final, $titles, $owner): void {
            $updated = DB::table('warranty_tickets')->where('id', $id)->where('status', $t->status)->update(['status' => $r->action, 'outcome' => $r->outcome, 'resolution' => $r->resolution,
                'resolved_at' => $final ? now() : null, 'purge_at' => $final ? now()->addDays(7) : null, 'updated_at' => now()]);
            abort_unless($updated, 409, 'Status sudah berubah. Muat ulang pengajuan.');
            DB::table('ticket_events')->insert(['ticket_id' => $id, 'user_id' => $r->user()->id, 'title' => $titles[$r->action], 'body' => $r->resolution, 'created_at' => now(), 'updated_at' => now()]);
            if ($owner) {
                $this->notifier->send(User::findOrFail($t->user_id), $titles[$r->action].' · '.$t->code, $r->resolution ?: 'Owner sedang memeriksa pengajuan kamu.', '/app/tickets/'.$id);
            } else {
                $this->notifier->owners($titles[$r->action], $t->code.' dibatalkan oleh reseller.', '/app/tickets/'.$id);
            }
        });

        return response()->json(['message' => 'Status pengajuan diperbarui.']);
    }

    public function proof(Request $r, string $id): mixed
    {
        $t = $this->ticket($r, $id);
        $path = Storage::disk('local')->path($t->proof_path);
        abort_unless(is_file($path), 404);
        if ($r->boolean('download')) {
            $this->owner($r);
            $image = imagecreatefromwebp($path);
            $jpg = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($jpg, 0, 0, imagecolorallocate($jpg, 255, 255, 255));
            imagecopy($jpg, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

            return response()->streamDownload(function () use ($jpg, $image): void {
                imagejpeg($jpg, null, 92);
                imagedestroy($jpg);
                imagedestroy($image);
            }, $t->code.'.jpg', ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
        }

        return response()->file($path, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store']);
    }

    public function preferences(Request $r): mixed
    {
        $d = $r->validate(['app_notifications' => 'required|boolean', 'email_notifications' => 'required|boolean']);
        $r->user()->update($d);

        return response()->json(['message' => 'Preferensi notifikasi tersimpan.']);
    }

    public function subscription(Request $r): mixed
    {
        $r->validate(['endpoint' => 'required|url|max:3000', 'keys.p256dh' => 'required|string|max:300', 'keys.auth' => 'required|string|max:100']);
        $host = parse_url($r->endpoint, PHP_URL_HOST);
        $allowed = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'];
        abort_unless(parse_url($r->endpoint, PHP_URL_SCHEME) === 'https' && (in_array($host, $allowed, true) || str_ends_with($host, '.notify.windows.com') || str_ends_with($host, '.push.apple.com')), 422, 'Layanan push tidak dikenali.');
        DB::table('push_subscriptions')->updateOrInsert(['endpoint_hash' => hash('sha256', $r->endpoint)], ['user_id' => $r->user()->id, 'subscription' => encrypt(json_encode($r->only('endpoint', 'keys'))), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'Perangkat terhubung.']);
    }

    public function catalog(Request $r): mixed
    {
        $this->owner($r);
        $d = $r->validate(['id' => 'nullable|integer', 'kind' => 'required|in:application,rejection,completion,duration', 'name' => 'required|string|max:150', 'days' => 'required_if:kind,duration|nullable|integer|min:1|max:3650', 'options' => 'nullable|array|max:60', 'options.*' => 'required|string|max:100', 'active' => 'required|boolean']);
        if ($d['kind'] === 'application' && empty($d['options'])) {
            throw ValidationException::withMessages(['options' => 'Tambahkan minimal satu tipe akun.']);
        }
        $values = ['kind' => $d['kind'], 'name' => $d['name'], 'days' => $d['kind'] === 'duration' ? (int) $d['days'] : null, 'options' => json_encode($d['options'] ?? []), 'active' => $d['active'], 'updated_at' => now()];
        if (! empty($d['id'])) {
            abort_unless(DB::table('portal_catalog')->where('id', $d['id'])->exists(), 404);
            abort_unless(DB::table('portal_catalog')->where('id', $d['id'])->where('kind', $d['kind'])->exists(), 422, 'Kategori data tidak dapat diubah.');
            DB::table('portal_catalog')->where('id', $d['id'])->update($values);
        } else {
            $values['created_at'] = now();
            DB::table('portal_catalog')->insert($values);
        }

        return response()->json(['message' => 'Data pilihan tersimpan.']);
    }

    public function readNotification(Request $r, string $id): mixed
    {
        DB::table('portal_notifications')->where('id', $id)->where('user_id', $r->user()->id)->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
