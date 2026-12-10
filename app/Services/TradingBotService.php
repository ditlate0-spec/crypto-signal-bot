<?php

namespace App\Services;

use App\Models\AiTradeJournal;
use App\Models\Oth15m;
use App\Models\Oth1h;
use App\Models\Oth1d;
use App\Models\OldBotSignal15m;
use App\Models\OldBotSignal1h;
use App\Models\OldBotSignal1d;
use App\Models\TelegramSent;
use App\Models\Trade;
use Illuminate\Support\Facades\Log;

class TradingBotService
{
    // ============================================
    // НАСТРОЙКИ
    // ============================================
  private const THRESH_DAY_OTH        = 20;
    private const THRESH_DAY_OLD        = 35;
    private const THRESH_DAY_OLD_STRONG = 85;

    private const THRESH_HOUR_OTH        = 10;
    private const THRESH_HOUR_OLD        = 55;
    private const THRESH_HOUR_OLD_STRONG = 85;

    private const THRESH_BTC_15M_OTH = 30;
    private const THRESH_BTC_15M_OLD = 55;
    private const THRESH_ETH_15M_OTH = 30;
    private const THRESH_ETH_15M_OLD = 70;

    // Фильтры стратегии (из финального бектеста)
    private const DAY_TREND_EMA_PERIOD  = 5;     // Дневной нисходящий тренд по EMA5
    private const MAX_WICK_BOUNCE_PCT   = 0.50;  // Макс. нижний фитиль c3 (%)
    private const MIN_BODY_DROP_PCT     = 0.05;  // Мин. красное тело свечи c3 (%)
    private const MIN_VOL_15M_BTC       = 120.0; // Мин. объём c3 для режима 15m (BTC)

    private const MARGIN     = 100;
    private const SL_PERCENT = 1.0;

    private const LEVERAGE_BY_MODE = [
        '15m' => 50,
        '1h'  => 45,
        '1d'  => 45,
    ];

    private const TRAIL_PARAMS = [
        '15m' => ['activate' => 0.30, 'callback' => 0.12],
        '1h'  => ['activate' => 0.40, 'callback' => 0.20],
        '1d'  => ['activate' => 0.80, 'callback' => 0.50],
    ];

    // Анти-перекрытие: пауза между сделками одного режима (в сек)
    private const MODE_COOLDOWN_SEC = [
        '15m' => 105 * 60,     // текущий час + весь следующий час (~2 часа)
        '1h'  => 2 * 60 * 60,  // не входить в текущий и следующий час
        '1d'  => 48 * 60 * 60, // не входить в текущий и следующий день
    ];

    private const MODEL_THRESHOLD = 0.80;

    private const RSI_PROB_MIN = 0.82;
    private const RSI_PROB_MAX = 0.85;
    private const TRADE_SYMBOL = 'BTCUSDT';

    private ?array $history15mCache = null;

    public function __construct(
        private BinanceService    $binance,
        private TelegramService   $telegram,
        private ModelService      $model,
        private FearGreedService  $fearGreed,
        private NewsService       $news,
        private IndicatorsService $indicators,
    ) {}

    // ============================================
    // ПРОВЕРКА СИГНАЛА (без открытия сделки)
    // ============================================
 public function checkSignal(?array $kfOverride = null): array
    {
        $kf = $kfOverride ?? $this->loadKfData();
        $verdict = $this->buildVerdict($kf);

        Log::info('[TradingBot] verdict: ' . strip_tags($verdict['text']));

        $result = [
            'verdict'     => $verdict,
            'kf'          => $kf,
            'candles'     => null,
            'modelResult' => null,
            'prob'        => null,
            'ml_accept'   => false,
            'check_rsi'   => false,
            'indicators'  => null,
            'rsi_accept'  => false,
            'approved'    => false,
            'source'      => 'skip',
            'reason'      => null,
        ];

        // 0. ПЕРВОЕ И ГЛАВНОЕ УСЛОВИЕ: ДНЕВНОЙ ШОРТ-ТРЕНД (EMA5)
        if (!$this->isDailyShortTrend()) {
            $result['reason'] = 'no_daily_short_trend';
            Log::info('[TradingBot] SKIP: daily trend is not SHORT (EMA' . self::DAY_TREND_EMA_PERIOD . ')');
            return $result;
        }

        if (!$verdict['enter']) {
            $result['reason'] = 'no_bot_signal';
            return $result;
        }

        $candles = $this->fetchCandles();
        if (!$candles) {
            $result['reason'] = 'no_candles';
            return $result;
        }
        $result['candles'] = $candles;

        // 1. ФИЛЬТРЫ ТРЕТЬЕЙ ЗАКРЫТОЙ СВЕЧИ c3 И ОБЪЁМА ДЛЯ 15m
        $c3       = $candles['candles'][2];
        $c3Open   = (float)$c3[1];
        $c3Low    = (float)$c3[3];
        $c3Close  = (float)$c3[4];
        $c3Vol    = (float)$c3[5];
        $mode     = $verdict['mode'] ?? '15m';

        if ($c3Low > 0 && (($c3Close - $c3Low) / $c3Low) * 100 > self::MAX_WICK_BOUNCE_PCT) {
            $result['reason'] = 'c3_long_lower_wick';
            Log::info('[TradingBot] SKIP: c3 lower wick bounce > ' . self::MAX_WICK_BOUNCE_PCT . '%');
            return $result;
        }

        if ($c3Open > 0 && (($c3Open - $c3Close) / $c3Open) * 100 < self::MIN_BODY_DROP_PCT) {
            $result['reason'] = 'c3_weak_or_green_body';
            Log::info('[TradingBot] SKIP: c3 body drop < ' . self::MIN_BODY_DROP_PCT . '%');
            return $result;
        }

        if ($mode === '15m' && $c3Vol <= self::MIN_VOL_15M_BTC) {
            $result['reason'] = 'c3_low_volume_15m';
            Log::info("[TradingBot] SKIP: 15m c3 volume {$c3Vol} <= " . self::MIN_VOL_15M_BTC);
            return $result;
        }
        $modelResult = $this->askModel($candles, $kf);
        if (!$modelResult) {
            $result['reason'] = 'no_model';
            return $result;
        }
        $result['modelResult'] = $modelResult;

        $prob      = (float)$modelResult['probability_tp'];
        $ml_accept = $prob >= self::MODEL_THRESHOLD;

        $result['prob']      = $prob;
        $result['ml_accept'] = $ml_accept;

        $check_rsi = (!$ml_accept && $prob >= self::RSI_PROB_MIN && $prob < self::RSI_PROB_MAX);
        $result['check_rsi'] = $check_rsi;

        $rsi_accept = false;
        if ($check_rsi) {
            $h15 = $this->loadHistory15m();
            $idx = $this->getCurrentIdx();

            if (!empty($h15) && $idx >= 50) {
                $rsi_data   = $this->indicators->check($h15, $idx);
                $rsi_accept = ($rsi_data['decision'] ?? 'SKIP') === 'TAKE';

                $result['indicators'] = $rsi_data;

                Log::info('[TradingBot] RSI check', [
                    'rsi'      => $rsi_data['rsi'] ?? null,
                    'cum5'     => $rsi_data['cum5'] ?? null,
                    'bb_pct_b' => $rsi_data['bb_pct_b'] ?? null,
                    'decision' => $rsi_data['decision'] ?? 'SKIP',
                ]);
            } else {
                Log::warning('[TradingBot] RSI skipped: no history or idx too small', [
                    'h15_count' => count($h15),
                    'idx'       => $idx,
                ]);
            }
        }

        $result['rsi_accept'] = $rsi_accept;
        $result['approved']   = ($ml_accept || $rsi_accept);
        $result['source']     = $ml_accept ? 'ml' : ($rsi_accept ? 'rsi' : 'skip');

        if (!$result['approved']) {
            $result['reason'] = 'rejected';
        }

        return $result;
    }

    // ============================================
    // ГЛАВНЫЙ МЕТОД
    // ============================================
 public function run(): array
    {
        $check = $this->checkSignal();
        $verdict = $check['verdict'];

        $fearGreed  = null;
        $cryptoNews = null;

        if (!$check['approved'] && $check['reason'] !== 'rejected') {
            return [
                'verdict' => $verdict,
                'traded'  => false,
                'reason'  => $check['reason'],
            ];
        }

        $candleTs   = floor(time() / 900) * 900;
        $candleTime = gmdate('Y-m-d H:i', $candleTs);
        $signalHash = md5('trade_' . $candleTime);

        if (TelegramSent::alreadySent($signalHash)) {
            Log::info('[TradingBot] already traded this candle: ' . $candleTime);
            return ['verdict' => $verdict, 'traded' => false, 'reason' => 'already_traded'];
        }

 $prob    = $check['prob'] ?? null;
      $source  = $check['source'];
      $probPct = $prob !== null ? round($prob * 100, 1) : 0;

      if (!$check['approved']) {
          TelegramSent::markSent($signalHash);
          if ($check['candles']) {
              $this->sendModelCheck(
                  $probPct,
                  false,
                  $check['candles']['entry_price'],
                  $check['candles']['signal_time']
              );
          }
          Log::info("[TradingBot] SKIP: ml_prob={$prob}, source={$source}");
          return [
              'verdict' => $verdict,
              'traded'  => false,
              'reason'  => 'rejected',
              'prob'    => $prob,
              'source'  => $source,
          ];
      }

      $mode   = $check['verdict']['mode'] ?? '15m';
      $c4Pred = $check['modelResult']['c4_pred'] ?? null;
      $trade  = $this->openTrade($check['candles'], $prob, $mode, $c4Pred);

      if ($check['candles']) {
          $this->sendModelCheck(
              $probPct,
              true,
              $check['candles']['entry_price'],
              $check['candles']['signal_time']
          );
      }
        if (!$trade['success']) {
            $this->telegram->send("❌ Ошибка открытия сделки: " . ($trade['error'] ?? 'unknown'));
            return [
                'verdict' => $verdict,
                'traded'  => false,
                'reason'  => 'trade_failed',
                'error'   => $trade['error'] ?? null,
            ];
        }

        try {
            $tradeModel = Trade::where('symbol', self::TRADE_SYMBOL)
                ->where('status', 'open')
                ->orderByDesc('opened_at')
                ->first();

            AiTradeJournal::create([
                'trade_id'    => $tradeModel?->id,
                'symbol'      => self::TRADE_SYMBOL,
                'side'        => 'SHORT',
                'entry_price' => $trade['entry_price'],
                'entry_time'  => now('UTC'),
                'quantity'    => $trade['quantity'],
                'leverage'    => $trade['leverage'] ?? 50,
                'sl_price'    => (float)$trade['sl'],
                'tp_price'    => (float)$trade['tp'],

                'kf_btc_1d'   => $check['kf']['kf']['BTCUSDT']['1d']  ?? null,
                'kf_btc_1h'   => $check['kf']['kf']['BTCUSDT']['1h']  ?? null,
                'kf_btc_15m'  => $check['kf']['kf']['BTCUSDT']['15m'] ?? null,
                'kf_eth_1d'   => $check['kf']['kf']['ETHUSDT']['1d']  ?? null,
                'kf_eth_1h'   => $check['kf']['kf']['ETHUSDT']['1h']  ?? null,
                'kf_eth_15m'  => $check['kf']['kf']['ETHUSDT']['15m'] ?? null,

                'old_btc_1d'  => $check['kf']['old']['BTCUSDT']['1d']  ?? null,
                'old_btc_1h'  => $check['kf']['old']['BTCUSDT']['1h']  ?? null,
                'old_btc_15m' => $check['kf']['old']['BTCUSDT']['15m'] ?? null,
                'old_eth_1d'  => $check['kf']['old']['ETHUSDT']['1d']  ?? null,
                'old_eth_1h'  => $check['kf']['old']['ETHUSDT']['1h']  ?? null,
                'old_eth_15m' => $check['kf']['old']['ETHUSDT']['15m'] ?? null,

                'ml_probability' => $prob,
                'ml_threshold'   => self::MODEL_THRESHOLD,
                'ml_features'    => $check['modelResult']['features'] ?? null,

                'fear_greed_index' => $fearGreed['value']                ?? null,
                'fear_greed_label' => $fearGreed['value_classification'] ?? null,

                'news_positive'  => $cryptoNews['positive_count'] ?? 0,
                'news_negative'  => $cryptoNews['negative_count'] ?? 0,
                'news_neutral'   => $cryptoNews['neutral_count']  ?? 0,
                'news_headlines' => $cryptoNews['headlines']      ?? null,
                'news_sentiment' => $cryptoNews['sentiment']      ?? null,

                'verdict_text' => strip_tags($verdict['text']),
            ]);

            Log::info('[TradingBot] ai_trade_journal created', [
                'trade_id' => $tradeModel?->id,
                'prob'     => $prob,
                'source'   => $source,
            ]);
        } catch (\Throwable $e) {
            Log::error('[TradingBot] failed to write ai_trade_journal: ' . $e->getMessage());
        }

        TelegramSent::markSent($signalHash);

        return [
            'verdict' => $verdict,
            'traded'  => true,
            'prob'    => $prob,
            'source'  => $source,
            'trade'   => $trade,
        ];
    }

    // ============================================
    // ЗАГРУЗКА KF-ДАННЫХ ИЗ БД
    // ============================================
    private function loadKfData(): array
    {
        $symbols = ['BTCUSDT', 'ETHUSDT'];
        $tfs     = ['1d', '1h', '15m'];

        $result = ['kf' => [], 'old' => []];

        foreach ($symbols as $sym) {
            foreach ($tfs as $tf) {
                $result['kf'][$sym][$tf]  = $this->getLastKf($sym, $tf);
                $result['old'][$sym][$tf] = $this->getLastOldBotKf($sym, $tf);
            }
        }

        return $result;
    }

    private function getLastKf(string $symbol, string $tf): float
    {
        $model = match ($tf) {
            '1d'  => Oth1d::class,
            '1h'  => Oth1h::class,
            '15m' => Oth15m::class,
        };

        $maxAge = match ($tf) {
            '1d'  => now()->subDays(2),
            '1h'  => now()->subHours(3),
            '15m' => now()->subMinutes(45),
        };

        $row = $model::where('Nazvanie', $symbol)
            ->where('data', '>=', $maxAge)
            ->orderBy('data', 'desc')
            ->first();

        return $row ? (float)$row->kf : 0.0;
    }

    private function getLastOldBotKf(string $symbol, string $tf): float
    {
        $model = match ($tf) {
            '1d'  => OldBotSignal1d::class,
            '1h'  => OldBotSignal1h::class,
            '15m' => OldBotSignal15m::class,
        };

        $maxAge = match ($tf) {
            '1d'  => now()->subDays(2),
            '1h'  => now()->subHours(3),
            '15m' => now()->subMinutes(45),
        };

        $row = $model::where('symbol', $symbol)
            ->where('created_at', '>=', $maxAge)
            ->orderBy('created_at', 'desc')
            ->first();

        return $row ? (float)$row->kf : 0.0;
    }

    // ============================================
    // ЛОГИКА ВХОДА — КАСКАД (как в backtest_ML.php)
    // ============================================
    private function buildVerdict(array $data): array
    {
        $kf  = $data['kf'];
        $old = $data['old'];

        $btcDayStrong  = ($kf['BTCUSDT']['1d'] > self::THRESH_DAY_OTH && $old['BTCUSDT']['1d'] > self::THRESH_DAY_OLD);
        $btcHourStrong = ($kf['BTCUSDT']['1h'] > self::THRESH_HOUR_OTH && $old['BTCUSDT']['1h'] > self::THRESH_HOUR_OLD);

        $btc15Ready = ($kf['BTCUSDT']['15m'] > self::THRESH_BTC_15M_OTH && $old['BTCUSDT']['15m'] > self::THRESH_BTC_15M_OLD);
        $eth15Ready = ($kf['ETHUSDT']['15m'] > self::THRESH_ETH_15M_OTH && $old['ETHUSDT']['15m'] > self::THRESH_ETH_15M_OLD);
        $trigger15mReady = ($btc15Ready && $eth15Ready);

    $oldDayKf  = (float)($old['BTCUSDT']['1d'] ?? 0);
        $oldHourKf = (float)($old['BTCUSDT']['1h'] ?? 0);

        // В реале бот запускается на закрытии свечи:
        // для 1h это первые 15 минут часа (minute < 15), для 1d — 00:00..00:14 UTC
        $curHourUtc = (int)gmdate('H');
        $curMinUtc  = (int)gmdate('i');
        $isHourClose = ($curMinUtc < 15);
        $isDayClose  = ($curHourUtc === 0 && $curMinUtc < 15);

        $enter = false;
        $text  = '';
        $mode  = 'skip';

        if ($btcDayStrong) {
            if ($oldDayKf > self::THRESH_DAY_OLD_STRONG && $isDayClose) {
                // День очень сильный → 1d
                $text = "🚀 <b>ВХОД РАЗРЕШЕН: ТОРГУЕМ ПО ДНЮ!</b>\n(oldBot 1D = {$oldDayKf} > " . self::THRESH_DAY_OLD_STRONG . ")";
                $enter = true;
                $mode  = '1d';

            } elseif ($oldDayKf >= self::THRESH_DAY_OLD) {
                // День средний [35, 85] → смотрим час
                if ($btcHourStrong) {
                    if ($oldHourKf > self::THRESH_HOUR_OLD_STRONG && $isHourClose) {
                        // Час очень сильный → 1h
                        $text = "🚀 <b>ВХОД РАЗРЕШЕН: ТОРГУЕМ НА 1H!</b>\n(oldBot 1D = {$oldDayKf}, oldBot 1H = {$oldHourKf} > " . self::THRESH_HOUR_OLD_STRONG . ")";
                        $enter = true;
                        $mode  = '1h';
                    } else {
                        // Час средний [55, 65] → 15m
                        if ($trigger15mReady) {
                            $text = "⚡️ <b>ВХОД РАЗРЕШЕН: ТОРГУЕМ НА 15M!</b>\n(oldBot 1D = {$oldDayKf}, час средний, 15m готовы)";
                            $enter = true;
                            $mode  = '15m';
                        } else {
                            $text = "⏸ <b>ЗАБОР</b>\n(oldBot 1D = {$oldDayKf}, час средний, 15m не готовы)";
                        }
                    }
                } else {
                    // Час слабый → 15m
                    if ($trigger15mReady) {
                        $text = "⚡️ <b>ВХОД РАЗРЕШЕН: ТОРГУЕМ НА 15M!</b>\n(oldBot 1D = {$oldDayKf}, час слабый, 15m готовы)";
                        $enter = true;
                        $mode  = '15m';
                    } else {
                        $text = "⏸ <b>ЗАБОР</b>\n(oldBot 1D = {$oldDayKf}, час слабый, 15m не готовы)";
                    }
                }
            } else {
                // День слабый (<45) → нет сигнала
                $text = "❌ НЕ ТОРГУЕМ\n(oldBot 1D = {$oldDayKf} < " . self::THRESH_DAY_OLD . ")";
            }

        } elseif ($btcHourStrong && $trigger15mReady) {
            // День слабый, но час + 15m совпали → 15m
            $text = "⚡️ <b>ВХОД РАЗРЕШЕН: СКАЛЬПИНГ 15M!</b>\n(час + 15m подтвердили)";
            $enter = true;
            $mode  = '15m';

        } else {
            $text = "❌ НЕ ТОРГУЕМ\n(день слабый, час или 15m не подтвердили)";
        }

        return ['enter' => $enter, 'text' => $text, 'mode' => $mode];
    }

private function fetchCandles(): ?array
    {
        $res = $this->binance->getCandles('BTCUSDT', '15m', 4);
        if (!$res['success'] || count($res['data']) < 4) {
            return null;
        }

        $k  = $res['data'];
        // $k[3] — текущая незакрытая свеча, поэтому берём 3 закрытые:, [1], [2]
        $c1 = $k[0];
        $c2 = $k[1];
        $c3 = $k[2];

        return [
            'candles'     => [$c1, $c2, $c3],
            'entry_price' => (float)$c3[4],
            'signal_time' => gmdate('Y-m-d H:i:s', (int)($c3[0] / 1000)),
        ];
    }

    private function isDailyShortTrend(): bool
    {
        // Запрашиваем 30 дневных свечей для точного прогрева EMA5 (последняя свеча — текущий незакрытый день)
        $res = $this->binance->getCandles(self::TRADE_SYMBOL, '1d', 30);
        if (!$res['success'] || count($res['data']) < self::DAY_TREND_EMA_PERIOD + 2) {
            Log::warning('[TradingBot] Failed to fetch 1d candles for EMA trend check');
            return false;
        }

        $candles = $res['data'];
        // Отбрасываем последнюю текущую незакрытую дневную свечу
        array_pop($candles);

        $period = self::DAY_TREND_EMA_PERIOD;
        $k      = 2 / ($period + 1);
        $ema    = [];

        foreach ($candles as $idx => $dc) {
            $close = (float)$dc[4];
            $ema[$idx] = ($idx === 0) ? $close : ($close * $k + $ema[$idx - 1] * (1 - $k));
        }

        $lastIdx       = count($candles) - 1;
        $lastDayClose  = (float)$candles[$lastIdx][4];

        return ($lastDayClose < $ema[$lastIdx] && $ema[$lastIdx] < $ema[$lastIdx - 1]);
    }

    private function loadHistory15m(): array
    {
        if ($this->history15mCache !== null) {
            return $this->history15mCache;
        }

        $res = $this->binance->getCandles('BTCUSDT', '15m', 200);
        if (!$res['success'] || empty($res['data'])) {
            Log::warning('[TradingBot] history_15m not available');
            $this->history15mCache = [];
            return [];
        }

        $this->history15mCache = $res['data'];
        return $this->history15mCache;
    }

    private function getCurrentIdx(): int
    {
        $h15 = $this->loadHistory15m();
        if (empty($h15)) return -1;
        return count($h15) - 2;
    }

    private function askModel(array $candles, array $kfData): ?array
    {
        $kfForModel = [
            'kf'             => $kfData['old']['BTCUSDT']['15m'],
            'kf_btc_15m_oth' => $kfData['kf']['BTCUSDT']['15m'],
            'kf_eth_15m_oth' => $kfData['kf']['ETHUSDT']['15m'],
            'kf_eth_15m_old' => $kfData['old']['ETHUSDT']['15m'],
            'kf_btc_1h_oth'  => $kfData['kf']['BTCUSDT']['1h'],
            'kf_btc_1h_old'  => $kfData['old']['BTCUSDT']['1h'],
            'kf_btc_1d_oth'  => $kfData['kf']['BTCUSDT']['1d'],
            'kf_btc_1d_old'  => $kfData['old']['BTCUSDT']['1d'],
        ];

        return $this->model->predict(
            $candles['candles'],
            $candles['entry_price'],
            $candles['signal_time'],
            $kfForModel
        );
    }

    private function sendModelCheck(float $probPct, bool $approved, float $entryPrice, string $signalTime): void
    {
        $emoji  = $approved ? '✅' : '❌';
        $status = $approved ? 'ВХОД РАЗРЕШЁН' : 'ПРОПУСК (низкая вероятность)';

        $this->telegram->send(
            "$emoji <b>ПРОВЕРКА МОДЕЛИ</b>\n" .
            "Вероятность TP: <b>{$probPct}%</b>\n" .
            "Порог: " . self::MODEL_THRESHOLD . "\n" .
            "Решение: <b>{$status}</b>\n" .
            "Цена: $" . number_format($entryPrice, 2) . "\n" .
            "Свеча: {$signalTime}"
        );
    }

      private function openTrade(array $candles, float $prob, string $mode = '15m', ?array $c4Pred = null): array
    {
        $symbol   = self::TRADE_SYMBOL;
        $leverage = self::LEVERAGE_BY_MODE[$mode] ?? 50;

        $posCheck = $this->binance->getPosition($symbol);
        if (!$posCheck['success']) {
            return ['success' => false, 'error' => 'position check failed: ' . $posCheck['error']];
        }
        if ($posCheck['has_position']) {
            Log::info('[TradingBot] Position already open, skip new trade');
            return ['success' => false, 'error' => 'Позиция уже открыта. Новая не нужна.'];
        }

// ==== АНТИ-ПЕРЕКРЫТИЕ (по времени открытия последней сделки, как в бектесте) ====
        $cooldownSec = self::MODE_COOLDOWN_SEC[$mode] ?? 0;
        if ($cooldownSec > 0) {
            $modesToCheck = match ($mode) {
                '1d'  => ['1d'],
                '1h'  => ['1d', '1h'],
                '15m' => ['1d', '1h', '15m'],
                default => [$mode],
            };

            $lastTrade = Trade::where('symbol', $symbol)
                ->whereIn('mode', $modesToCheck)
                ->whereNotNull('opened_at')
                ->orderByDesc('opened_at')
                ->first();

            if ($lastTrade) {
                $elapsed = now('UTC')->diffInSeconds($lastTrade->opened_at, true);
                if ($elapsed < $cooldownSec) {
                    $wait = $cooldownSec - $elapsed;
                    $mins = round($wait / 60);
                    Log::info('[TradingBot] anti-overlap blocked', [
                        'mode'      => $mode,
                        'last_mode' => $lastTrade->mode,
                        'opened_at' => $lastTrade->opened_at,
                        'elapsed_s' => $elapsed,
                        'cooldown'  => $cooldownSec,
                    ]);
                    return [
                        'success' => false,
                        'error'   => "Анти-перекрытие: сделка ({$lastTrade->mode}) открыта {$elapsed}с назад, ждать ещё {$mins} мин",
                    ];
                }
            }
        }
 $trailParams        = self::TRAIL_PARAMS[$mode] ?? self::TRAIL_PARAMS['15m'];
        $trailCallbackRate  = $trailParams['callback'];

        // Триггер безубытка = предсказанный низ 4-й свечи (low_pct), не меньше 0.15%
        $predLowPct = (is_array($c4Pred) && isset($c4Pred['low_pct'])) ? abs((float)$c4Pred['low_pct']) : 0.20;
        $beDropPct  = max(0.15, $predLowPct);

        $executorUrl = rtrim(env('EXECUTOR_URL', 'http://executor:8080'), '/') . '/execute';
        $idempKey    = 'trade_' . $symbol . '_' . $candles['signal_time'];

        try {
            $execResp = \Illuminate\Support\Facades\Http::timeout(20)->post($executorUrl, [
                'symbol'                 => $symbol,
                'margin'                 => (float)self::MARGIN,
                'leverage'               => (int)$leverage,
                'sl_percent'             => (float)self::SL_PERCENT,
                'trail_activate_percent' => (float)$trailParams['activate'],
                'trail_callback_rate'    => (float)$trailCallbackRate,
                'idempotency_key'        => $idempKey,
                'be_trigger_percent'     => round($beDropPct, 4),
            ]);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'executor unreachable: ' . $e->getMessage()];
        }

        $execJson = $execResp->json();
        if (!$execResp->successful() || ($execJson['status'] ?? '') !== 'ok' || empty($execJson['result'])) {
            return ['success' => false, 'error' => 'executor error: ' . ($execJson['error'] ?? $execResp->body())];
        }

        $resData            = $execJson['result'];
        $entryPrice         = (float)$resData['entry_price'];
        $quantity           = (float)$resData['quantity'];
        $slPrice            = (string)$resData['sl_price'];
        $trailActivatePrice = (string)$resData['trail_activation_price'];
  $tradeModel = Trade::create([
          'symbol'      => $symbol,
          'side'        => 'SHORT',
          'entry_price' => $entryPrice,
          'quantity'    => $quantity,
          'leverage'    => $leverage,
          'stop_loss'   => (float)$slPrice,
          'take_profit' => (float)$trailActivatePrice,
          'status'      => 'open',
          'opened_at'   => now('UTC'),
          'mode'        => $mode,
      ]);

  $beTrigger = round($entryPrice * (1 - $beDropPct / 100.0), 2);
      $beSl      = round($entryPrice * (1 - 0.11 / 100.0), 2);

      \Illuminate\Support\Facades\Cache::put("trade_be_{$tradeModel->id}", [
          'trigger'  => $beTrigger,
          'be_sl'    => $beSl,
          'trail_px' => $trailActivatePrice,
          'trail_cb' => $trailCallbackRate,
          'done'     => false,
      ], 86400 * 8);

        $probPct = round($prob * 100, 1);
        $modeLabel = match($mode) {
            '1d'  => 'ПО ДНЮ',
            '1h'  => 'НА 1 ЧАС',
            '15m' => 'НА 15 МИН',
            default => $mode,
        };

        $this->telegram->send(
            "✅ <b>ШОРТ ОТКРЫТ ({$modeLabel})</b>\n" .
            "Символ: {$symbol}\n" .
            "Модель: <b>{$probPct}%</b> вероятность TP\n" .
            "Цена входа: $" . number_format($entryPrice, 2) . "\n" .
            "Количество: {$quantity} BTC\n" .
            "Плечо: {$leverage}x\n" .
            "SL: $" . number_format((float)$slPrice, 2) . " (+" . self::SL_PERCENT . "%)\n" .
            "Trailing: активация $" . number_format((float)$trailActivatePrice, 2) .
            " (-" . $trailParams['activate'] . "%), откат " . $trailCallbackRate . "%"
        );

        return [
            'success'     => true,
            'entry_price' => $entryPrice,
            'quantity'    => $quantity,
            'sl'          => $slPrice,
            'tp'          => $trailActivatePrice,
            'mode'        => $mode,
            'leverage'    => $leverage,
        ];
    }
     // ============================================
    // ЖИВОЙ СНИМОК ВСЕХ ЭТАПОВ ДЛЯ ДАШБОРДА
    // ============================================
    public function getLiveSnapshot(?array $kfOverride = null): array
    {
        $kf      = $kfOverride ?? $this->loadKfData();
        $verdict = $this->buildVerdict($kf);

        // 1. Глобальный дневной тренд (EMA5)
        $trendShort = $this->isDailyShortTrend();

        // 2. Свечи и параметры c3
        $candles = $this->fetchCandles();
        $c3Info  = ['ok' => false, 'wick' => null, 'body' => null, 'vol' => null, 'time' => null];
        $mlProb  = null;
        $mlDec   = null;
        $rsiVal  = null;
        $rsiDec  = null;

        if ($candles) {
            $c3   = $candles['candles'][2];
            $o    = (float)$c3[1];
            $l    = (float)$c3[3];
            $c    = (float)$c3[4];
            $v    = (float)$c3[5];
            $wick = $l > 0 ? round((($c - $l) / $l) * 100, 3) : 0.0;
            $body = $o > 0 ? round((($o - $c) / $o) * 100, 3) : 0.0;

  $bars = [];
            foreach ($candles['candles'] as $idx => $bar) {
                $bars[] = [
                    'label' => 'c' . ($idx + 1),
                    'time'  => gmdate('H:i', (int)($bar[0] / 1000)),
                    'open'  => (float)$bar[1],
                    'high'  => (float)$bar[2],
                    'low'   => (float)$bar[3],
                    'close' => (float)$bar[4],
                    'vol'   => round((float)$bar[5], 1),
                ];
            }

            $c3Info = [
                'ok'   => true,
                'wick' => $wick,
                'body' => $body,
                'vol'  => round($v, 1),
                'time' => $candles['signal_time'],
                'bars' => $bars,
            ];

 // 3. Всегда запрашиваем у Python прогноз 4-й свечи (c4_regressor) и ML-оценку
            $modelResult = $this->askModel($candles, $kf);
            $isSignalContext = ($verdict['enter'] && $c < $o);

            if ($isSignalContext && $modelResult && isset($modelResult['probability_tp'])) {
                $mlProb = (float)$modelResult['probability_tp'];
                $mlDec  = $mlProb >= self::MODEL_THRESHOLD ? 'TAKE' : 'SKIP';
            } else {
                $mlProb = null;
                $mlDec  = 'ЖДЁМ СИГНАЛ';
            }

 // 4. Онлайн-расчёт RSI(7) (только при активном шорт-контексте, чтобы не тормозить снимок)
            if ($isSignalContext) {
                $h15 = $this->loadHistory15m();
                $idx = $this->getCurrentIdx();
                if (!empty($h15) && $idx >= 50) {
                    $rsiData = $this->indicators->check($h15, $idx);
                    $rsiVal  = $rsiData['rsi'] ?? null;
                    $rsiDec  = $rsiData['decision'] ?? 'SKIP';
                }
            }

            // 5. Прогноз следующей свечи c4* рисуем ВСЕГДА через обученную c4_regressor.pkl
            if (true) {
              $fOpen = $c;
              $c4p   = $modelResult['c4_pred'] ?? null;

              if (is_array($c4p) && isset($c4p['close_pct'], $c4p['low_pct'], $c4p['high_pct'])) {
                  $fClose = round($fOpen * (1 + (float)$c4p['close_pct'] / 100.0), 2);
                  $fLow   = round($fOpen * (1 + (float)$c4p['low_pct'] / 100.0), 2);
                  $fHigh  = round($fOpen * (1 + (float)$c4p['high_pct'] / 100.0), 2);
              } else {
                  $fClose = round($fOpen * 0.9975, 2);
                  $fHigh  = round($fOpen * 1.0010, 2);
                  $fLow   = round($fOpen * 0.9955, 2);
              }

              $nextTs = (int)($c3[0] / 1000) + 900;
              $c3Info['forecast'] = [
                  'label'   => 'c4*',
                  'time'    => gmdate('H:i', $nextTs),
                  'open'    => $fOpen,
                  'high'    => max($fOpen, $fClose, $fHigh),
                  'low'     => min($fOpen, $fClose, $fLow),
                  'close'   => $fClose,
                  'atr'     => round(abs($fHigh - $fLow), 1),
                  'chg_pct' => $fOpen > 0 ? round((($fClose - $fOpen) / $fOpen) * 100, 3) : 0.0,
              ];
          }
        }

        return [
            'updated_at'  => gmdate('Y-m-d H:i:s') . ' UTC',
            'trend_short' => $trendShort,
            'verdict'     => $verdict,
            'c3'          => $c3Info,
            'ml_prob'     => $mlProb,
            'ml_dec'      => $mlDec,
            'rsi'         => $rsiVal,
            'rsi_dec'     => $rsiDec,
        ];
    }
}