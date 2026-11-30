<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PermitRequestResource\Pages;
use App\Models\PermitRequest;
use App\Services\PermitWorkflow;

use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Notifications\Notification;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PermitRequestResource extends Resource
{
    protected static ?string $model = PermitRequest::class;
    protected static ?string $modelLabel = 'Permohonan Izin Kerja';
    protected static ?string $pluralModelLabel = 'Permohonan Izin Kerja';
    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-check';

    // Siapa yang boleh melihat tombol "Buat"
    public static function canCreate(): bool
    {
        return in_array(auth()->user()->role, ['pemohon', 'admin']);
    }

    public static function canEdit(Model $record): bool
    {
        $user = auth()->user();

        return match ($user->role) {
            'admin' => true,
            'pemohon' => $record->status === 'perlu_revisi' && $record->department === $user->department,
            default => false,
        };
    }

    public static function canDelete(Model $record): bool
    {
        return auth()->user()?->role === 'admin';
    }

    public static function canDeleteAny(): bool
    {
        return auth()->user()?->role === 'admin';
    }

    protected static function runWorkflow(\Closure $callback, string $successMessage): void
    {
        try {
            $callback();
            Notification::make()->title($successMessage)->success()->send();
        } catch (\DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    // Siapa boleh melihat data apa
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user->role === 'pemohon') {
            $query->where('department', $user->department);
        } elseif (in_array($user->role, PermitRequest::RESTRICTED_ROLES)) {
            $active = PermitRequest::ACTIVE_STATUSES[$user->role];

            $query->where(function ($q) use ($active, $user) {
                $q->whereIn('status', $active)
                ->orWhereHas('histories.user', fn ($u) => $u->where('role', $user->role));
            });
        }
        // admin dan HSE: tanpa filter, melihat semuanya

        return $query;
    }

    public static function form(Form $form): Form
    {
        $jobTypes = [
            'is_hot_work' => 'Panas',
            'is_work_at_height' => 'Di ketinggian (> 1,8 m)',
            'is_confined_space' => 'Ruang terbatas',
            'is_excavation' => 'Penggalian',
            'is_chemical' => 'Pekerjaan kimia',
            'is_electrical' => 'Elektrikal',
            'is_mechanical' => 'Mekanikal',
        ];

        $checkboxes = collect($jobTypes)
            ->map(fn ($label, $field) => Forms\Components\Checkbox::make($field)->label($label)->live())
            ->values()
            ->all();

        return $form->schema([
            Forms\Components\Section::make('Data Pekerjaan')
                ->schema([
                    Forms\Components\TextInput::make('vendor_name')->label('Nama Perusahaan (Vendor)')->required(),
                    Forms\Components\TextInput::make('location')->label('Lokasi')->required(),
                    Forms\Components\Textarea::make('job_description')->label('Uraian Pekerjaan')->required()->columnSpanFull(),
                    Forms\Components\DatePicker::make('start_date')->label('Tanggal Mulai')->required(),
                    Forms\Components\DatePicker::make('end_date')->label('Tanggal Selesai')->required()->afterOrEqual('start_date'),
                    Forms\Components\TimePicker::make('start_time')->label('Jam Mulai')->required()->seconds(false),
                    Forms\Components\TimePicker::make('end_time')->label('Jam Selesai')->required()->seconds(false),
                    Forms\Components\TextInput::make('personnel_count')->label('Jumlah Personil')->numeric()->minValue(1)->required(),
                ])->columns(2),

            Forms\Components\Section::make('Jenis Pekerjaan')
                ->schema([
                    ...$checkboxes,
                    Forms\Components\Placeholder::make('risk_preview')
                        ->label('Perkiraan tingkat risiko')
                        ->columnSpanFull()
                        ->content(function (Get $get) {
                            $score = 0;
                            foreach (PermitRequest::RISK_WEIGHTS as $field => $weight) {
                                if ($get($field)) {
                                    $score += $weight;
                                }
                            }
                            return $score . ' poin: ' . strtoupper(PermitRequest::levelFor($score));
                        }),
                ])->columns(4),

            Forms\Components\Section::make('Dokumen dari Vendor')
                ->schema([
                    Forms\Components\Repeater::make('documents')
                        ->relationship()
                        ->label('Dokumen')
                        ->addActionLabel('Tambah dokumen')
                        ->schema([
                            Forms\Components\Select::make('type')->label('Jenis dokumen')->required()->options([
                                'surat_permohonan' => 'Surat permohonan',
                                'jsea' => 'JSEA (sudah ditandatangani PIC kontraktor)',
                                'daftar_personel' => 'Daftar personel',
                                'daftar_alat' => 'Daftar alat kerja',
                                'dokumen_k3' => 'Dokumen K3 personel',
                                'lainnya' => 'Lainnya',
                            ]),
                            
                            Forms\Components\FileUpload::make('file_path')
                                ->label('File')
                                ->required()
                                ->disk(config('filesystems.permit_documents_disk'))
                                ->visibility('private')
                                ->directory('permit-documents')
                                ->acceptedFileTypes(['application/pdf', 'image/jpeg', 'image/png'])
                                ->maxSize(10240)
                                ->storeFileNamesIn('original_name')
                                ->downloadable()
                                ->openable()
                        ])->columns(2),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $isHse = fn () => in_array(auth()->user()->role, ['foreman_hse', 'spv_hse']);

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('permit_number')->label('No. Izin')->placeholder('-')->searchable(),

                Tables\Columns\TextColumn::make('vendor_name')->label('Vendor')->searchable(),

                Tables\Columns\TextColumn::make('department')->label('Dept'),
                
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => static::isMaskedFor($state)
                        ? 'Sudah diproses'
                        : (PermitRequest::STATUSES[$state] ?? $state))
                    ->color(fn (string $state) => static::isMaskedFor($state) ? 'gray' : match ($state) {
                        'perlu_revisi', 'ditolak' => 'danger',
                        'review_hse' => 'warning',
                        'diterbitkan', 'selesai' => 'success',
                        default => 'info',
                    }),

                Tables\Columns\TextColumn::make('jsea_progress')->label('TTD JSEA')
                    ->visible(fn () => in_array(auth()->user()->role, ['foreman_hse', 'spv_hse', 'admin']))
                    ->getStateUsing(function (PermitRequest $r) {
                        if (in_array($r->status, ['review_hse', 'perlu_revisi'])) {
                            return null;
                        }
                        $labels = ['spv_hse' => 'Spv HSE', 'ka_dept_ga' => 'Ka.Dept GA'];

                        return collect(PermitRequest::JSEA_APPROVER_ROLES)
                            ->map(fn ($role) => $labels[$role] . ' ' . ($r->hasActiveApprovalFrom('jsea', $role) ? '✓' : '–'))
                            ->implode(' · ');
                    })
                    ->placeholder('-'),

                Tables\Columns\TextColumn::make('risk_level')->label('Risiko')->badge()
                    ->color(fn (?string $state) => match ($state) {
                        'tinggi' => 'danger',
                        'sedang' => 'warning',
                        'rendah' => 'success',
                        default => 'gray',
                    }),

                Tables\Columns\TextColumn::make('revision_note')->label('Catatan Revisi')
                    ->getStateUsing(fn (PermitRequest $r) => in_array($r->status, ['perlu_revisi', 'ditolak']) ? $r->latestRevisionNote() : null)
                    ->placeholder('-')->wrap(),

                Tables\Columns\TextColumn::make('start_date')->label('Mulai')->date('d M Y'),
                Tables\Columns\TextColumn::make('days_left')->label('Sisa waktu')
                    ->visible(fn () => ! in_array(auth()->user()->role, PermitRequest::RESTRICTED_ROLES))
                    ->getStateUsing(function (PermitRequest $r) {
                        if (! in_array($r->status, ['diterbitkan', 'berjalan'])) {
                            return null;
                        }

                        $days = (int) now()->startOfDay()->diffInDays($r->end_date->startOfDay(), false);

                        return match (true) {
                            $days > 0 => "{$days} hari lagi",
                            $days === 0 => 'Hari terakhir',
                            default => 'Lewat ' . abs($days) . ' hari',
                        };
                    })
                    ->badge()
                    ->color(fn (?string $state) => match (true) {
                        $state === null => 'gray',
                        str_starts_with($state, 'Lewat'), $state === 'Hari terakhir' => 'danger',
                        (int) $state <= 3 => 'warning',
                        default => 'success',
                    })
                    ->placeholder('-'),
                Tables\Columns\TextColumn::make('end_date')->label('Selesai')->date('d M Y'),])
                    ->defaultSort('created_at', 'desc')
                    ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),

                Tables\Actions\Action::make('approve_review')
                    ->label('Lolos Review')->icon('heroicon-o-check-circle')->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (PermitRequest $r) => $isHse() && $r->status === 'review_hse')
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->approveReview($r, auth()->user()),
                        'Review disetujui, lanjut ke JSEA'
                    )),

                Tables\Actions\Action::make('return_revision')
                    ->label('Kembalikan untuk Revisi')->icon('heroicon-o-arrow-uturn-left')->color('danger')
                    ->form([Forms\Components\Textarea::make('note')->label('Catatan revisi')->required()])
                    ->visible(fn (PermitRequest $r) => $isHse() && $r->status === 'review_hse')
                    ->action(fn (PermitRequest $r, array $data) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->returnForRevision($r, auth()->user(), $data['note']),
                        'Permohonan dikembalikan ke pemohon'
                    )),
                    
                Tables\Actions\Action::make('approve_jsea')
                    ->label('Setujui JSEA')->icon('heroicon-o-pencil-square')->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (PermitRequest $r) => in_array(auth()->user()->role, PermitRequest::JSEA_APPROVER_ROLES)
                        && $r->status === 'menunggu_jsea'
                        && ! $r->hasActiveApprovalFrom('jsea', auth()->user()->role))
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->approveJsea($r, auth()->user()),
                        'JSEA disetujui'
                    )),

                Tables\Actions\Action::make('return_jsea')
                    ->label('Kembalikan JSEA')->icon('heroicon-o-arrow-uturn-left')->color('danger')
                    ->form([Forms\Components\Textarea::make('note')->label('Catatan revisi')->required()])
                    ->visible(fn (PermitRequest $r) => in_array(auth()->user()->role, PermitRequest::JSEA_APPROVER_ROLES)
                        && $r->status === 'menunggu_jsea'
                        && ! $r->hasActiveApprovalFrom('jsea', auth()->user()->role))
                    ->action(fn (PermitRequest $r, array $data) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->returnFromJsea($r, auth()->user(), $data['note']),
                        'JSEA dikembalikan ke pemohon'
                    )),

                Tables\Actions\Action::make('pdf')
                    ->label(fn (PermitRequest $r) => in_array($r->status, PermitRequest::ISSUED_STATUSES) ? 'Unduh Surat Izin' : 'Pratinjau Surat')
                    ->icon('heroicon-o-document-text')
                    ->url(fn (PermitRequest $r) => route('permits.pdf', $r->id))
                    ->openUrlInNewTab()
                    ->visible(function (PermitRequest $r) {
                        if (in_array($r->status, PermitRequest::ISSUED_STATUSES)) {
                            return true;
                        }
                        return in_array($r->status, ['penyusunan_surat', 'menunggu_gm'])
                            && in_array(auth()->user()->role, ['foreman_hse', 'spv_hse', 'gm', 'admin']);
                    }),

                Tables\Actions\Action::make('submit_to_gm')
                    ->label('Susun Surat & Ajukan ke GM')->icon('heroicon-o-paper-airplane')->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Nomor izin akan dibuat. Pastikan pratinjau PDF sudah kamu cek.')
                    ->visible(fn (PermitRequest $r) => $isHse() && $r->status === 'penyusunan_surat')
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->submitToGm($r, auth()->user()),
                        'Surat diajukan ke GM'
                    )),

                Tables\Actions\Action::make('approve_final')
                    ->label('Setujui & Terbitkan')->icon('heroicon-o-check-badge')->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (PermitRequest $r) => auth()->user()->role === 'gm' && $r->status === 'menunggu_gm')
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->approveFinal($r, auth()->user()),
                        'Surat Izin Kerja diterbitkan'
                    )),

                Tables\Actions\Action::make('return_gm')
                    ->label('Kembalikan')->icon('heroicon-o-arrow-uturn-left')->color('danger')
                    ->form([Forms\Components\Textarea::make('note')->label('Catatan revisi')->required()])
                    ->visible(fn (PermitRequest $r) => auth()->user()->role === 'gm' && $r->status === 'menunggu_gm')
                    ->action(fn (PermitRequest $r, array $data) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->returnFromGm($r, auth()->user(), $data['note']),
                        'Dikembalikan, mulai lagi dari review HSE'
                    )),

                Tables\Actions\Action::make('confirm_received')
                    ->label('Konfirmasi Diterima')->icon('heroicon-o-inbox-arrow-down')->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Dengan ini departemen mengonfirmasi bahwa surat izin kerja sudah diterima.')
                    ->visible(fn (PermitRequest $r) => $r->status === 'diterbitkan' && static::isRequester($r))
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->confirmReceived($r, auth()->user()),
                        'Surat izin dikonfirmasi diterima'
                    )),

                Tables\Actions\Action::make('confirm_finished')
                    ->label('Konfirmasi Pekerjaan Selesai')->icon('heroicon-o-flag')->color('success')
                    ->requiresConfirmation()
                    ->modalDescription('Pastikan pekerjaan benar-benar sudah selesai dijalankan.')
                    ->visible(fn (PermitRequest $r) => $r->status === 'berjalan' && ($isHse() || static::isRequester($r)))
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->confirmFinished($r, auth()->user()),
                        'Pekerjaan dikonfirmasi selesai'
                    )),

                Tables\Actions\Action::make('reject')
                    ->label('Tolak')->icon('heroicon-o-x-circle')->color('danger')
                    ->form([Forms\Components\Textarea::make('note')->label('Alasan penolakan')->required()])
                    ->modalDescription('Penolakan bersifat final. Pemohon harus mengajukan permohonan baru.')
                    ->visible(fn (PermitRequest $r) => in_array(auth()->user()->role, PermitRequest::REJECT_ROLES[$r->status] ?? []))
                    ->action(fn (PermitRequest $r, array $data) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->reject($r, auth()->user(), $data['note']),
                        'Permohonan ditolak'
                    )),

                Tables\Actions\Action::make('send_reminder')
                    ->label('Kirim Pengingat')->icon('heroicon-o-bell-alert')->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Email pengingat dikirim ke pemohon departemen ini.')
                    ->visible(fn (PermitRequest $r) => in_array($r->status, ['diterbitkan', 'berjalan']) && $isHse())
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->sendReminder($r, auth()->user()),
                        'Pengingat terkirim'
                    )),
                    
                Tables\Actions\Action::make('timeline')
                    ->label('Riwayat')->icon('heroicon-o-clock')->color('gray')
                    ->modalHeading(fn (PermitRequest $r) => 'Riwayat: ' . $r->vendor_name)
                    ->modalContent(fn (PermitRequest $r) => view('filament.permit-timeline', [
                        'histories' => $r->histories()->with('user')->oldest('id')->get(),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->visible(fn () => ! in_array(auth()->user()->role, PermitRequest::RESTRICTED_ROLES)),
                    
                Tables\Actions\Action::make('resubmit')
                    ->label('Ajukan Ulang')->icon('heroicon-o-paper-airplane')
                    ->requiresConfirmation()
                    ->visible(fn (PermitRequest $r) => auth()->user()->role === 'pemohon' && $r->status === 'perlu_revisi')
                    ->action(fn (PermitRequest $r) => static::runWorkflow(
                        fn () => app(PermitWorkflow::class)->resubmit($r, auth()->user()),
                        'Permohonan diajukan ulang ke HSE'
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPermitRequests::route('/'),
            'create' => Pages\CreatePermitRequest::route('/create'),
            'edit' => Pages\EditPermitRequest::route('/{record}/edit'),
        ];
    }

    protected static function isMaskedFor(string $state): bool
    {
        $role = auth()->user()->role;

        return in_array($role, PermitRequest::RESTRICTED_ROLES)
            && ! in_array($state, PermitRequest::ACTIVE_STATUSES[$role]);
    }

    protected static function isRequester(PermitRequest $r): bool
    {
        $user = auth()->user();

        return $user->role === 'admin'
            || ($user->role === 'pemohon' && $user->department === $r->department);
    }
}