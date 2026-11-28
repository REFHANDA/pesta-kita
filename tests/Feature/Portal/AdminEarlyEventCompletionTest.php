<?php

namespace Tests\Feature\Portal;

use App\Enums\CancellationStatus;
use App\Enums\DisbursementStatus;
use App\Enums\DisbursementType;
use App\Enums\EventStatus;
use App\Enums\OrderItemStatus;
use App\Models\AuditLog;
use App\Models\Cancellation;
use App\Models\Disbursement;
use App\Models\User;
use App\Notifications\EventCompletedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsPaidEvents;
use Tests\TestCase;

/**
 * Admin dapat menandai acara selesai sebelum tanggal acara terlewati (mis. untuk demo).
 * Syarat lain (status terkonfirmasi, tanpa pembatalan aktif) tetap berlaku.
 */
class AdminEarlyEventCompletionTest extends TestCase
{
    use BuildsPaidEvents;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(now()->parse('2026-12-16 09:00:00'));
        $this->admin = User::factory()->admin()->create();
    }

    public function test_acara_hari_ini_ditandai_selesai_lebih_awal_dan_pencairan_dibuat(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-16');

        // Jalur biasa tetap menolak.
        $this->actingAs($this->admin)->post(route('admin.acara.selesai', $ctx['event']))->assertSessionHas('error');
        $this->assertSame(EventStatus::Terkonfirmasi, $ctx['event']->fresh()->status);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Demo ke dosen penguji.'])
            ->assertSessionHas('success');

        $this->assertSame(EventStatus::Selesai, $ctx['event']->fresh()->status);
        $this->assertSame(OrderItemStatus::Selesai, $ctx['venueItem']->fresh()->status);
        $this->assertSame(OrderItemStatus::Selesai, $ctx['cateringItem']->fresh()->status);
        $this->assertSame(2, Disbursement::where('type', DisbursementType::HakPesanan)->where('status', DisbursementStatus::BelumCair)->count());
        $this->assertSame(30_000_000, (int) Disbursement::sum('amount'));
        Notification::assertSentTo($ctx['client'], EventCompletedNotification::class);
    }

    public function test_acara_di_masa_depan_juga_bisa_dan_tercatat_di_audit_log_dengan_alasan(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-30');

        $this->actingAs($this->admin)
            ->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Simulasi alur untuk presentasi.'])
            ->assertSessionHas('success');

        $log = AuditLog::query()->where('action', 'event_completed_early')->sole();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertStringContainsString('Simulasi alur untuk presentasi.', $log->reason);
        $this->assertSame(0, AuditLog::where('action', 'event_completed')->count());
    }

    public function test_alasan_wajib_diisi(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-16');

        $this->actingAs($this->admin)
            ->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(EventStatus::Terkonfirmasi, $ctx['event']->fresh()->status);
        $this->assertSame(0, Disbursement::count());
    }

    public function test_pembatalan_aktif_tetap_menghalangi(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-16');
        Cancellation::factory()->create(['event_id' => $ctx['event']->id, 'invoice_id' => $ctx['invoice']->id, 'status' => CancellationStatus::RefundDiproses]);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Percobaan selesai.'])
            ->assertSessionHas('error', fn (string $m): bool => str_contains($m, 'pembatalan'));

        $this->assertSame(EventStatus::Terkonfirmasi, $ctx['event']->fresh()->status);
        $this->assertSame(0, Disbursement::count());
    }

    public function test_status_selain_terkonfirmasi_ditolak(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-16');
        $ctx['event']->update(['status' => EventStatus::MenungguPembayaran]);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Percobaan selesai.'])
            ->assertSessionHas('error', 'Hanya acara terkonfirmasi yang dapat ditandai selesai.');

        $this->assertSame(0, Disbursement::count());
    }

    public function test_dua_kali_klik_tidak_menggandakan_pencairan(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-16');

        $this->actingAs($this->admin)->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Klik pertama.'])->assertSessionHas('success');
        $this->actingAs($this->admin)->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Klik kedua.'])->assertStatus(409);

        $this->assertSame(2, Disbursement::count());
        $this->assertSame(1, AuditLog::where('action', 'event_completed_early')->count());
    }

    public function test_bukan_admin_403(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-16');

        $this->actingAs($ctx['client'])->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Percobaan selesai.'])->assertForbidden();
        $this->actingAs($ctx['venueItem']->provider->user)->post(route('admin.acara.selesai-lebih-awal', $ctx['event']), ['reason' => 'Percobaan selesai.'])->assertForbidden();

        $this->assertSame(EventStatus::Terkonfirmasi, $ctx['event']->fresh()->status);
    }

    public function test_tombol_tampil_saat_tanggal_belum_lewat_dan_tidak_tampil_bila_ada_pembatalan_aktif(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-16');

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $ctx['event']))
            ->assertOk()
            ->assertSee('setelah tanggal acara')
            ->assertSee('Tandai selesai sekarang');

        Cancellation::factory()->create(['event_id' => $ctx['event']->id, 'invoice_id' => $ctx['invoice']->id, 'status' => CancellationStatus::RefundDiproses]);

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $ctx['event']))
            ->assertOk()
            ->assertDontSee('Tandai selesai sekarang');
    }

    public function test_acara_yang_tanggalnya_sudah_lewat_memakai_tombol_biasa_tanpa_form_lebih_awal(): void
    {
        $ctx = $this->paidReferenceEvent('2026-12-15');

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $ctx['event']))
            ->assertOk()
            ->assertDontSee('Tandai selesai sekarang');
    }
}
