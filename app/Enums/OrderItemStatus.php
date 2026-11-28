<?php

namespace App\Enums;

/**
 * Status item pesanan sesuai dokumen rancangan EMS:
 * menunggu_review -> disetujui -> terkonfirmasi -> selesai;
 * cabang: ditolak, dialihkan, dibatalkan.
 * Masa keberatan dihitung dari approved_at + objection_window_hours, bukan status.
 */
enum OrderItemStatus: string
{
    case Draft = 'draft';
    case MenungguReview = 'menunggu_review';
    case Disetujui = 'disetujui';
    case Terkonfirmasi = 'terkonfirmasi';
    case Selesai = 'selesai';
    case Ditolak = 'ditolak';
    case Dialihkan = 'dialihkan';
    case Dibatalkan = 'dibatalkan';

    /**
     * Label bahasa Indonesia untuk tampilan (bukan nilai mentah database).
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::MenungguReview => 'Menunggu review',
            self::Disetujui => 'Disetujui',
            self::Terkonfirmasi => 'Terkonfirmasi',
            self::Selesai => 'Selesai',
            self::Ditolak => 'Ditolak',
            self::Dialihkan => 'Dialihkan',
            self::Dibatalkan => 'Dibatalkan',
        };
    }

    /**
     * Kelas badge sesuai kamus status: hijau = berhasil/final, kuning = menunggu,
     * merah = ditolak, abu = tidak aktif.
     */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Disetujui, self::Terkonfirmasi, self::Selesai => 'b-ok',
            self::MenungguReview, self::Dialihkan => 'b-warn',
            self::Ditolak => 'b-bad',
            self::Draft, self::Dibatalkan => 'b-mute',
        };
    }
}
