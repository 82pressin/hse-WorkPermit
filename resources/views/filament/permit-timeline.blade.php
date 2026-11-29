<div style="display: flex; flex-direction: column; gap: 16px;">
    @forelse ($histories as $h)
        <div style="border-left: 3px solid #9ca3af; padding-left: 12px;">
            <div style="font-weight: 600;">
                {{ \App\Models\PermitRequest::STATUSES[$h->to_status] ?? $h->to_status }}
            </div>
            <div style="font-size: 12px; color: #6b7280;">
                {{ $h->created_at->format('d M Y H:i') }}
                · {{ $h->user?->name ?? 'Sistem' }}@if ($h->user) ({{ $h->user->role }})@endif
            </div>
            @if ($h->note)
                <div style="margin-top: 4px; font-size: 14px;">{{ $h->note }}</div>
            @endif
        </div>
    @empty
        <p>Belum ada riwayat.</p>
    @endforelse
</div>