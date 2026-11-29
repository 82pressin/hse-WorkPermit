<?php

namespace App\Services;

use App\Mail\PermitNotificationMail;
use App\Models\PermitRequest;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class PermitNotifier
{
    public function transitioned(PermitRequest $permit, string $to, ?string $note = null): void
    {
        $hse = fn () => $this->byRole(['foreman_hse', 'spv_hse']);

        [$subject, $message, $recipients] = match ($to) {
            'review_hse' => ['Permohonan perlu direview', 'Ada permohonan izin kerja yang menunggu review HSE.', $hse()],
            'perlu_revisi' => ['Permohonan dikembalikan', 'Permohonan Anda dikembalikan dan perlu direvisi.', $this->requesters($permit)],
            'menunggu_jsea' => ['Menunggu persetujuan JSEA', 'Permohonan menunggu tanda tangan JSEA Anda.', $this->byRole(PermitRequest::JSEA_APPROVER_ROLES)],
            'penyusunan_surat' => ['Surat izin siap disusun', 'JSEA sudah lengkap. Surat izin kerja siap disusun.', $hse()],
            'menunggu_gm' => ['Surat izin menunggu persetujuan GM', 'Surat izin kerja menunggu tanda tangan Anda.', $this->byRole(['gm'])],
            'diterbitkan' => ['Surat izin kerja diterbitkan', 'Surat izin kerja sudah terbit. Pemohon mohon konfirmasi penerimaan di sistem.', $this->requesters($permit)->merge($hse())],
            'ditolak' => ['Permohonan ditolak', 'Permohonan izin kerja ditolak.', $this->requesters($permit)->merge($hse())],
            default => [null, null, collect()],
        };

        if ($subject === null) {
            return;
        }

        $this->send($permit, $subject, $message, $recipients, $note);
    }

    /** Mengembalikan jumlah email yang berhasil terkirim. */
    public function reminder(PermitRequest $permit): int
    {
        $days = (int) now()->startOfDay()->diffInDays($permit->end_date->startOfDay(), false);

        $when = match (true) {
            $days > 0 => "tersisa {$days} hari",
            $days === 0 => 'berakhir hari ini',
            default => 'sudah lewat ' . abs($days) . ' hari',
        };

        return $this->send(
            $permit,
            'Pengingat masa berlaku izin kerja',
            "Masa berlaku izin kerja {$when} (berakhir {$permit->end_date->format('d M Y')}). Jika pekerjaan sudah selesai, mohon konfirmasi di sistem.",
            $this->requesters($permit),
        );
    }

    private function byRole(array $roles): Collection
    {
        return User::whereIn('role', $roles)->get();
    }

    private function requesters(PermitRequest $permit): Collection
    {
        return User::where('role', 'pemohon')->where('department', $permit->department)->get();
    }

    private function send(PermitRequest $permit, string $subject, string $message, Collection $users, ?string $note = null): int
    {
        $sent = 0;

        foreach ($users->unique('id') as $user) {
            try {
                Mail::to($user->email)->send(new PermitNotificationMail($permit, $subject, $message, $note));
                $sent++;
            } catch (Throwable $e) {
                Log::warning("Email permit #{$permit->id} ke {$user->email} gagal: {$e->getMessage()}");
            }
        }

        return $sent;
    }
}