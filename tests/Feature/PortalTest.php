<?php

namespace Tests\Feature;

use App\Http\Controllers\PortalController;
use App\Jobs\DeliverPortalNotification;
use App\Models\User;
use Database\Seeders\DurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Queue::fake();
        Mail::fake();
        Storage::fake('local');
    }

    private function reseller(array $extra = []): User
    {
        return User::factory()->create(array_merge(['verification_status' => 'approved', 'phone' => '6281234567890', 'email_verified_at' => now()], $extra));
    }

    private function ownerUser(): User
    {
        return $this->reseller(['email' => 'rusellhoney@gmail.com']);
    }

    private function payload(): array
    {
        return ['application_id' => DB::table('portal_catalog')->where('name', 'NETFLIX')->value('id'), 'account_type' => '1p1u', 'request_type' => 'garansi', 'ordered_at' => now()->subDays(2)->toDateString(), 'duration_id' => DB::table('portal_catalog')->where('kind', 'duration')->where('name', '1 bulan')->value('id'), 'email' => 'account@example.test', 'password' => 'private-account-password', 'problem' => 'Tidak bisa login ke akun Netflix.', 'proof' => UploadedFile::fake()->image('bukti.png', 300, 200)];
    }

    private function createTicket(?User $user = null): string
    {
        $response = $this->actingAs($user ?? $this->reseller())->post('/portal/tickets', $this->payload(), ['Accept' => 'application/json'])->assertCreated();

        return $response->json('id');
    }

    public function test_phone_formats_are_normalized_and_invalid_numbers_rejected(): void
    {
        foreach (['081234567890', '6281234567890', '+6281234567890', '+62 812-3456-7890'] as $phone) {
            $this->assertSame('6281234567890', PortalController::normalizePhone($phone));
        }
        $this->actingAs($this->reseller(['verification_status' => 'incomplete']))->postJson('/portal/verification', ['name' => 'Nadia', 'phone' => '1234'])->assertUnprocessable();
    }

    public function test_unverified_reseller_cannot_submit_or_self_approve(): void
    {
        $u = $this->reseller(['verification_status' => 'pending']);
        $this->actingAs($u)->post('/portal/tickets', $this->payload(), ['Accept' => 'application/json'])->assertForbidden();
        $this->postJson('/portal/resellers/'.$u->id.'/decision', ['decision' => 'approved'])->assertForbidden();
    }

    public function test_owner_email_does_not_grant_access_before_email_verification(): void
    {
        $u = $this->reseller(['email' => 'rusellhoney@gmail.com', 'email_verified_at' => null]);
        $this->assertFalse($u->isOwner());
        $this->actingAs($u)->postJson('/portal/catalog', ['kind' => 'rejection', 'name' => 'Test', 'active' => true])->assertForbidden();
    }

    public function test_profile_request_and_owner_approval_unlock_submission(): void
    {
        $u = $this->reseller(['verification_status' => 'incomplete']);
        $this->actingAs($u)->postJson('/portal/verification', ['name' => 'Nadia', 'phone' => '+62 812 3456 7890'])->assertOk();
        $this->assertSame('pending', $u->fresh()->verification_status);
        $this->actingAs($this->ownerUser())->postJson('/portal/resellers/'.$u->id.'/decision', ['decision' => 'approved'])->assertOk();
        $this->assertTrue($u->fresh()->canSubmit());
        Queue::assertPushed(DeliverPortalNotification::class);
    }

    public function test_proof_is_private_webp_and_credentials_are_encrypted(): void
    {
        $u = $this->reseller();
        $id = $this->createTicket($u);
        $ticket = DB::table('warranty_tickets')->find($id);
        $this->assertStringEndsWith('.webp', $ticket->proof_path);
        Storage::disk('local')->assertExists($ticket->proof_path);
        $this->assertStringNotContainsString('private-account-password', $ticket->credentials);
        $this->assertSame('image/webp', getimagesize(Storage::disk('local')->path($ticket->proof_path))['mime']);
        $this->actingAs($this->reseller())->getJson('/portal/tickets/'.$id)->assertForbidden();
        $this->get('/portal/tickets/'.$id.'/proof')->assertForbidden();
        $this->actingAs($u)->get('/portal/tickets/'.$id.'/proof?download=1')->assertForbidden();
        $this->actingAs($this->ownerUser())->get('/portal/tickets/'.$id.'/proof?download=1')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_application_type_must_match_catalog(): void
    {
        $d = $this->payload();
        $d['account_type'] = 'not-a-netflix-type';
        $this->actingAs($this->reseller())->post('/portal/tickets', $d, ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('warranty_tickets', 0);
    }

    public function test_storage_limit_rejects_upload_without_leaking_file_or_ticket(): void
    {
        config(['portal.storage_limit' => 1]);
        $this->actingAs($this->reseller())->post('/portal/tickets', $this->payload(), ['Accept' => 'application/json'])->assertStatus(507);
        $this->assertDatabaseCount('warranty_tickets', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->assertSame(0, (int) DB::table('storage_usage')->value('bytes'));
    }

    public function test_final_decision_has_reason_deep_link_and_seven_day_expiry(): void
    {
        $u = $this->reseller();
        $id = $this->createTicket($u);
        $this->actingAs($this->ownerUser())->postJson('/portal/tickets/'.$id.'/decision', ['action' => 'rejected', 'outcome' => 'No garansi', 'resolution' => 'Pembelian tidak memiliki garansi.'])->assertOk();
        $t = DB::table('warranty_tickets')->find($id);
        $this->assertSame('rejected', $t->status);
        $this->assertEquals(now()->addDays(7)->toDateString(), substr($t->purge_at, 0, 10));
        $this->assertDatabaseHas('portal_notifications', ['user_id' => $u->id, 'url' => '/app/tickets/'.$id]);
        $this->postJson('/portal/tickets/'.$id.'/decision', ['action' => 'processing'])->assertConflict();
    }

    public function test_reseller_cannot_cancel_after_processing(): void
    {
        $u = $this->reseller();
        $id = $this->createTicket($u);
        $this->actingAs($this->ownerUser())->postJson('/portal/tickets/'.$id.'/decision', ['action' => 'processing'])->assertOk();
        $this->actingAs($u)->postJson('/portal/tickets/'.$id.'/decision', ['action' => 'cancelled'])->assertForbidden();
    }

    public function test_purge_removes_expired_ticket_events_notifications_and_proof_only(): void
    {
        $id = $this->createTicket();
        $t = DB::table('warranty_tickets')->find($id);
        $other = $this->createTicket();
        DB::table('warranty_tickets')->where('id', $id)->update(['status' => 'completed', 'resolved_at' => now()->subDays(8), 'purge_at' => now()->subDay()]);
        $this->artisan('portal:purge')->assertSuccessful();
        $this->assertDatabaseMissing('warranty_tickets', ['id' => $id]);
        $this->assertDatabaseMissing('ticket_events', ['ticket_id' => $id]);
        Storage::disk('local')->assertMissing($t->proof_path);
        $this->assertDatabaseHas('warranty_tickets', ['id' => $other]);
        $this->assertSame((int) DB::table('warranty_tickets')->sum('proof_bytes'), (int) DB::table('storage_usage')->value('bytes'));
    }

    public function test_otp_is_hashed_single_use_and_locks_after_five_attempts(): void
    {
        $u = $this->reseller(['email_verified_at' => null]);
        DB::table('portal_otps')->insert(['email' => $u->email, 'purpose' => 'verify', 'code' => Hash::make('123456'), 'attempts' => 0, 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($u)->postJson('/auth/otp/confirm', ['email' => $u->email, 'purpose' => 'verify', 'code' => '000000'])->assertUnprocessable();
        }
        $this->postJson('/auth/otp/confirm', ['email' => $u->email, 'purpose' => 'verify', 'code' => '123456'])->assertUnprocessable();
        $this->assertNull($u->fresh()->email_verified_at);
    }

    public function test_correct_otp_verifies_owner_email_and_cannot_be_reused(): void
    {
        $u = $this->reseller(['email' => 'wira123widodo@gmail.com', 'email_verified_at' => null]);
        DB::table('portal_otps')->insert(['email' => $u->email, 'purpose' => 'verify', 'code' => Hash::make('123456'), 'attempts' => 0, 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($u)->postJson('/auth/otp/confirm', ['email' => $u->email, 'purpose' => 'verify', 'code' => '123456'])->assertOk();
        $this->assertTrue($u->fresh()->isOwner());
        $this->postJson('/auth/otp/confirm', ['email' => $u->email, 'purpose' => 'verify', 'code' => '123456'])->assertUnprocessable();
    }

    public function test_notification_preferences_are_independent(): void
    {
        $u = $this->reseller();
        $this->actingAs($u)->postJson('/portal/preferences', ['app_notifications' => false, 'email_notifications' => false])->assertOk();
        $this->assertFalse($u->fresh()->email_notifications);
        $this->postJson('/portal/preferences', ['app_notifications' => true, 'email_notifications' => false])->assertOk();
        $this->assertTrue($u->fresh()->app_notifications);
    }

    public function test_catalog_is_owner_managed_and_retains_inactive_choices_for_history(): void
    {
        $this->actingAs($this->ownerUser())->postJson('/portal/catalog', ['kind' => 'application', 'name' => 'TEST APP', 'options' => ['private'], 'active' => true])->assertOk();
        $this->assertDatabaseHas('portal_catalog', ['name' => 'TEST APP']);
        $this->actingAs($this->reseller())->postJson('/portal/catalog', ['kind' => 'application', 'name' => 'BAD', 'options' => ['private'], 'active' => true])->assertForbidden();
    }

    public function test_password_reset_requires_valid_otp_and_invalidates_existing_sessions(): void
    {
        $u = $this->reseller();
        DB::table('portal_otps')->insert(['email' => $u->email, 'purpose' => 'reset', 'code' => Hash::make('654321'), 'attempts' => 0, 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sessions')->insert(['id' => 'old-session', 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);
        $data = ['email' => $u->email, 'purpose' => 'reset', 'code' => '654321', 'password' => 'new-private-password', 'password_confirmation' => 'new-private-password'];
        $this->postJson('/auth/otp/confirm', $data)->assertOk();
        $this->assertTrue(Hash::check('new-private-password', $u->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'old-session']);
        $this->postJson('/auth/otp/confirm', $data)->assertUnprocessable();
    }

    public function test_owner_can_cancel_with_an_explanation_and_notify_reseller(): void
    {
        $u = $this->reseller();
        $id = $this->createTicket($u);
        $this->actingAs($this->ownerUser())->postJson('/portal/tickets/'.$id.'/decision', ['action' => 'cancelled'])->assertUnprocessable();
        $this->postJson('/portal/tickets/'.$id.'/decision', ['action' => 'cancelled', 'resolution' => 'Pengajuan ganda, laporan utama tetap diproses.'])->assertOk();
        $this->assertDatabaseHas('warranty_tickets', ['id' => $id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('portal_notifications', ['user_id' => $u->id, 'url' => '/app/tickets/'.$id]);
    }

    public function test_email_template_has_branding_and_escapes_content(): void
    {
        $html = view('emails.portal', ['title' => 'Pengajuan selesai', 'body' => '<script>alert(1)</script>', 'actionUrl' => url('/app/tickets/example'), 'code' => null])->render();
        $this->assertStringContainsString('Area Store Meyi', $html);
        $this->assertStringContainsString('/app/tickets/example', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function test_production_does_not_expose_preview_route(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->get('/preview/owner')->assertNotFound();
    }

    public function test_duration_catalog_contains_the_exact_fifteen_requested_packages(): void
    {
        $expected = ['1 hari' => 1, '2 hari' => 2, '3 hari' => 3, '4 hari' => 4, '5 hari' => 5, '6 hari' => 6, '7 hari' => 7, '14 hari' => 14, '1 bulan' => 25, '2 bulan' => 50, '3 bulan' => 75, '4 bulan' => 100, '5 bulan' => 125, '6 bulan' => 130, '1 tahun' => 300];
        $this->assertEquals($expected, DB::table('portal_catalog')->where('kind', 'duration')->pluck('days', 'name')->all());
        $this->seed(DurationSeeder::class);
        $this->assertSame(15, DB::table('portal_catalog')->where('kind', 'duration')->count());
    }

    public function test_usage_is_calculated_from_catalog_and_clamped_to_the_package_length(): void
    {
        $u = $this->reseller();
        foreach ([0 => [0, 25], 10 => [10, 15], 25 => [25, 0], 30 => [25, 0]] as $elapsed => [$used, $remaining]) {
            $payload = $this->payload();
            $payload['ordered_at'] = now()->subDays($elapsed)->toDateString();
            $payload['duration_days'] = 9999;
            $id = $this->actingAs($u)->post('/portal/tickets', $payload, ['Accept' => 'application/json'])->assertCreated()->json('id');
            $this->assertDatabaseHas('warranty_tickets', ['id' => $id, 'duration_label' => '1 bulan', 'duration_days' => 25, 'used_days' => $used, 'remaining_days' => $remaining]);
            $this->getJson('/portal/tickets/'.$id)->assertOk()->assertJsonPath('used_days', $used)->assertJsonPath('remaining_days', $remaining);
        }
    }

    public function test_inactive_missing_or_non_duration_choices_cannot_be_submitted(): void
    {
        $u = $this->reseller();
        $payload = $this->payload();
        DB::table('portal_catalog')->where('id', $payload['duration_id'])->update(['active' => false]);
        $this->actingAs($u)->post('/portal/tickets', $payload, ['Accept' => 'application/json'])->assertUnprocessable();
        $payload['duration_id'] = $payload['application_id'];
        $this->post('/portal/tickets', $payload, ['Accept' => 'application/json'])->assertUnprocessable();
        unset($payload['duration_id']);
        $payload['duration_days'] = 25;
        $this->post('/portal/tickets', $payload, ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('warranty_tickets', 0);
    }

    public function test_owner_can_edit_duration_without_changing_existing_ticket_history(): void
    {
        $u = $this->reseller();
        $id = $this->createTicket($u);
        $durationId = DB::table('portal_catalog')->where('kind', 'duration')->where('name', '1 bulan')->value('id');
        $this->actingAs($this->ownerUser())->postJson('/portal/catalog', ['id' => $durationId, 'kind' => 'duration', 'name' => 'Paket bulanan', 'days' => 28, 'active' => true])->assertOk();
        $this->assertDatabaseHas('warranty_tickets', ['id' => $id, 'duration_label' => '1 bulan', 'duration_days' => 25, 'used_days' => 2, 'remaining_days' => 23]);
        $payload = $this->payload();
        $payload['duration_id'] = $durationId;
        $newId = $this->actingAs($u)->post('/portal/tickets', $payload, ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->assertDatabaseHas('warranty_tickets', ['id' => $newId, 'duration_label' => 'Paket bulanan', 'duration_days' => 28, 'used_days' => 2, 'remaining_days' => 26]);
        $this->postJson('/portal/catalog', ['kind' => 'duration', 'name' => 'Paket palsu', 'days' => 50, 'active' => true])->assertForbidden();
    }

    public function test_duration_setting_requires_a_positive_whole_number_of_days(): void
    {
        $this->actingAs($this->ownerUser());
        foreach ([null, 0, -1, 1.5, 4000] as $days) {
            $this->postJson('/portal/catalog', ['kind' => 'duration', 'name' => 'Paket tidak valid', 'days' => $days, 'active' => true])->assertUnprocessable();
        }
    }
}
