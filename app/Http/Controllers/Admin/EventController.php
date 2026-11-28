<?php

namespace App\Http\Controllers\Admin;

use App\Enums\EventStatus;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\EvaluationService;
use App\Services\DemoTimeSimulator;
use App\Services\EventCompletionService;
use App\Services\InvoiceIssuer;
use App\Services\RundownService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

/**
 * Pemantauan acara oleh Admin (baca-saja). Draft milik klien tidak tampil.
 */
class EventController extends Controller
{
    public function index(Request $request): View
    {
        $status = EventStatus::tryFrom((string) $request->query('status'));
        $tab = $request->query('tab') === 'evaluasi' ? 'evaluasi' : 'semua';

        $events = Event::query()
            ->with('client')
            ->withCount('orderItems')
            ->where('status', '!=', EventStatus::Draft)
            ->when($tab === 'evaluasi', fn ($query) => $query->whereIn('status', [EventStatus::Selesai, EventStatus::Dievaluasi]))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->latest('event_date')
            ->paginate(15)
            ->withQueryString();

        // G2: hitungan per status dalam satu query untuk tab subnav.
        $counts = Event::query()
            ->where('status', '!=', EventStatus::Draft)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('admin.acara', [
            'events' => $events,
            'activeStatus' => $status,
            'activeTab' => $tab,
            'counts' => $counts,
            'totalSemua' => (int) $counts->sum(),
        ]);
    }

    public function show(Event $event, EventCompletionService $completion, RundownService $rundown, EvaluationService $evaluations, InvoiceIssuer $issuer, DemoTimeSimulator $demo): View
    {
        abort_if($event->status === EventStatus::Draft, 404);

        $evaluationSubjects = $evaluations->subjectsFor($event);

        return view('admin.acara-detail', [
            'event' => $event->load(['client', 'orderItems.subject', 'orderItems.provider', 'invoices']),
            // Kartu "Simulasi waktu" (khusus demo): hanya dihitung bila mode demo aktif.
            'demoTools' => $demoTools = (bool) config('demo.waktu_tools'),
            'demoInvoice' => $demoTools ? $demo->expirableInvoice($event) : null,
            'demoSla' => $demoTools ? $demo->pendingSlaCounts($event) : ['orders' => 0, 'payments' => 0],
            // Tombol "Terbitkan tagihan": hanya relevan saat acara berstatus diajukan.
            'issueBlocker' => $event->status === EventStatus::Diajukan ? $issuer->earlyIssueBlocker($event) : null,
            'invoiceWait' => $issuer->invoiceWaitState($event),
            'completionBlocker' => $event->status === EventStatus::Terkonfirmasi ? $completion->blocker($event) : null,
            // Penandaan selesai lebih awal: blocker tanpa syarat tanggal acara.
            'completionEarlyBlocker' => $event->status === EventStatus::Terkonfirmasi ? $completion->blocker($event, null, true) : null,
            // Tahap C3: tab rundown hanya lihat untuk Admin.
            'rundownItems' => $rundown->items($event),
            // Tahap C5: hasil evaluasi lengkap untuk Admin.
            'evaluation' => $event->evaluation()->with('items')->first(),
            'evaluationNames' => collect($evaluationSubjects)
                ->mapWithKeys(fn (array $subject): array => [$subject['type'].':'.($subject['id'] ?? 0) => $subject['name']])
                ->all(),
        ]);
    }

    /**
     * Terbitkan tagihan sekarang tanpa menunggu masa keberatan selesai.
     */
    public function issueInvoice(Request $request, Event $event, InvoiceIssuer $issuer): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [], ['reason' => 'Alasan']);

        try {
            $invoice = $issuer->issueEarly($event, $request->user(), trim($data['reason']));
        } catch (RuntimeException $e) {
            return redirect()->route('admin.acara.detail', $event)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.acara.detail', $event)
            ->with('success', "Tagihan {$invoice->invoice_number} diterbitkan dan klien sudah diberi tahu.");
    }

    /**
     * Tandai acara selesai dan buat pencairan hak pesanan.
     */
    public function complete(Request $request, Event $event, EventCompletionService $completion): RedirectResponse
    {
        try {
            $completion->complete($event, $request->user(), $request->ip());
        } catch (RuntimeException $e) {
            if ($e->getCode() === 409) {
                abort(409, $e->getMessage());
            }

            return redirect()->route('admin.acara.detail', $event)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.acara.detail', $event)->with('success', 'Acara ditandai selesai. Pencairan hak pesanan penyedia telah dibuat.');
    }

    /**
     * Demo: kedaluwarsakan tagihan belum dibayar sekarang (efek sama dengan invoices:expire).
     */
    public function simulateExpire(Request $request, Event $event, DemoTimeSimulator $demo): RedirectResponse
    {
        abort_unless(config('demo.waktu_tools'), 404);

        $invoice = $demo->expirableInvoice($event);

        if (! $invoice) {
            return redirect()->route('admin.acara.detail', $event)->with('error', 'Acara ini tidak memiliki tagihan berstatus belum dibayar.');
        }

        try {
            $demo->expireInvoiceNow($invoice, $request->user());
        } catch (RuntimeException $e) {
            return redirect()->route('admin.acara.detail', $event)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.acara.detail', $event)
            ->with('success', "Simulasi: tagihan {$invoice->invoice_number} kedaluwarsa. Acara dibatalkan dan slot dilepas.");
    }

    /**
     * Demo: majukan SLA lalu kirim pengingat "terlambat" ke Admin untuk acara ini.
     */
    public function simulateSla(Event $event, DemoTimeSimulator $demo): RedirectResponse
    {
        abort_unless(config('demo.waktu_tools'), 404);

        try {
            $sent = $demo->simulateSlaOverdue($event);
        } catch (RuntimeException $e) {
            return redirect()->route('admin.acara.detail', $event)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.acara.detail', $event)
            ->with('success', "Simulasi: pengingat SLA terlambat dikirim ({$sent['orders']} pesanan, {$sent['payments']} bukti transfer). Cek ikon notifikasi Admin.");
    }

    /**
     * Tandai acara selesai sekarang tanpa menunggu tanggal acara terlewati.
     */
    public function completeEarly(Request $request, Event $event, EventCompletionService $completion): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [], ['reason' => 'Alasan']);

        try {
            $completion->complete($event, $request->user(), $request->ip(), trim($data['reason']));
        } catch (RuntimeException $e) {
            if ($e->getCode() === 409) {
                abort(409, $e->getMessage());
            }

            return redirect()->route('admin.acara.detail', $event)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.acara.detail', $event)->with('success', 'Acara ditandai selesai lebih awal. Pencairan hak pesanan penyedia telah dibuat.');
    }
}
