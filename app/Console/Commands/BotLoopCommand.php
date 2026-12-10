<?php

namespace App\Console\Commands;

use App\Models\AiTradeJournal;
use App\Models\Trade;
use App\Services\BinanceService;
use App\Services\KfBotService;
use App\Services\KfCalculatorService;
use App\Services\TelegramService;
use App\Services\TradingBotService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BotLoopCommand extends Command
{
    protected $signature   = 'bot:loop';
    protected $description = 'Постоянный фоновый цикл торгового бота (стреляет точно на закрытии 15m свечи)';

    // Лимиты времени удержания позиции (1-в-1 как в бектесте)
    private const TIMEOUT_SEC_BY_MODE = [
        '15m' => 8 * 3600,       // 32 свечи * 15м = 8 часов
        '1h'  => 12 * 3600,      // 48 свечей * 15м = 12 часов
        '1d'  => 7 * 24 * 3600,  // 672 свечи * 15м = 7 дней
    ];

    public function handle(
        BinanceService      $binance,
        KfBotService        $kfBot,
        KfCalculatorService $kfCalc,
        TradingBotService   $tradingBot,
        TelegramService     $telegram
    ): int {
        $this->info('🚀 Торговый демон запущен. Прогреваем соединение с Binance...');
        $binance->getPrice('BTCUSDT');
        $binance->getExchangeInfo('BTCUSDT');

        while (true) {
            $now = microtime(true);
            // Вычисляем время следующего закрытия 15-минутки (кратное 900 сек) + 0.5 сек буфер биржи
            $nextSlot = (floor($now / 900) + 1) * 900 + 0.5;
            $sleepUs  = (int)(($nextSlot - $now) * 1_000_000);

            if ($sleepUs > 0) {
                $this->line(sprintf('[%s UTC] Ожидание закрытия свечи (%.1f сек)...', gmdate('H:i:s'), $sleepUs / 1_000_000));
                while (microtime(true) < $nextSlot) {
                    $remUs = (int)(($nextSlot - microtime(true)) * 1_000_000);
                    if ($remUs <= 0) break;
                if ($remUs > 5_000_000) {
                      usleep(5_000_000);
                      // Каждые ~25 сек держим сокет Binance и соединение с БД горячими
                      if (((int)time() % 25) < 5) {
                          $binance->getPrice('BTCUSDT');
                          \Illuminate\Support\Facades\DB::select('SELECT 1');
                      }
                  } else {
                        usleep($remUs);
                    }
                }
            }

            $t0 = microtime(true);
            $this->info('⚡ [' . gmdate('Y-m-d H:i:s') . ' UTC] Запуск цикла проверки!');

    try {
                $tStep0 = microtime(true);
                // 0. Проверяем, не истёк ли таймаут у текущей открытой сделки
                $this->checkTradeTimeouts($binance, $telegram);
                $tStep1 = microtime(true);

                // 0.5. Скачиваем ВСЕ свечи для всех ботов и индикаторов ОДНИМ параллельным пакетом (~0.3 сек)
  $binance->prefetchCandlesBatch([
                 ['BTCUSDT', '1d', 30],
                 ['BTCUSDT', '1h', 4],
                 ['BTCUSDT', '15m', 200],
                 ['ETHUSDT', '15m', 4],
             ]);
                $tStep2 = microtime(true);
  // 1. Считаем и сохраняем коэффициенты обоих ботов в одной транзакции (~20 мс)
              \Illuminate\Support\Facades\DB::transaction(function () use ($kfBot, $kfCalc, &$tStep3) {
                  $kfBot->runAll();
                  $tStep3 = microtime(true);
                  $kfCalc->runAll();
              });
              $tStep4 = microtime(true);

                // 2. Проверяем сигналы, ML и открываем сделку
                $res = $tradingBot->run();
                $tStep5 = microtime(true);

                // 3. Сохраняем живой снимок всех этапов для дашборда
                \Illuminate\Support\Facades\Cache::put('bot_live_snapshot', $tradingBot->getLiveSnapshot(), 1800);
                $tStep6 = microtime(true);

                $ms = round(($tStep6 - $t0) * 1000);
                $timing = sprintf(
                    "⏱ Timeout:%dмс | Batch:%dмс | KfBot:%dмс | KfCalc:%dмс | Trade:%dмс | Snap:%dмс",
                    round(($tStep1 - $tStep0) * 1000),
                    round(($tStep2 - $tStep1) * 1000),
                    round(($tStep3 - $tStep2) * 1000),
                    round(($tStep4 - $tStep3) * 1000),
                    round(($tStep5 - $tStep4) * 1000),
                    round(($tStep6 - $tStep5) * 1000)
                );

                $status = $res['traded'] ? '✅ СДЕЛКА ОТКРЫТА' : ('⏭ ПРОПУСК (' . ($res['reason'] ?? '-') . ')');
                $this->info("🏁 Завершено за {$ms} мс → {$status} | {$timing}");
            } catch (\Throwable $e) {
                Log::error('[BotLoop] Error: ' . $e->getMessage());
                $this->error('Ошибка: ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    /**
     * Закрывает открытые позиции по таймауту (8ч для 15m, 12ч для 1h, 7д для 1d).
     */
    private function checkTradeTimeouts(BinanceService $binance, TelegramService $telegram): void
    {
        $openTrades = Trade::where('status', 'open')
            ->whereNotNull('opened_at')
            ->get();

        foreach ($openTrades as $trade) {
            $mode       = $trade->mode ?? '15m';
            $maxSec     = self::TIMEOUT_SEC_BY_MODE[$mode] ?? (8 * 3600);
            $elapsedSec = now('UTC')->diffInSeconds($trade->opened_at, true);

            if ($elapsedSec < $maxSec) {
                continue;
            }

            $symbol = $trade->symbol ?? 'BTCUSDT';
            $pos    = $binance->getPosition($symbol);

            if (!$pos['success']) {
                Log::warning('[BotLoop] Timeout check: failed to get position', ['error' => $pos['error'] ?? '']);
                continue;
            }

            // Если позиция на бирже уже закрыта (по SL или Trailing) — просто закрываем запись в БД
            if (!$pos['has_position']) {
                $trade->update([
                    'status'    => 'closed',
                    'closed_at' => now('UTC'),
                ]);
                Log::info('[BotLoop] Trade already closed on exchange, synced DB', ['trade_id' => $trade->id]);
                continue;
            }

            $qty = abs((float)$pos['amount']);
            if ($qty <= 0) {
                continue;
            }

            // Закрываем позицию по рынку и снимаем старые SL / Trailing ордера
            $closeRes = $binance->closePosition($symbol, $qty);
            if (!$closeRes['success']) {
                Log::error('[BotLoop] Failed to close timed-out trade', [
                    'trade_id' => $trade->id,
                    'error'    => $closeRes['error'] ?? 'unknown',
                ]);
                $telegram->send("⚠️ Не удалось закрыть сделку #{$trade->id} по таймауту: " . ($closeRes['error'] ?? ''));
                continue;
            }

            $binance->cancelAllAlgoOrders($symbol);

            $exitPrice  = (float)($closeRes['data']['avgPrice'] ?? 0);
            if ($exitPrice <= 0) {
                $priceRes  = $binance->getPrice($symbol);
                $exitPrice = $priceRes['success'] ? (float)$priceRes['price'] : (float)$trade->entry_price;
            }

            $entryPrice = (float)$trade->entry_price;
            $pnlUsd     = ($entryPrice - $exitPrice) * $qty; // для SHORT: вход - выход
            $pnlPct     = $entryPrice > 0 ? round((($entryPrice - $exitPrice) / $entryPrice) * 100, 4) : 0.0;

            $trade->update([
                'status'    => 'closed',
                'closed_at' => now('UTC'),
                'pnl'       => round($pnlUsd, 4),
            ]);

            $journal = AiTradeJournal::where('trade_id', $trade->id)->first();
            if ($journal) {
                $journal->update([
                    'exit_price'       => $exitPrice,
                    'exit_time'        => now('UTC'),
                    'exit_reason'      => 'TIMEOUT',
                    'duration_seconds' => $elapsedSec,
                    'pnl'              => round($pnlUsd, 4),
                    'pnl_pct'          => $pnlPct,
                    'is_win'           => $pnlUsd > 0,
                ]);
            }

            $hours = round($elapsedSec / 3600, 1);
            $sign  = $pnlUsd >= 0 ? '🟢' : '🔴';
            $telegram->send(
                "⏰ <b>ПОЗИЦИЯ ЗАКРЫТА ПО ТАЙМАУТУ ({$mode})</b>\n" .
                "Символ: {$symbol}\n" .
                "В рынке: {$hours} ч\n" .
                "Цена выхода: $" . number_format($exitPrice, 2) . "\n" .
                "{$sign} Расчётный PnL: $" . number_format($pnlUsd, 2) . " ({$pnlPct}%)"
            );

            $this->info("⏰ Закрыта сделка #{$trade->id} ({$mode}) по таймауту ({$hours} ч)");
        }
    }
}