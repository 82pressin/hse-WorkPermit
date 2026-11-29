<?php

namespace App\Filament\Widgets;

use App\Models\PermitRequest;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class PermitStats extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return in_array(auth()->user()->role, ['admin', 'foreman_hse', 'spv_hse']);
    }

    protected function getStats(): array
    {
        $valid = ['diterbitkan', 'berjalan'];

        return [
            Stat::make('Menunggu review HSE', PermitRequest::where('status', 'review_hse')->count())
                ->color('warning'),

            Stat::make('Dalam proses persetujuan', PermitRequest::whereIn('status', ['menunggu_jsea', 'penyusunan_surat', 'menunggu_gm'])->count()),

            Stat::make('Izin sedang berlaku', PermitRequest::whereIn('status', $valid)->count())
                ->color('success'),

            Stat::make('Berakhir ≤ 3 hari / lewat', PermitRequest::whereIn('status', $valid)
                ->whereDate('end_date', '<=', now()->addDays(3))->count())
                ->description('Perlu pengingat atau konfirmasi selesai')
                ->color('danger'),

            Stat::make('Risiko tinggi sedang berlaku', PermitRequest::whereIn('status', $valid)
                ->where('risk_level', 'tinggi')->count())
                ->color('danger'),
        ];
    }
}