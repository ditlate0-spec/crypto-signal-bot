<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BTC Short AI Terminal</title>
    <link href="https://googleapis.com" rel="stylesheet">
    <style>
        :root {
            --bg: #0b0e14;
            --card: #131722;
            --card-inner: #0d111a;
            --border: #232936;
            --text: #e6edf3;
            --muted: #848d9b;
            --green: #0ecb81;
            --red: #f6465d;
            --orange: #f0b90b;
            --blue: #388bfd;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            background: var(--bg);
            color: var(--text);
            padding: 16px;
            font-size: 13px;
            -webkit-font-smoothing: antialiased;
        }
        .container { max-width: 1180px; margin: 0 auto; }

        .topbar {
            display: flex; justify-content: space-between; align-items: center;
            flex-wrap: wrap; gap: 12px;
            background: var(--card); border: 1px solid var(--border);
            border-radius: 10px; padding: 14px 18px; margin-bottom: 14px;
        }
        .brand h1 {
            font-size: 18px; font-weight: 800; letter-spacing: -0.3px;
            display: flex; align-items: center; gap: 8px;
        }
        .brand .sub { font-size: 11px; color: var(--muted); margin-top: 3px; }
        .status-pills { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .pill {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 12px; border-radius: 20px; font-size: 11px; font-weight: 600;
            background: var(--card-inner); border: 1px solid var(--border);
        }
        .dot { width: 8px; height: 8px; border-radius: 50%; }
        .dot.green { background: var(--green); box-shadow: 0 0 8px var(--green); }
        .dot.red { background: var(--red); }

        .active-pos {
            background: linear-gradient(90deg, rgba(14,203,129,0.12), rgba(19,23,34,0.95));
            border: 1px solid rgba(14,203,129,0.4);
            border-radius: 10px; padding: 14px 18px; margin-bottom: 14px;
            display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;
        }
        .active-pos .title { font-weight: 700; color: var(--green); font-size: 13px; }
        .active-pos .meta { font-size: 12px; color: var(--text); margin-top: 2px; }

        .kpi-grid {
            display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 14px;
        }
        .kpi-card {
            background: var(--card); border: 1px solid var(--border);
            border-radius: 10px; padding: 14px 16px;
        }
        .kpi-card .label { font-size: 11px; color: var(--muted); font-weight: 500; text-transform: uppercase; letter-spacing: 0.4px; }
        .kpi-card .val { font-size: 22px; font-weight: 800; margin-top: 6px; letter-spacing: -0.5px; }
        .kpi-card .hint { font-size: 11px; color: var(--muted); margin-top: 4px; }

        .card {
            background: var(--card); border: 1px solid var(--border);
            border-radius: 10px; padding: 16px; margin-bottom: 14px;
        }
        .card-header {
            display: flex; justify-content: space-between; align-items: center;
            margin-bottom: 12px; padding-bottom: 10px; border-bottom: 1px solid var(--border);
        }
        .card-title { font-size: 13px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; }
        .card-sub { font-size: 11px; color: var(--muted); }

        .tf-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; }
        .tf-box {
            background: var(--card-inner); border: 1px solid var(--border);
            border-radius: 8px; padding: 12px;
        }
        .tf-head {
            display: flex; justify-content: space-between; align-items: center;
            font-size: 11px; font-weight: 700; color: var(--muted); margin-bottom: 10px;
        }
        .sig-row {
            display: flex; justify-content: space-between; align-items: center;
            padding: 6px 0; border-bottom: 1px solid rgba(255,255,255,0.04);
        }
        .sig-row:last-child { border-bottom: none; }
        .sig-sym { font-weight: 700; font-size: 12px; }
        .sig-vals { display: flex; gap: 8px; align-items: center; font-size: 11px; }
        .badge {
            padding: 2px 7px; border-radius: 5px; font-weight: 600; font-size: 11px;
            background: rgba(255,255,255,0.05); color: var(--muted);
        }
        .badge.hot { background: rgba(14,203,129,0.15); color: var(--green); border: 1px solid rgba(14,203,129,0.3); }
        .badge.warm { background: rgba(240,185,11,0.15); color: var(--orange); }

        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 12px; }
        th {
            text-align: left; color: var(--muted); font-size: 11px; font-weight: 600;
            text-transform: uppercase; padding: 8px 10px; border-bottom: 1px solid var(--border);
        }
        td { padding: 9px 10px; border-bottom: 1px solid rgba(255,255,255,0.04); }
        tr:hover td { background: rgba(255,255,255,0.02); }
        .tag-win { background: rgba(14,203,129,0.15); color: var(--green); padding: 2px 8px; border-radius: 4px; font-weight: 700; font-size: 11px; }
        .tag-loss { background: rgba(246,70,93,0.15); color: var(--red); padding: 2px 8px; border-radius: 4px; font-weight: 700; font-size: 11px; }
        .tag-open { background: rgba(56,139,253,0.15); color: var(--blue); padding: 2px 8px; border-radius: 4px; font-weight: 700; font-size: 11px; }

        details summary {
            cursor: pointer; font-weight: 700; font-size: 12px; color: var(--muted);
            list-style: none; display: flex; align-items: center; justify-content: space-between;
        }
        details summary:hover { color: var(--text); }
        .hist-scroll { max-height: 240px; overflow-y: auto; margin-top: 10px; }

        .analysis-box {
            background: var(--card-inner); border: 1px solid var(--border);
            border-radius: 8px; padding: 14px; font-size: 12px; line-height: 1.65;
            color: #c9d1d9; white-space: pre-wrap; max-height: 320px; overflow-y: auto;
        }

        @media (max-width: 820px) {
            .kpi-grid { grid-template-columns: repeat(2, 1fr); }
            .tf-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="container">

    <div class="topbar">
        <div class="brand">
            <h1>⚡ BTC Short AI Terminal</h1>
            <div class="sub">Конвейер: EMA5 Trend → KF Cascade (35/85/55/70) → Свеча c3 + ML/RSI → Сделка</div>
        </div>
        <div class="status-pills">
            <div class="pill">
                <span class="dot {{ $daemonStatus['active'] ? 'green' : 'red' }}"></span>
                <span>Демон: {{ $daemonStatus['active'] ? 'Активен' : 'Остановлен' }}</span>
                @if($daemonStatus['updated_at'])
                    <span style="color: var(--muted);">({{ $daemonStatus['updated_at'] }})</span>
                @endif
            </div>
            <div class="pill">
                <span>⏱ Свеча через: <strong id="countdown" style="color: var(--orange);">--:--</strong></span>
            </div>
        </div>
    </div>

    @if($openTrade)
        <div class="active-pos">
            <div>
                <div class="title">🟢 ОТКРЫТА ШОРТ-ПОЗИЦИЯ ({{ strtoupper($openTrade->mode) }} • Плечо {{ $openTrade->leverage }}x)</div>
                <div class="meta">
                    {{ $openTrade->symbol }} • Вход: <strong>${{ number_format((float)$openTrade->entry_price, 2) }}</strong> •
                    Объём: {{ $openTrade->quantity }} BTC • Открыта: {{ $openTrade->opened_at }} UTC
                </div>
            </div>
            <div class="tag-open">В РЫНКЕ</div>
        </div>
    @endif

    {{-- 1. ЭТАП 1: ГЛОБАЛЬНЫЙ ДНЕВНОЙ ТРЕНД (EMA5) --}}
    @php $isShortTrend = (bool)($snapshot['trend_short'] ?? false); @endphp
    <div class="card" style="border-left: 4px solid {{ $isShortTrend ? 'var(--red)' : 'var(--green)' }};">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
            <div>
                <div class="card-title">1️⃣ Этап 1: Глобальный дневной тренд (EMA5)</div>
                <div class="card-sub" style="margin-top: 4px;">
                    @if($isShortTrend)
                        Цена закрытия дня ниже EMA5 и EMA5 падает — <strong style="color: var(--green);">ШОРТ РАЗРЕШЁН</strong>
                    @else
                        Дневной тренд направлен вверх / флэт — <strong style="color: var(--red);">ШОРТЫ ЗАБЛОКИРОВАНЫ</strong>
                    @endif
                </div>
            </div>
            <div style="font-size: 24px; font-weight: 800; color: {{ $isShortTrend ? 'var(--red)' : 'var(--green)' }};">
                @if($isShortTrend)
                    📉 ВНИЗ (SHORT)
                @else
                    📈 ВВЕРХ (LONG)
                @endif
            </div>
        </div>
    </div>

    {{-- 2. ЭТАП 2: КАСКАД КОЭФФИЦИЕНТОВ KF (1D -> 1H -> 15M) --}}
    <div class="card">
        <div class="card-header">
            <div class="card-title">2️⃣ Этап 2: Каскад коэффициентов KF (1D → 1H → 15M)</div>
            <div class="card-sub">{!! strip_tags($snapshot['verdict']['text'] ?? 'Ожидание') !!}</div>
        </div>
        <div class="tf-grid">
             @foreach([
                '1d'  => ['title' => '📅 1 ДЕНЬ',   'th_oth' => 20, 'th_old' => 35],
                '1h'  => ['title' => '🕐 1 ЧАС',    'th_oth' => 10, 'th_old' => 85],
                '15m' => ['title' => '⏱️ 15 МИНУТ', 'th_oth' => 30, 'th_old' => 55],
            ] as $tf => $cfg)
                <div class="tf-box">
                    <div class="tf-head">
                        <span>{{ $cfg['title'] }}</span>
                        <span>Порог: &gt;{{ $cfg['th_oth'] }} / &gt;{{ $cfg['th_old'] }}</span>
                    </div>
                    @foreach(['BTCUSDT', 'ETHUSDT'] as $sym)
                        @php
                            $vOth = $kfLive[$sym][$tf] ?? 0;
                            $vOld = $oldLive[$sym][$tf] ?? 0;
                            $thOld = ($tf === '15m' && $sym === 'ETHUSDT') ? 70 : $cfg['th_old'];
                            $isReady = ($vOth > $cfg['th_oth'] && $vOld > $thOld);
                        @endphp
                        <div class="sig-row">
                            <span class="sig-sym">{{ $sym }}</span>
                            <div class="sig-vals">
                                <span class="badge {{ $vOth > $cfg['th_oth'] ? 'warm' : '' }}">OTH: {{ $vOth }}%</span>
                                <span class="badge {{ $isReady ? 'hot' : ($vOld > $thOld ? 'warm' : '') }}">OLD: {{ $vOld }}%</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    </div>

    {{-- 3. ЭТАП 3: СВЕЧА c3 + ОНЛАЙН ML И RSI --}}
    <div class="card">
        <div class="card-header">
            <div class="card-title">3️⃣ Этап 3: Фильтры свечи c3 + Онлайн ML и RSI</div>
            <div class="card-sub">Свеча: {{ $snapshot['c3']['time'] ?? '—' }} UTC</div>
        </div>
        <div class="kpi-grid" style="margin-bottom: 0;">
            <div class="kpi-card" style="background: var(--card-inner);">
                <div class="label">Свеча c3 (Фитиль / Тело)</div>
                <div class="val" style="font-size: 16px;">
                    {{ $snapshot['c3']['wick'] ?? '—' }}% / {{ $snapshot['c3']['body'] ?? '—' }}%
                </div>
                <div class="hint">Норма: фитиль &le;0.5%, тело &ge;0.05%</div>
            </div>
            <div class="kpi-card" style="background: var(--card-inner);">
                <div class="label">Объём c3 (для 15m)</div>
                <div class="val" style="font-size: 16px; color: {{ ($snapshot['c3']['vol'] ?? 0) > 120 ? 'var(--green)' : 'var(--muted)' }};">
                    {{ $snapshot['c3']['vol'] ?? '—' }} BTC
                </div>
                <div class="hint">Порог 15m: &gt; 120.0 BTC</div>
            </div>
   <div class="kpi-card" style="background: var(--card-inner);">
                <div class="label">Онлайн ML (Вероятность TP)</div>
                @php $mp = $snapshot['ml_prob'] ?? null; @endphp
          <div class="val" style="font-size: 18px; color: {{ $mp === null ? 'var(--muted)' : ($mp >= 0.80 ? 'var(--green)' : 'var(--orange)') }};">
    {{ $mp !== null ? number_format($mp * 100, 2) . '%' : 'Ожидание' }}
</div>
<div class="hint">Порог входа: &ge; 80.0% ({{ $snapshot['ml_dec'] ?? 'ЖДЁМ СИГНАЛ' }})</div>  </div>
 <div class="kpi-card" style="background: var(--card-inner);">
                <div class="label">Онлайн RSI(7) (Добор)</div>
                @php $rv = $snapshot['rsi'] ?? null; @endphp
                <div class="val" style="font-size: 18px; color: {{ ($rv !== null && $rv > 15) ? 'var(--green)' : 'var(--red)' }};">
                    {{ $rv !== null ? number_format($rv, 1) : '—' }}
                </div>
                <div class="hint">Окно ML [82–85%) + RSI &gt; 15 ({{ $snapshot['rsi_dec'] ?? '—' }})</div>
            </div>
        </div>

 {{-- ВИЗУАЛИЗАЦИЯ 3 СВЕЧЕЙ (c1, c2, c3) + ПРОГНОЗ СЛЕДУЮЩЕЙ (c4*) --}}
        @php
            $bars = $snapshot['c3']['bars'] ?? [];
            $forecast = $snapshot['c3']['forecast'] ?? null;
            $allBars = $bars;
            if (count($bars) === 3 && is_array($forecast)) {
                $allBars[] = array_merge($forecast, ['vol' => null, 'is_forecast' => true]);
            }
        @endphp
        @if(count($allBars) >= 3)
            @php
                $allHigh = max(array_column($allBars, 'high'));
                $allLow  = min(array_column($allBars, 'low'));
                $range   = ($allHigh - $allLow) ?: 1;
                $W = 620; $H = 175; $padTop = 18; $padBot = 28;
                $chartH = $H - $padTop - $padBot;
                $yPos = fn($price) => $padTop + (($allHigh - $price) / $range) * $chartH;
            @endphp
            <div style="margin-top: 14px; padding-top: 12px; border-top: 1px solid var(--border); display: grid; grid-template-columns: 1.25fr 1fr; gap: 16px; align-items: center;">
                <div style="background: var(--card-inner); border: 1px solid var(--border); border-radius: 8px; padding: 10px;">
                    <svg viewBox="0 0 {{ $W }} {{ $H }}" style="width: 100%; height: 175px; display: block;">
                        <line x1="60" y1="{{ $padTop }}" x2="{{ $W - 15 }}" y2="{{ $padTop }}" stroke="#232936" stroke-dasharray="3,3" />
                        <text x="55" y="{{ $padTop + 4 }}" fill="#848d9b" font-size="10" text-anchor="end">${{ number_format($allHigh, 1) }}</text>

                        <line x1="60" y1="{{ $padTop + $chartH }}" x2="{{ $W - 15 }}" y2="{{ $padTop + $chartH }}" stroke="#232936" stroke-dasharray="3,3" />
                        <text x="55" y="{{ $padTop + $chartH + 4 }}" fill="#848d9b" font-size="10" text-anchor="end">${{ number_format($allLow, 1) }}</text>

                        @foreach($allBars as $idx => $b)
                            @php
                                $cx = 120 + $idx * 135;
                                $isFc = !empty($b['is_forecast']);
                                $isRed = $b['close'] < $b['open'];
                                $color = $isRed ? '#f6465d' : '#0ecb81';
                                $yHigh = $yPos($b['high']);
                                $yLow  = $yPos($b['low']);
                                $yTop  = $yPos(max($b['open'], $b['close']));
                                $yBot  = $yPos(min($b['open'], $b['close']));
                                $bodyH = max(3, $yBot - $yTop);
                            @endphp

                            @if($idx === 2)
                                <rect x="{{ $cx - 38 }}" y="6" width="76" height="{{ $H - 12 }}" rx="6" fill="rgba(240,185,11,0.06)" stroke="rgba(240,185,11,0.25)" />
                            @elseif($isFc)
                                <line x1="{{ $cx - 67 }}" y1="8" x2="{{ $cx - 67 }}" y2="{{ $H - 10 }}" stroke="#388bfd" stroke-dasharray="4,4" opacity="0.5" />
                                <rect x="{{ $cx - 42 }}" y="6" width="84" height="{{ $H - 12 }}" rx="6" fill="rgba(56,139,253,0.07)" stroke="rgba(56,139,253,0.35)" stroke-dasharray="3,3" />
                            @endif

                            {{-- Фитиль --}}
                            <line x1="{{ $cx }}" y1="{{ $yHigh }}" x2="{{ $cx }}" y2="{{ $yLow }}"
                                  stroke="{{ $color }}" stroke-width="2"
                                  @if($isFc) stroke-dasharray="3,2" opacity="0.85" @endif />

                            {{-- Тело свечи --}}
                            <rect x="{{ $cx - 17 }}" y="{{ $yTop }}" width="34" height="{{ $bodyH }}" rx="2"
                                  fill="{{ $isFc ? 'none' : $color }}"
                                  stroke="{{ $color }}" stroke-width="{{ $isFc ? '2' : '0' }}"
                                  @if($isFc) stroke-dasharray="4,2" @endif />

                            @if($isFc)
                                <rect x="{{ $cx - 17 }}" y="{{ $yTop }}" width="34" height="{{ $bodyH }}" rx="2" fill="{{ $color }}" opacity="0.22" />
                            @endif

                            <text x="{{ $cx }}" y="{{ $H - 8 }}"
                                  fill="{{ $isFc ? '#388bfd' : ($idx === 2 ? '#f0b90b' : '#848d9b') }}"
                                  font-size="11" font-weight="700" text-anchor="middle">
                                {{ $b['label'] }} ({{ $b['time'] }})
                            </text>
                        @endforeach
                    </svg>
                </div>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Свеча</th>
                                <th>Open</th>
                                <th>High</th>
                                <th>Low</th>
                                <th>Close</th>
                                <th>Объём / ATR</th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach($allBars as $idx => $b)
                            @php $isFc = !empty($b['is_forecast']); @endphp
                            <tr style="{{ $isFc ? 'background: rgba(56,139,253,0.09);' : ($idx === 2 ? 'background: rgba(240,185,11,0.07);' : '') }}">
                                <td>
                                    <strong style="{{ $isFc ? 'color: var(--blue);' : '' }}">{{ $b['label'] }}</strong>
                                    <span style="color: var(--muted); font-size: 10px;">{{ $b['time'] }}</span>
                                </td>
                                <td>${{ number_format($b['open'], 1) }}</td>
                                <td>${{ number_format($b['high'], 1) }}</td>
                                <td>${{ number_format($b['low'], 1) }}</td>
                                <td style="color: {{ $b['close'] < $b['open'] ? 'var(--red)' : 'var(--green)' }}; font-weight: 700;">
                                    ${{ number_format($b['close'], 1) }}
                                    @if($isFc && isset($b['chg_pct']))
                                        <span style="font-size: 10px;">({{ $b['chg_pct'] >= 0 ? '+' : '' }}{{ $b['chg_pct'] }}%)</span>
                                    @endif
                                </td>
                                <td>
                                    @if($isFc)
                                        <span style="color: var(--blue); font-size: 11px;">ATR ${{ $b['atr'] ?? '—' }}</span>
                                    @else
                                        <strong>{{ $b['vol'] }}</strong> BTC
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    
    </div>

    {{-- 4. ЭТАП 4: СТАТИСТИКА И СДЕЛКИ С ЧИСТОГО ЛИСТА --}}
    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="label">4️⃣ Чистый PnL</div>
            <div class="val" style="color: {{ $stats['pnl'] >= 0 ? 'var(--green)' : 'var(--red)' }};">
                {{ $stats['pnl'] >= 0 ? '+' : '' }}${{ number_format($stats['pnl'], 2) }}
            </div>
            <div class="hint">Ср. сделка: {{ $stats['avg'] >= 0 ? '+' : '' }}${{ number_format($stats['avg'], 2) }}</div>
        </div>
        <div class="kpi-card">
            <div class="label">Винрейт (Winrate)</div>
            <div class="val">{{ $stats['winrate'] }}%</div>
            <div class="hint">Эталон бэктеста: 84.75%</div>
        </div>
        <div class="kpi-card">
            <div class="label">Закрыто сделок</div>
            <div class="val">{{ $stats['total'] }}</div>
            <div class="hint">
                <span style="color: var(--green);">{{ $stats['wins'] }} плюс</span> /
                <span style="color: var(--red);">{{ $stats['losses'] }} минус</span>
            </div>
        </div>
        <div class="kpi-card">
            <div class="label">Последний тик демона</div>
            <div class="val" style="font-size: 12px; line-height: 1.4; font-weight: 600; color: var(--muted);">
                {{ \Illuminate\Support\Str::limit($daemonStatus['last_line'], 55) }}
            </div>
            <div class="hint">Обновлено: {{ $snapshot['updated_at'] ?? '—' }}</div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="card-title">💼 Журнал сделок</div>
            <div class="card-sub">Последние 15 ордеров</div>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Режим</th>
                        <th>Вход ($)</th>
                        <th>Выход ($)</th>
                        <th>ML Prob</th>
                        <th>Исход</th>
                        <th>PnL ($)</th>
                        <th>Время открытия (UTC)</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($recentTrades as $t)
                    <tr>
                        <td style="color: var(--muted);">#{{ $t['id'] }}</td>
                        <td><strong>{{ strtoupper($t['mode']) }}</strong></td>
                        <td>${{ number_format($t['entry_price'], 2) }}</td>
                        <td>{{ $t['exit_price'] ? '$' . number_format($t['exit_price'], 2) : '—' }}</td>
                        <td>{{ $t['ml_prob'] !== null ? number_format($t['ml_prob'], 4) : '—' }}</td>
                        <td>
                            @if($t['status'] === 'open')
                                <span class="tag-open">В РЫНКЕ</span>
                            @elseif(($t['pnl'] ?? 0) > 0)
                                <span class="tag-win">{{ $t['exit_reason'] }}</span>
                            @else
                                <span class="tag-loss">{{ $t['exit_reason'] }}</span>
                            @endif
                        </td>
                        <td style="font-weight: 700; color: {{ ($t['pnl'] ?? 0) >= 0 ? 'var(--green)' : 'var(--red)' }};">
                            @if($t['pnl'] !== null)
                                {{ $t['pnl'] >= 0 ? '+' : '' }}${{ number_format($t['pnl'], 2) }}
                            @else
                                —
                            @endif
                        </td>
                        <td style="color: var(--muted); font-size: 11px;">{{ $t['opened_at'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 24px; color: var(--muted);">
                            Сделок пока нет — бот ждёт первый сигнал по фильтру EMA5
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>



</div>

<script>
function updateTimer() {
    const now = new Date();
    const min = now.getMinutes();
    const sec = now.getSeconds();
    const remMin = 14 - (min % 15);
    const remSec = 59 - sec;

    const mm = String(remMin).padStart(2, '0');
    const ss = String(remSec).padStart(2, '0');
    const el = document.getElementById('countdown');
    if (el) el.textContent = mm + ':' + ss;

    if (remMin === 0 && remSec === 0) {
        setTimeout(() => location.reload(), 4500);
    }
}
setInterval(updateTimer, 1000);
updateTimer();
</script>
</body>
</html>