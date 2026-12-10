<?php

namespace App\Http\Controllers;

use App\Models\AiTradeJournal;
use App\Models\Oth15m;
use App\Models\Oth1h;
use App\Models\Oth1d;
use App\Models\OldBotSignal15m;
use App\Models\OldBotSignal1h;
use App\Models\OldBotSignal1d;
use App\Models\Trade;

class DashboardController extends Controller
{
    public function index()
    {
        // ============================================
        // 1. СТАТИСТИКА И ПОСЛЕДНИЕ СДЕЛКИ
        // ============================================
        $openTrade    = Trade::where('status', 'open')->orderByDesc('opened_at')->first();
        $closedTrades = Trade::where('status', 'closed')->get();

        $totalClosed = $closedTrades->count();
        $winsCount   = $closedTrades->where('pnl', '>', 0)->count();
        $lossCount   = $closedTrades->where('pnl', '<=', 0)->count();
        $totalPnl    = (float)$closedTrades->sum('pnl');
        $winrate     = $totalClosed > 0 ? round(($winsCount / $totalClosed) * 100, 1) : 0.0;
        $avgPnl      = $totalClosed > 0 ? round($totalPnl / $totalClosed, 2) : 0.0;

        $recentTrades = Trade::orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(function (Trade $t) {
                $j = AiTradeJournal::where('trade_id', $t->id)->first();
                return [
                    'id'          => $t->id,
                    'symbol'      => $t->symbol,
                    'mode'        => $t->mode,
                    'status'      => $t->status,
                    'entry_price' => (float)$t->entry_price,
                    'exit_price'  => $j?->exit_price ? (float)$j->exit_price : null,
                    'exit_reason' => $j?->exit_reason ?? ($t->status === 'open' ? 'В РЫНКЕ' : 'CLOSED'),
                    'ml_prob'     => $j?->ml_probability,
                    'pnl'         => $t->pnl !== null ? (float)$t->pnl : null,
                    'opened_at'   => $t->opened_at,
                    'closed_at'   => $t->closed_at,
                ];
            });

        // ============================================
        // 2. ПОСЛЕДНИЕ KF ИЗ БД
        // ============================================
        $hist1d  = Oth1d::orderBy('data', 'desc')->limit(20)->get();
        $hist1h  = Oth1h::orderBy('data', 'desc')->limit(20)->get();
        $hist15m = Oth15m::orderBy('data', 'desc')->limit(20)->get();

        $histOld1d  = OldBotSignal1d::orderBy('created_at', 'desc')->limit(20)->get();
        $histOld1h  = OldBotSignal1h::orderBy('created_at', 'desc')->limit(20)->get();
        $histOld15m = OldBotSignal15m::orderBy('created_at', 'desc')->limit(20)->get();

        $kfLive  = [];
        $oldLive = [];
        foreach (['BTCUSDT', 'ETHUSDT'] as $sym) {
            $kfLive[$sym]['1d']   = (float)($hist1d->firstWhere('Nazvanie', $sym)?->kf ?? 0);
            $kfLive[$sym]['1h']   = (float)($hist1h->firstWhere('Nazvanie', $sym)?->kf ?? 0);
            $kfLive[$sym]['15m']  = (float)($hist15m->firstWhere('Nazvanie', $sym)?->kf ?? 0);

            $oldLive[$sym]['1d']  = (float)($histOld1d->firstWhere('symbol', $sym)?->kf ?? 0);
            $oldLive[$sym]['1h']  = (float)($histOld1h->firstWhere('symbol', $sym)?->kf ?? 0);
            $oldLive[$sym]['15m'] = (float)($histOld15m->firstWhere('symbol', $sym)?->kf ?? 0);
        }

 // ============================================
        // 3. СТАТУС ФОНОВОГО ДЕМОНА И ЖИВОЙ СНИМОК ЭТАПОВ
        // ============================================
        $daemonStatus   = $this->getDaemonStatus();
        $latestAnalysis = $this->getLatestAnalysis();

        $snapshot = \Illuminate\Support\Facades\Cache::get('bot_live_snapshot');
        if (!$snapshot) {
            $snapshot = app(\App\Services\TradingBotService::class)->getLiveSnapshot();
            \Illuminate\Support\Facades\Cache::put('bot_live_snapshot', $snapshot, 1800);
        }

        return view('dashboard', [
            'snapshot'       => $snapshot,
            'openTrade'      => $openTrade,
            'stats'          => [
                'total'   => $totalClosed,
                'wins'    => $winsCount,
                'losses'  => $lossCount,
                'winrate' => $winrate,
                'pnl'     => round($totalPnl, 2),
                'avg'     => $avgPnl,
            ],
            'recentTrades'   => $recentTrades,
            'daemonStatus'   => $daemonStatus,

            'kfLive'         => $kfLive,
            'oldLive'        => $oldLive,

            'hist1d'         => $hist1d,
            'hist1h'         => $hist1h,
            'hist15m'        => $hist15m,
            'histOld1d'      => $histOld1d,
            'histOld1h'      => $histOld1h,
            'histOld15m'     => $histOld15m,

            'latestAnalysis' => $latestAnalysis,
        ]);
    }

    private function getDaemonStatus(): array
    {
        $logFile = storage_path('logs/bot_loop.log');
        if (!file_exists($logFile)) {
            return ['active' => false, 'last_line' => 'Лог демона не найден', 'updated_at' => null];
        }

        $mtime  = filemtime($logFile);
        $active = (time() - $mtime) < 1000; // обновлялся менее 16.5 мин назад

        $lines = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $lastLines = array_slice($lines, -2);

        return [
            'active'     => $active,
            'last_line'  => implode(' | ', $lastLines),
            'updated_at' => gmdate('H:i:s', $mtime) . ' UTC',
        ];
    }

    private function getLatestAnalysis(): ?array
    {
        $dir = storage_path('app/private/analytics');
        if (!is_dir($dir)) return null;

        $files = glob($dir . '/analysis_*.txt');
        if (empty($files)) return null;

        usort($files, fn($a, $b) => filemtime($b) - filemtime($a));
        $latestFile = $files[0];
        $basename   = basename($latestFile);

        preg_match('/analysis_(\d{4}-\d{2}-\d{2})_(\d{2}-\d{2}-\d{2})/', $basename, $m);
        $date = null;
        if (!empty($m[1]) && !empty($m[2])) {
            try {
                $date = \Carbon\Carbon::parse($m[1] . ' ' . str_replace('-', ':', $m[2]));
            } catch (\Throwable $e) {
                $date = null;
            }
        }

        // Очищаем сырой Markdown для аккуратного отображения
        $raw = file_get_contents($latestFile);
        $clean = preg_replace('/\*\*(.*?)\*\*/', '$1', $raw);
        $clean = preg_replace('/^\|[-:\s|]+\|\s*$/m', '', $clean);

        return [
            'content' => trim($clean),
            'date'    => $date,
            'file'    => $basename,
        ];
    }
}