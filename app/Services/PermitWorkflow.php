<?php

namespace App\Services;

use App\Models\PermitHistory;
use App\Models\PermitRequest;
use App\Models\User;
use App\Models\Approval;
use DomainException;
use Illuminate\Support\Facades\DB;

class PermitWorkflow
{
    private const HSE_ROLES = ['foreman_hse', 'spv_hse'];

    public function logSubmitted(PermitRequest $permit, User $user): void
    {
        $this->log($permit, $user, null, 'review_hse');
    }

    public function approveReview(PermitRequest $permit, User $user): void
    {
        $this->requireRole($user, self::HSE_ROLES);
        $this->requireStatus($permit, 'review_hse');

        if (! $permit->documents()->where('type', 'jsea')->exists()) {
            throw new DomainException('Dokumen JSEA belum diunggah, permohonan belum bisa diloloskan.');
        }

        $this->transition($permit, $user, 'menunggu_jsea');
    }

    public function returnForRevision(PermitRequest $permit, User $user, string $note): void
    {
        $this->requireRole($user, self::HSE_ROLES);
        $this->requireStatus($permit, 'review_hse');

        if (trim($note) === '') {
            throw new DomainException('Catatan revisi wajib diisi.');
        }

        $this->transition($permit, $user, 'perlu_revisi', $note);
    }

    public function resubmit(PermitRequest $permit, User $user): void
    {
        $this->requireStatus($permit, 'perlu_revisi');

        $isOwnerDept = $user->role === 'pemohon' && $user->department === $permit->department;
        if (! $isOwnerDept && $user->role !== 'admin') {
            throw new DomainException('Hanya pemohon dari departemen ini yang bisa mengajukan ulang.');
        }

        $this->transition($permit, $user, 'review_hse', null, [
            'revision_count' => $permit->revision_count + 1,
        ]);
    }

    private function transition(PermitRequest $permit, User $user, string $to, ?string $note = null, array $extra = []): void
    {
        DB::transaction(function () use ($permit, $user, $to, $note, $extra) {
            $from = $permit->status;
            if (in_array($to, ['perlu_revisi', 'ditolak'])) {
                $permit->approvals()
                ->whereNull('expired_at')
                ->update(['expired_at' => now()]);
            }
            $permit->update(['status' => $to] + $extra);
            $this->log($permit, $user, $from, $to, $note);
        });

        DB::afterCommit(fn () => app(PermitNotifier::class)->transitioned($permit, $to, $note));
    }

    private function log(PermitRequest $permit, User $user, ?string $from, string $to, ?string $note = null): void
    {
        PermitHistory::create([
            'permit_request_id' => $permit->id,
            'user_id' => $user->id,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
        ]);
    }

    private function requireRole(User $user, array $roles): void
    {
        if (! in_array($user->role, $roles)) {
            throw new DomainException('Kamu tidak punya akses untuk aksi ini.');
        }
    }

    private function requireStatus(PermitRequest $permit, string $status): void
    {
        if ($permit->status !== $status) {
            throw new DomainException('Status permohonan tidak sesuai untuk aksi ini.');
        }
    }

    public function approveJsea(PermitRequest $permit, User $user): void
    {
        $this->requireRole($user, PermitRequest::JSEA_APPROVER_ROLES);
        $this->requireStatus($permit, 'menunggu_jsea');

        DB::transaction(function () use ($permit, $user) {
            if ($permit->hasActiveApprovalFrom('jsea', $user->role)) {
                throw new DomainException('Kamu sudah menyetujui JSEA ini.');
            }

            Approval::create([
                'permit_request_id' => $permit->id,
                'document_type' => 'jsea',
                'approver_role' => $user->role,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);
            $this->log($permit, $user, 'menunggu_jsea', 'menunggu_jsea', 'JSEA disetujui');

            $signed = $permit->approvals()->whereNull('expired_at')
                ->where('document_type', 'jsea')->pluck('approver_role');

            if (collect(PermitRequest::JSEA_APPROVER_ROLES)->diff($signed)->isEmpty()) {
                $this->transition($permit, $user, 'penyusunan_surat');
            }
        });
    }

    public function returnFromJsea(PermitRequest $permit, User $user, string $note): void
    {
        $this->requireRole($user, PermitRequest::JSEA_APPROVER_ROLES);
        $this->requireStatus($permit, 'menunggu_jsea');

        if (trim($note) === '') {
            throw new DomainException('Catatan revisi wajib diisi.');
        }

        $this->transition($permit, $user, 'perlu_revisi', $note);
    }

    public function submitToGm(PermitRequest $permit, User $user): void
    {
        $this->requireRole($user, self::HSE_ROLES);
        $this->requireStatus($permit, 'penyusunan_surat');

        DB::transaction(function () use ($permit, $user) {
            if (! $permit->permit_number) {      // nomor dibuat sekali, tetap sama walau direvisi
                $this->assignPermitNumber($permit);
            }
            $this->transition($permit, $user, 'menunggu_gm');
        });
    }

    public function approveFinal(PermitRequest $permit, User $user): void
    {
        $this->requireRole($user, ['gm']);
        $this->requireStatus($permit, 'menunggu_gm');

        DB::transaction(function () use ($permit, $user) {
            Approval::create([
                'permit_request_id' => $permit->id,
                'document_type' => 'surat_izin',
                'approver_role' => 'gm',
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->transition($permit, $user, 'diterbitkan', 'Surat Izin Kerja diterbitkan', [
                'issued_at' => now(),
            ]);
        });
    }

    public function returnFromGm(PermitRequest $permit, User $user, string $note): void
    {
        $this->requireRole($user, ['gm']);
        $this->requireStatus($permit, 'menunggu_gm');

        if (trim($note) === '') {
            throw new DomainException('Catatan revisi wajib diisi.');
        }

        $this->transition($permit, $user, 'perlu_revisi', $note);
    }

    private function assignPermitNumber(PermitRequest $permit): void
    {
        $year = now()->year;
        $roman = ['', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

        $next = (int) PermitRequest::where('permit_number', 'like', "%/{$year}")
            ->lockForUpdate()
            ->max('number_sequence') + 1;

        $permit->number_sequence = $next;
        $permit->permit_number = sprintf('%d/IK/UM/KRM/%s/%d', $next, $roman[now()->month], $year);
        $permit->save();
    }

    public function confirmReceived(PermitRequest $permit, User $user): void
    {
        $this->requireStatus($permit, 'diterbitkan');
        $this->requireRequester($permit, $user);

        $this->transition($permit, $user, 'berjalan', 'Surat izin diterima departemen pemohon');
    }

    public function confirmFinished(PermitRequest $permit, User $user): void
    {
        $this->requireStatus($permit, 'berjalan');

        if (! in_array($user->role, self::HSE_ROLES)) {
            $this->requireRequester($permit, $user);
        }

        $this->transition($permit, $user, 'selesai', 'Pekerjaan dikonfirmasi selesai');
    }

    public function reject(PermitRequest $permit, User $user, string $note): void
    {
        $roles = PermitRequest::REJECT_ROLES[$permit->status] ?? null;

        if ($roles === null) {
            throw new DomainException('Permohonan pada status ini tidak bisa ditolak.');
        }

        $this->requireRole($user, $roles);

        if (trim($note) === '') {
            throw new DomainException('Alasan penolakan wajib diisi.');
        }

        $this->transition($permit, $user, 'ditolak', $note);
    }

    private function requireRequester(PermitRequest $permit, User $user): void
    {
        $ok = $user->role === 'admin'
            || ($user->role === 'pemohon' && $user->department === $permit->department);

        if (! $ok) {
            throw new DomainException('Hanya pemohon dari departemen ini yang bisa melakukan aksi ini.');
        }
    }
    
    public function sendReminder(PermitRequest $permit, User $user): void
    {
        $this->requireRole($user, self::HSE_ROLES);

        if (! in_array($permit->status, ['diterbitkan', 'berjalan'])) {
            throw new DomainException('Pengingat hanya untuk izin yang sedang berlaku.');
        }

        if (app(PermitNotifier::class)->reminder($permit) === 0) {
            throw new DomainException('Tidak ada email yang terkirim. Cek apakah ada akun pemohon di departemen ini, atau cek log.');
        }
}
}