<?php

namespace App\Services;

use App\Enums\EventStatus;
use App\Enums\InvoiceStatus;
use App\Enums\OrderItemStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Invoice;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\InvoiceExpiredNotification;
use App\Notifications\OrderSlaReminderNotification;
use App\Notifications\PaymentValidationSlaReminderNotification;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Simulasi percepatan waktu untuk demo (hanya dipakai bila config demo.waktu_tools aktif).
 *
 * - Kedaluwarsakan tagihan: efek sama dengan command invoices:expire (tagihan kedaluwarsa,
 *   acara dibatalkan, pesanan dibatalkan dan slot dilepas, klien dinotifikasi), tetapi
 *   untuk satu tagihan dan sekarang juga.
 * - Pengingat SLA: memajukan batas SLA pesanan/bukti transfer milik SATU acara ke masa
 *   lalu lalu mengirim notifikasi pengingat (terlambat) ke semua Admin.
 */
class DemoTimeSimulator
{
    /** Tagihan belum dibayar terbaru milik acara; null bila tidak ada. */
    public function expirableInvoice(Event $event): ?Invoice
    {
        return Invoice::query()
            ->where('event_id', $event->id)
            ->where('status', InvoiceStatus::BelumDibayar)
            ->latest('id')
            ->first();
    }

    /**
     * @throws RuntimeException kode 422 bila tagihan bukan berstatus belum dibayar.
     */
    public function expireInvoiceNow(Invoice $invoice, User $admin): Invoice
    {
        return DB::transaction(function () use ($invoice, $admin): Invoice {
            /** @var Invoice $locked */
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== InvoiceStatus::BelumDibayar) {
                throw new RuntimeException('Hanya tagihan berstatus belum dibayar yang dapat dikedaluwarsakan.', 422);
            }

            $now = now();

            $locked->forceFill([
                'status' => InvoiceStatus::Kedaluwarsa,
                'due_at' => $locked->due_at && $locked->due_at->lt($now) ? $locked->due_at : $now,
            ])->save();

            /** @var Event|null $event */
            $event = Event::query()->whereKey($locked->event_id)->lockForUpdate()->first();

            if ($event) {
                $event->update(['status' => EventStatus::Dibatalkan]);

                $event->orderItems()
                    ->whereIn('status', [
                        OrderItemStatus::Disetujui,
                        OrderItemStatus::MenungguReview,
                        OrderItemStatus::Draft,
                    ])
                    ->update([
                        'status' => OrderItemStatus::Dibatalkan,
                        'hold_key' => null,
                    ]);

                $event->client?->notify(new InvoiceExpiredNotification($locked));
            }

            AuditLog::create([
                'actor_id' => $admin->id,
                'action' => 'invoice_expired_early',
                'subject_type' => $locked->getMorphClass(),
                'subject_id' => $locked->id,
                'from_status' => InvoiceStatus::BelumDibayar->value,
                'to_status' => InvoiceStatus::Kedaluwarsa->value,
                'reason' => "Simulasi demo: tagihan {$locked->invoice_number} dikedaluwarsakan Admin sebelum batas bayar.",
                'ip' => request()?->ip(),
            ]);

            return $locked;
        });
    }

    /**
     * @return array{orders: int, payments: int} jumlah yang menunggu keputusan Admin pada acara ini.
     */
    public function pendingSlaCounts(Event $event): array
    {
        return [
            'orders' => $this->pendingOrders($event)->count(),
            'payments' => $this->pendingPayments($event)->count(),
        ];
    }

    /**
     * Majukan SLA ke masa lalu dan kirim pengingat "terlambat" ke semua Admin.
     *
     * @return array{orders: int, payments: int}
     *
     * @throws RuntimeException kode 422 bila tidak ada yang menunggu keputusan Admin.
     */
    public function simulateSlaOverdue(Event $event): array
    {
        $slaHours = (int) Setting::get('admin_review_sla_hours', 24);

        [$orders, $payments] = DB::transaction(function () use ($event, $slaHours): array {
            $orders = $this->pendingOrders($event)->with(['event', 'subject'])->get();
            foreach ($orders as $order) {
                $order->forceFill(['review_due_at' => now()->subMinute()])->save();
            }

            $payments = $this->pendingPayments($event)->with(['invoice', 'companyBankAccount'])->get();
            foreach ($payments as $payment) {
                $payment->forceFill(['created_at' => now()->subHours($slaHours + 1)])->save();
            }

            return [$orders, $payments];
        });

        if ($orders->isEmpty() && $payments->isEmpty()) {
            throw new RuntimeException('Tidak ada pesanan menunggu review atau bukti transfer menunggu validasi pada acara ini.', 422);
        }

        $admins = User::query()->where('role', Role::Admin->value)->get();

        foreach ($admins as $admin) {
            foreach ($orders as $order) {
                $admin->notify(new OrderSlaReminderNotification($order, true));
            }
            foreach ($payments as $payment) {
                $admin->notify(new PaymentValidationSlaReminderNotification($payment, true));
            }
        }

        return ['orders' => $orders->count(), 'payments' => $payments->count()];
    }

    private function pendingOrders(Event $event)
    {
        return OrderItem::query()
            ->where('event_id', $event->id)
            ->where('status', OrderItemStatus::MenungguReview);
    }

    private function pendingPayments(Event $event)
    {
        return Payment::query()
            ->where('status', PaymentStatus::MenungguValidasi)
            ->whereHas('invoice', fn ($q) => $q->where('event_id', $event->id));
    }
}
