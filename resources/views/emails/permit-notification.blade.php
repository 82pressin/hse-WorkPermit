<div style="font-family: Arial, sans-serif; max-width: 560px; color: #222;">
    <h2 style="margin-bottom: 4px;">{{ $subjectLine }}</h2>
    <p>{{ $messageLine }}</p>

    <table cellpadding="6" style="border-collapse: collapse; font-size: 14px;">
        <tr><td><b>Vendor</b></td><td>{{ $permit->vendor_name }}</td></tr>
        <tr><td><b>Departemen</b></td><td>{{ $permit->department }}</td></tr>
        <tr><td><b>Periode</b></td><td>{{ $permit->start_date->format('d M Y') }} - {{ $permit->end_date->format('d M Y') }}</td></tr>
        @if ($permit->permit_number)
            <tr><td><b>No. Izin</b></td><td>{{ $permit->permit_number }}</td></tr>
        @endif
    </table>

    @if ($note)
        <p><b>Catatan:</b> {{ $note }}</p>
    @endif

    <p><a href="{{ $url }}">Buka di sistem</a></p>
    <p style="color: #888; font-size: 12px;">Email otomatis dari sistem Izin Kerja HSE. Jangan dibalas.</p>
</div>