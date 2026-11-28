<?php

namespace Tests\Feature\Admin;

use App\Enums\EventStatus;
use App\Enums\InvoiceStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderObjectionStatus;
use App\Models\AuditLog;
use App\Models\CatalogItem;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\OrderItem;
use App\Models\OrderObjection;
use App\Models\Setting;
use App\Models\User;
use App\Models\VendorProfile;
use App\Services\InvoiceIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Admin dapat menerbitkan tagihan sekarang tanpa menunggu masa keberatan selesai.
 * Pesanan menunggu review, keberatan terbuka, dan tagihan aktif tetap menghalangi.
 */
class EarlyInvoiceIssueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Setting::set('commission_percent', 10);
        Setting::set('objection_window_hours', 24);
        Setting::set('payment_deadline_hours', 48);

        $this->admin = User::factory()->admin()->create();
    }

    protected function event(EventStatus $status = EventStatus::Diajukan): Event
    {
        $client = User::factory()->klien()->create();

        return Event::factory()->create([
            'client_id' => $client->id,
            'status' => $status,
            'budget' => 50_000_000,
            'guest_count' => 30,
            'event_date' => now()->addDays(30)->format('Y-m-d'),
        ]);
    }

    protected function item(Event $event, OrderItemStatus $status, ?int $approvedHoursAgo = null): OrderItem
    {
        $vendor = VendorProfile::factory()->create();
        $catalog = CatalogItem::factory()->create([
            'vendor_profile_id' => $vendor->id,
            'catalog_price' => 1_000_000,
        ]);

        $approvedAt = $approvedHoursAgo === null ? null : now()->subHours($approvedHoursAgo);

        return OrderItem::factory()->create([
            'event_id' => $event->id,
            'provider_type' => 'vendor_profile',
            'provider_id' => $vendor->id,
            'subject_type' => 'catalog_item',
            'subject_id' => $catalog->id,
            'provider_price' => 1_000_000,
            'catalog_price_snapshot' => 1_000_000,
            'commission' => 100_000,
            'status' => $status,
            'approved_at' => $approvedAt,
            'objection_deadline' => $approvedAt?->copy()->addHours(24),
        ]);
    }

    public function test_admin_menerbitkan_tagihan_saat_masa_keberatan_masih_berjalan(): void
    {
        $event = $this->event();
        $item = $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);

        $this->assertNull(app(InvoiceIssuer::class)->issueForEvent($event), 'Terbit otomatis harus tetap menunggu.');

        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Semua penyedia sudah konfirmasi.'])
            ->assertRedirect(route('admin.acara.detail', $event))
            ->assertSessionHas('success');

        $invoice = Invoice::query()->where('event_id', $event->id)->sole();
        $this->assertSame(InvoiceStatus::BelumDibayar, $invoice->status);
        $this->assertSame(EventStatus::MenungguPembayaran, $event->fresh()->status);

        // Masa keberatan ditutup: batas dimajukan ke sekarang, bukan 23 jam lagi.
        $this->assertTrue($item->fresh()->objection_deadline->lte(now()));
    }

    public function test_penerbitan_lebih_awal_tercatat_di_audit_log_dengan_alasan(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Demo ke dosen penguji.']);

        $log = AuditLog::query()->where('action', 'invoice_issued_early')->sole();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertStringContainsString('Demo ke dosen penguji.', $log->reason);
    }

    public function test_alasan_wajib_diisi_dan_tagihan_tidak_terbit_tanpanya(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(EventStatus::Diajukan, $event->fresh()->status);
    }

    public function test_pesanan_menunggu_review_menghalangi(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);
        $this->item($event, OrderItemStatus::MenungguReview);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Percobaan terbit.'])
            ->assertSessionHas('error');

        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(EventStatus::Diajukan, $event->fresh()->status);
    }

    public function test_keberatan_terbuka_menghalangi_dan_masa_keberatan_tidak_ditutup(): void
    {
        $event = $this->event();
        $item = $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);
        $deadline = $item->objection_deadline;

        OrderObjection::factory()->create([
            'order_item_id' => $item->id,
            'status' => OrderObjectionStatus::Diajukan,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Percobaan terbit.'])
            ->assertSessionHas('error');

        $this->assertSame(0, Invoice::query()->count());
        $this->assertTrue($item->fresh()->objection_deadline->equalTo($deadline));
    }

    public function test_tidak_bisa_menerbitkan_dua_kali(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Terbit pertama.']);
        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Terbit kedua.'])
            ->assertSessionHas('error');

        $this->assertSame(1, Invoice::query()->where('event_id', $event->id)->count());
    }

    public function test_hanya_admin_yang_boleh(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);

        $this->actingAs($event->client)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Percobaan terbit.'])
            ->assertForbidden();

        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_tombol_tampil_di_detail_acara_diajukan_dan_hilang_setelah_terbit(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $event))
            ->assertOk()
            ->assertSee('Terbitkan tagihan sekarang')
            ->assertSee('Masa keberatan penyedia berlangsung sampai');

        $this->actingAs($this->admin)
            ->post(route('admin.acara.terbitkan-tagihan', $event), ['reason' => 'Terbit untuk demo.']);

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $event))
            ->assertOk()
            ->assertDontSee('Terbitkan tagihan sekarang');
    }

    public function test_detail_menampilkan_alasan_bila_belum_bisa_ditagih(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::MenungguReview);

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $event))
            ->assertOk()
            ->assertSee('Masih ada pesanan yang menunggu keputusan Admin')
            ->assertDontSee('Terbitkan tagihan sekarang');
    }
}
