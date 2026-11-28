<?php

namespace Tests\Feature\Klien;

use App\Enums\EventStatus;
use App\Enums\InvoiceStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderObjectionStatus;
use App\Models\CatalogItem;
use App\Models\Event;
use App\Models\OrderItem;
use App\Models\OrderObjection;
use App\Models\Setting;
use App\Models\User;
use App\Models\VendorProfile;
use App\Notifications\OrderItemReviewedNotification;
use App\Services\InvoiceIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Klien harus paham mengapa acara berstatus "Diajukan" belum berpindah ke
 * "Menunggu pembayaran" walaupun semua pesanan sudah disetujui: tagihan baru
 * terbit setelah masa keberatan penyedia selesai dan tidak ada keberatan terbuka.
 */
class EventInvoiceWaitNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('commission_percent', 10);
        Setting::set('objection_window_hours', 24);
        Setting::set('payment_deadline_hours', 48);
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

    public function test_masa_keberatan_berjalan_klien_diberi_tahu_dan_tagihan_belum_terbit(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 1);

        $state = app(InvoiceIssuer::class)->invoiceWaitState($event);

        $this->assertSame('masa_keberatan', $state['state']);
        $this->assertNotNull($state['until']);
        $this->assertSame(24, $state['window_hours']);
        $this->assertFalse(app(InvoiceIssuer::class)->canIssueForEvent($event));
        $this->assertNull(app(InvoiceIssuer::class)->issueForEvent($event));

        $this->actingAs($event->client)->get(route('klien.acara.detail', $event))
            ->assertOk()
            ->assertSee('Pesanan disetujui, menunggu masa keberatan penyedia')
            ->assertSee('Tagihan terbit paling cepat setelah')
            ->assertSee('Dalam masa keberatan')
            ->assertSee('Disetujui')
            ->assertSee('masa keberatan 24 jam', false)
            ->assertSee('bayar 100% dalam 48 jam');
    }

    public function test_pesanan_menunggu_review_menjelaskan_admin_masih_meninjau(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 30);
        $this->item($event, OrderItemStatus::MenungguReview);

        $state = app(InvoiceIssuer::class)->invoiceWaitState($event);

        $this->assertSame('menunggu_review', $state['state']);
        $this->assertSame(1, $state['review_count']);
        $this->assertFalse(app(InvoiceIssuer::class)->canIssueForEvent($event));

        $this->actingAs($event->client)->get(route('klien.acara.detail', $event))
            ->assertOk()
            ->assertSee('Pesanan Anda sedang ditinjau Admin')
            ->assertSee('1 pesanan masih menunggu keputusan Admin');
    }

    public function test_setelah_masa_keberatan_selesai_tagihan_siap_terbit_lalu_status_pindah(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 30);

        $issuer = app(InvoiceIssuer::class);
        $state = $issuer->invoiceWaitState($event);

        $this->assertSame('siap_terbit', $state['state']);
        $this->assertTrue($issuer->canIssueForEvent($event));

        $this->actingAs($event->client)->get(route('klien.acara.detail', $event))
            ->assertOk()
            ->assertSee('Tagihan sedang disiapkan')
            ->assertSee('Masa keberatan selesai');

        $invoice = $issuer->issueForEvent($event);

        $this->assertNotNull($invoice);
        $this->assertSame(InvoiceStatus::BelumDibayar, $invoice->status);
        $this->assertSame(EventStatus::MenungguPembayaran, $event->fresh()->status);
        $this->assertNull($issuer->invoiceWaitState($event->fresh()));

        $this->actingAs($event->client)->get(route('klien.acara.detail', $event))
            ->assertOk()
            ->assertDontSee('Tagihan sedang disiapkan')
            ->assertSee('Tagihan resmi telah diterbitkan');
    }

    public function test_keberatan_terbuka_menahan_tagihan_tanpa_membocorkan_detail_ke_klien(): void
    {
        $event = $this->event();
        $item = $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 30);
        OrderObjection::factory()->create([
            'order_item_id' => $item->id,
            'status' => OrderObjectionStatus::Diajukan,
            'reason' => 'Rahasia alasan keberatan penyedia',
        ]);

        $issuer = app(InvoiceIssuer::class);
        $state = $issuer->invoiceWaitState($event);

        $this->assertSame('ditinjau_ulang', $state['state']);
        $this->assertSame(1, $state['objection_count']);
        $this->assertFalse($issuer->canIssueForEvent($event));

        $this->actingAs($event->client)->get(route('klien.acara.detail', $event))
            ->assertOk()
            ->assertSee('Admin sedang meninjau ulang sebagian pesanan')
            ->assertDontSee('Rahasia alasan keberatan penyedia');
    }

    public function test_semua_pesanan_ditolak_menjelaskan_belum_ada_yang_ditagih(): void
    {
        $event = $this->event();
        $this->item($event, OrderItemStatus::Ditolak);

        $state = app(InvoiceIssuer::class)->invoiceWaitState($event);

        $this->assertSame('tidak_ada_disetujui', $state['state']);
        $this->assertFalse(app(InvoiceIssuer::class)->canIssueForEvent($event));

        $this->actingAs($event->client)->get(route('klien.acara.detail', $event))
            ->assertOk()
            ->assertSee('Belum ada pesanan yang disetujui');
    }

    public function test_penjelasan_hanya_untuk_status_diajukan(): void
    {
        foreach ([EventStatus::Draft, EventStatus::MenungguPembayaran, EventStatus::Terkonfirmasi] as $status) {
            $event = $this->event($status);
            $this->assertNull(app(InvoiceIssuer::class)->invoiceWaitState($event), $status->value);
        }
    }

    public function test_notifikasi_persetujuan_menjelaskan_masa_keberatan_hanya_ke_klien(): void
    {
        $event = $this->event();
        $item = $this->item($event, OrderItemStatus::Disetujui, approvedHoursAgo: 0);
        $vendorUser = User::factory()->vendor()->create();

        $forClient = (new OrderItemReviewedNotification($item, 'approved'))->toArray($event->client);
        $forVendor = (new OrderItemReviewedNotification($item, 'approved'))->toArray($vendorUser);

        $this->assertStringContainsString('masa keberatan penyedia (24 jam)', $forClient['message']);
        $this->assertStringNotContainsString('masa keberatan penyedia', $forVendor['message']);
        $this->assertStringContainsString('telah disetujui oleh Admin.', $forVendor['message']);
    }

    public function test_label_dan_warna_status_pesanan_sesuai_kamus(): void
    {
        $this->assertSame('Disetujui', OrderItemStatus::Disetujui->label());
        $this->assertSame('b-ok', OrderItemStatus::Disetujui->badgeClass());
        $this->assertSame('b-warn', OrderItemStatus::MenungguReview->badgeClass());
        $this->assertSame('b-bad', OrderItemStatus::Ditolak->badgeClass());

        foreach (OrderItemStatus::cases() as $case) {
            $this->assertNotSame('', $case->label());
            $this->assertContains($case->badgeClass(), ['b-ok', 'b-warn', 'b-bad', 'b-mute']);
        }
    }
}
