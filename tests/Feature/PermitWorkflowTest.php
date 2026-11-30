<?php

namespace Tests\Feature;

use App\Mail\PermitNotificationMail;
use App\Models\Approval;
use App\Models\PermitRequest;
use App\Models\User;
use App\Services\PermitNotifier;
use App\Services\PermitWorkflow;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PermitWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private PermitWorkflow $wf;
    private User $pemohon;
    private User $foreman;
    private User $spv;
    private User $ka;
    private User $gm;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->wf = app(PermitWorkflow::class);
        $this->pemohon = $this->makeUser('pemohon', 'MTC');
        $this->foreman = $this->makeUser('foreman_hse', 'HSE');
        $this->spv = $this->makeUser('spv_hse', 'HSE');
        $this->ka = $this->makeUser('ka_dept_ga', 'GA');
        $this->gm = $this->makeUser('gm', 'HR&GA');
    }

    // ---------- helper ----------

    private function makeUser(string $role, string $department): User
    {
        return User::factory()->create(['role' => $role, 'department' => $department]);
    }

    private function makePermit(array $overrides = []): PermitRequest
    {
        return PermitRequest::create($overrides + [
            'requester_id' => $this->pemohon->id,
            'department' => 'MTC',
            'vendor_name' => 'PT Contoh',
            'job_description' => 'Perbaikan atap',
            'location' => 'Workshop',
            'start_date' => now()->addDays(3)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'start_time' => '08:00',
            'end_time' => '17:00',
            'personnel_count' => 3,
            'is_hot_work' => false,
            'is_work_at_height' => false,
            'is_confined_space' => false,
            'is_excavation' => false,
            'is_chemical' => false,
            'is_electrical' => false,
            'is_mechanical' => false,
        ]);
    }

    private function addJsea(PermitRequest $p): void
    {
        $p->documents()->create([
            'type' => 'jsea',
            'file_path' => 'permit-documents/contoh.pdf',
            'original_name' => 'contoh.pdf',
        ]);
    }

    /** Membawa permohonan sampai menunggu tanda tangan GM. */
    private function toMenungguGm(PermitRequest $p): PermitRequest
    {
        $this->addJsea($p);
        $this->wf->approveReview($p->fresh(), $this->foreman);
        $this->wf->approveJsea($p->fresh(), $this->spv);
        $this->wf->approveJsea($p->fresh(), $this->ka);
        $this->wf->submitToGm($p->fresh(), $this->foreman);

        return $p->fresh();
    }

    private function assertBlocked(callable $action): void
    {
        try {
            $action();
        } catch (DomainException) {
            $this->assertTrue(true);

            return;
        }

        $this->fail('Seharusnya ditolak dengan DomainException.');
    }

    // ---------- aturan alur ----------

    public function test_approve_review_butuh_dokumen_jsea(): void
    {
        $p = $this->makePermit();

        $this->assertBlocked(fn () => $this->wf->approveReview($p, $this->foreman));
        $this->assertSame('review_hse', $p->fresh()->status);
    }

    public function test_pemohon_tidak_boleh_approve_review(): void
    {
        $p = $this->makePermit();
        $this->addJsea($p);

        $this->assertBlocked(fn () => $this->wf->approveReview($p, $this->pemohon));
        $this->assertSame('review_hse', $p->fresh()->status);
    }

    public function test_jsea_butuh_dua_tanda_tangan(): void
    {
        $p = $this->makePermit();
        $this->addJsea($p);
        $this->wf->approveReview($p, $this->foreman);
        $this->assertSame('menunggu_jsea', $p->fresh()->status);

        $this->wf->approveJsea($p->fresh(), $this->spv);
        $this->assertSame('menunggu_jsea', $p->fresh()->status);

        $this->wf->approveJsea($p->fresh(), $this->ka);
        $this->assertSame('penyusunan_surat', $p->fresh()->status);
    }

    public function test_nomor_izin_tidak_berubah_setelah_revisi(): void
    {
        $p = $this->toMenungguGm($this->makePermit());
        $nomor = $p->permit_number;

        $this->assertMatchesRegularExpression('#^\d+/IK/UM/KRM/[IVX]+/\d{4}$#', $nomor);

        $this->wf->returnFromGm($p, $this->gm, 'Perbaiki lokasi kerja');
        $this->assertSame('perlu_revisi', $p->fresh()->status);

        $this->wf->resubmit($p->fresh(), $this->pemohon);
        $this->assertSame('review_hse', $p->fresh()->status);

        $this->wf->approveReview($p->fresh(), $this->foreman);
        $this->wf->approveJsea($p->fresh(), $this->spv);
        $this->wf->approveJsea($p->fresh(), $this->ka);
        $this->wf->submitToGm($p->fresh(), $this->foreman);

        $this->assertSame($nomor, $p->fresh()->permit_number);
        $this->assertSame(1, $p->fresh()->revision_count);
    }

    public function test_revisi_membuat_approval_lama_kedaluwarsa(): void
    {
        $p = $this->toMenungguGm($this->makePermit());
        $this->assertGreaterThanOrEqual(2, Approval::whereNull('expired_at')->count());

        $this->wf->returnFromGm($p, $this->gm, 'Perbaiki lokasi kerja');

        $this->assertSame(0, Approval::whereNull('expired_at')->count());
        $this->assertGreaterThanOrEqual(2, Approval::whereNotNull('expired_at')->count());
    }

    // ---------- penolakan ----------

    public function test_role_yang_belum_gilirannya_tidak_boleh_menolak(): void
    {
        $p = $this->makePermit(); // review_hse

        $this->assertBlocked(fn () => $this->wf->reject($p, $this->ka, 'Tidak setuju'));
        $this->assertBlocked(fn () => $this->wf->reject($p, $this->pemohon, 'Tidak setuju'));
        $this->assertSame('review_hse', $p->fresh()->status);
    }

    public function test_penolakan_wajib_ada_alasan(): void
    {
        $p = $this->makePermit();

        $this->assertBlocked(fn () => $this->wf->reject($p, $this->foreman, '   '));
        $this->assertSame('review_hse', $p->fresh()->status);
    }

    public function test_penolakan_bersifat_final_dan_menghanguskan_approval(): void
    {
        $p = $this->toMenungguGm($this->makePermit());

        $this->wf->reject($p, $this->gm, 'Risiko terlalu tinggi');

        $p = $p->fresh();
        $this->assertSame('ditolak', $p->status);
        $this->assertSame('Risiko terlalu tinggi', $p->latestRevisionNote());
        $this->assertSame(0, Approval::whereNull('expired_at')->count());
        $this->assertBlocked(fn () => $this->wf->approveFinal($p, $this->gm));
    }

    // ---------- setelah terbit ----------

    public function test_alur_penuh_sampai_selesai(): void
    {
        $p = $this->toMenungguGm($this->makePermit());

        $this->wf->approveFinal($p, $this->gm);
        $p = $p->fresh();
        $this->assertSame('diterbitkan', $p->status);
        $this->assertNotNull($p->issued_at);
        $this->assertTrue($p->hasActiveApprovalFrom('surat_izin', 'gm'));

        // pemohon dari departemen lain tidak boleh konfirmasi
        $lain = $this->makeUser('pemohon', 'PE');
        $this->assertBlocked(fn () => $this->wf->confirmReceived($p, $lain));

        $this->wf->confirmReceived($p, $this->pemohon);
        $this->assertSame('berjalan', $p->fresh()->status);

        $this->assertBlocked(fn () => $this->wf->confirmFinished($p->fresh(), $lain));

        $this->wf->confirmFinished($p->fresh(), $this->foreman);
        $this->assertSame('selesai', $p->fresh()->status);
    }

    // ---------- skor risiko ----------

    public function test_skor_dan_level_risiko(): void
    {
        $tinggi = $this->makePermit(['is_hot_work' => true, 'is_work_at_height' => true]);
        $sedang = $this->makePermit(['is_chemical' => true, 'is_mechanical' => true]);
        $rendah = $this->makePermit(['is_mechanical' => true]);

        $this->assertSame(6, $tinggi->risk_score);
        $this->assertSame('tinggi', $tinggi->risk_level);
        $this->assertSame(3, $sedang->risk_score);
        $this->assertSame('sedang', $sedang->risk_level);
        $this->assertSame(1, $rendah->risk_score);
        $this->assertSame('rendah', $rendah->risk_level);
    }

    // ---------- email ----------

    public function test_penerima_email_sesuai_status(): void
    {
        $p = $this->makePermit();

        app(PermitNotifier::class)->transitioned($p, 'menunggu_jsea');

        Mail::assertSent(PermitNotificationMail::class, 2);
        Mail::assertSent(PermitNotificationMail::class, fn ($m) => $m->hasTo($this->spv->email));
        Mail::assertSent(PermitNotificationMail::class, fn ($m) => $m->hasTo($this->ka->email));
        Mail::assertNotSent(PermitNotificationMail::class, fn ($m) => $m->hasTo($this->gm->email));
    }

    public function test_kegagalan_smtp_tidak_melempar_error(): void
    {
        $p = $this->makePermit();
        $p->update(['status' => 'berjalan']);

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $terkirim = app(PermitNotifier::class)->reminder($p);

        $this->assertSame(0, $terkirim);
    }
}