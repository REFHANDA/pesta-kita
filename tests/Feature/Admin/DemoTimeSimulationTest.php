<?php

namespace Tests\Feature\Admin;

use App\Enums\EventStatus;
use App\Enums\InvoiceStatus;
use App\Enums\OrderItemStatus;
use App\Enums\PaymentStatus;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\InvoiceExpiredNotification;
use App\Notifications\OrderSlaReminderNotification;
use App\Notifications\PaymentValidationSlaReminderNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Simulasi waktu khusus demo: kedaluwarsakan tagihan dan kirim pengingat SLA sekarang.
 * Semua tindakan hanya tersedia saat config demo.waktu_tools aktif.
 */
class DemoTimeSimulationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['demo.waktu_tools' => true]);
        Setting::set('admin_review_sla_hours', 24);
        Setting::set('payment_deadline_hours', 48);

        $this->admin = User::factory()->admin()->create();
    }

    private function unpaidEvent(): array
    {
        $klien = User::factory()->klien()->create();
        $event = Event::factory()->create(['client_id' => $klien->id, 'status' => EventStatus::MenungguPembayaran]);
        $item = OrderItem::factory()->create([
            'event_id' => $event->id,
            'status' => OrderItemStatus::Disetujui,
            'hold_key' => 'venue:1:2026-12-01',
            'provider_price' => 5_000_000,
        ]);
        $invoice = Invoice::factory()->create([
            'event_id' => $event->id,
            'status' => InvoiceStatus::BelumDibayar,
            'due_at' => now()->addHours(40),
        ]);

        return compact('klien', 'event', 'item', 'invoice');
    }

    public function test_tagihan_dikedaluwarsakan_sekarang_dengan_efek_sama_seperti_command(): void
    {
        ['klien' => $klien, 'event' => $event, 'item' => $item, 'invoice' => $invoice] = $this->unpaidEvent();

        $this->actingAs($this->admin)
            ->post(route('admin.acara.simulasi.kedaluwarsa', $event))
            ->assertRedirect(route('admin.acara.detail', $event))
            ->assertSessionHas('success');

        $this->assertSame(InvoiceStatus::Kedaluwarsa, $invoice->fresh()->status);
        $this->assertTrue($invoice->fresh()->due_at->lte(now()));
        $this->assertSame(EventStatus::Dibatalkan, $event->fresh()->status);
        $this->assertSame(OrderItemStatus::Dibatalkan, $item->fresh()->status);
        $this->assertNull($item->fresh()->hold_key);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'invoice_expired_early',
            'subject_id' => $invoice->id,
            'actor_id' => $this->admin->id,
        ]);
        Notification::assertSentTo($klien, InvoiceExpiredNotification::class);
    }

    public function test_tagihan_yang_sudah_lunas_tidak_bisa_dikedaluwarsakan(): void
    {
        ['event' => $event, 'invoice' => $invoice] = $this->unpaidEvent();
        $invoice->update(['status' => InvoiceStatus::Lunas]);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.simulasi.kedaluwarsa', $event))
            ->assertSessionHas('error');

        $this->assertSame(InvoiceStatus::Lunas, $invoice->fresh()->status);
        $this->assertSame(EventStatus::MenungguPembayaran, $event->fresh()->status);
    }

    public function test_pengingat_sla_pesanan_hanya_untuk_acara_ini_dan_ditandai_terlambat(): void
    {
        $other = $this->admin;
        $klien = User::factory()->klien()->create();
        $event = Event::factory()->create(['client_id' => $klien->id, 'status' => EventStatus::Diajukan]);
        $pending = OrderItem::factory()->create([
            'event_id' => $event->id,
            'status' => OrderItemStatus::MenungguReview,
            'review_due_at' => now()->addHours(20),
        ]);

        $otherEvent = Event::factory()->create(['client_id' => $klien->id, 'status' => EventStatus::Diajukan]);
        $otherPending = OrderItem::factory()->create([
            'event_id' => $otherEvent->id,
            'status' => OrderItemStatus::MenungguReview,
            'review_due_at' => now()->addHours(20),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.simulasi.sla', $event))
            ->assertSessionHas('success');

        $this->assertTrue($pending->fresh()->review_due_at->lt(now()));
        $this->assertTrue($otherPending->fresh()->review_due_at->gt(now()), 'Acara lain tidak boleh tersentuh.');

        Notification::assertSentToTimes($other, OrderSlaReminderNotification::class, 1);
        Notification::assertSentTo($other, OrderSlaReminderNotification::class, fn ($n): bool => $n->orderItem->id === $pending->id && $n->isOverdue === true);
    }

    public function test_pengingat_sla_validasi_pembayaran_ditandai_terlambat(): void
    {
        ['event' => $event, 'invoice' => $invoice] = $this->unpaidEvent();
        $invoice->update(['status' => InvoiceStatus::MenungguValidasi]);
        $payment = Payment::factory()->create([
            'invoice_id' => $invoice->id,
            'status' => PaymentStatus::MenungguValidasi,
            'created_at' => now()->subHour(),
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.acara.simulasi.sla', $event))
            ->assertSessionHas('success');

        $this->assertTrue($payment->fresh()->created_at->lte(now()->subHours(24)));
        Notification::assertSentTo($this->admin, PaymentValidationSlaReminderNotification::class, fn ($n): bool => $n->payment->id === $payment->id && $n->isOverdue === true);
    }

    public function test_pengingat_sla_ditolak_bila_tidak_ada_yang_menunggu(): void
    {
        ['event' => $event] = $this->unpaidEvent();

        $this->actingAs($this->admin)
            ->post(route('admin.acara.simulasi.sla', $event))
            ->assertSessionHas('error');

        Notification::assertNothingSent();
    }

    public function test_mode_demo_nonaktif_menutup_kartu_dan_kedua_aksi(): void
    {
        config(['demo.waktu_tools' => false]);
        ['event' => $event, 'invoice' => $invoice] = $this->unpaidEvent();

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $event))
            ->assertOk()
            ->assertDontSee('Simulasi waktu');

        $this->actingAs($this->admin)->post(route('admin.acara.simulasi.kedaluwarsa', $event))->assertNotFound();
        $this->actingAs($this->admin)->post(route('admin.acara.simulasi.sla', $event))->assertNotFound();

        $this->assertSame(InvoiceStatus::BelumDibayar, $invoice->fresh()->status);
    }

    public function test_bukan_admin_403(): void
    {
        ['klien' => $klien, 'event' => $event, 'invoice' => $invoice] = $this->unpaidEvent();

        $this->actingAs($klien)->post(route('admin.acara.simulasi.kedaluwarsa', $event))->assertForbidden();
        $this->actingAs($klien)->post(route('admin.acara.simulasi.sla', $event))->assertForbidden();

        $this->assertSame(InvoiceStatus::BelumDibayar, $invoice->fresh()->status);
    }

    public function test_kartu_tampil_dengan_tombol_sesuai_kondisi_acara(): void
    {
        ['event' => $event, 'invoice' => $invoice] = $this->unpaidEvent();

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $event))
            ->assertOk()
            ->assertSee('Simulasi waktu (khusus demo)')
            ->assertSee('Kedaluwarsakan tagihan sekarang')
            ->assertDontSee('Kirim pengingat SLA sekarang');

        $invoice->update(['status' => InvoiceStatus::MenungguValidasi]);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'status' => PaymentStatus::MenungguValidasi]);

        $this->actingAs($this->admin)->get(route('admin.acara.detail', $event))
            ->assertOk()
            ->assertDontSee('Kedaluwarsakan tagihan sekarang')
            ->assertSee('Kirim pengingat SLA sekarang');
    }
}
