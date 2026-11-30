<?php

namespace App\Filament\Widgets;

use App\Models\PermitHistory;
use App\Models\PermitRequest;
use Filament\Widgets\ChartWidget;

class StageDurationChart extends ChartWidget
{
    protected static ?string $heading = 'Rata-rata lama tiap tahap (jam)';

    protected static ?int $sort = 2;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        return in_array(auth()->user()?->role, ['admin', 'foreman_hse', 'spv_hse']);
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $totals = [];
        $counts = [];

        // Lama di sebuah status = selisih waktu masuk status itu dan waktu perpindahan berikutnya.
        PermitHistory::query()
            ->orderBy('permit_request_id')->orderBy('id')
            ->get(['permit_request_id', 'to_status', 'created_at'])
            ->groupBy('permit_request_id')
            ->each(function ($rows) use (&$totals, &$counts) {
                $rows = $rows->values();

                for ($i = 0; $i < $rows->count() - 1; $i++) {
                    $status = $rows[$i]->to_status;
                    $seconds = $rows[$i + 1]->created_at->getTimestamp() - $rows[$i]->created_at->getTimestamp();

                    $totals[$status] = ($totals[$status] ?? 0) + $seconds;
                    $counts[$status] = ($counts[$status] ?? 0) + 1;
                }
            });

        $stages = ['review_hse', 'perlu_revisi', 'menunggu_jsea', 'penyusunan_surat', 'menunggu_gm', 'diterbitkan', 'berjalan'];

        $labels = [];
        $data = [];

        foreach ($stages as $stage) {
            $labels[] = PermitRequest::STATUSES[$stage] ?? $stage;
            $data[] = isset($counts[$stage]) ? round($totals[$stage] / $counts[$stage] / 3600, 2) : null;
        }

        return [
            'datasets' => [['label' => 'Rata-rata (jam)', 'data' => $data]],
            'labels' => $labels,
        ];
    }
}