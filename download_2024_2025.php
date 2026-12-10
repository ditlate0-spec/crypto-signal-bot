<?php
set_time_limit(0);
ini_set('memory_limit', '2G');

$outDir = __DIR__ . '/backtest_2024_2025';
if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

$startMs = strtotime('2024-01-01 00:00:00 UTC') * 1000;
$endMs   = strtotime('2025-12-31 23:59:59 UTC') * 1000;

$tasks = [
    ['symbol' => 'BTCUSDT', 'interval' => '15m', 'file' => 'history_15m.json'],
    ['symbol' => 'ETHUSDT', 'interval' => '15m', 'file' => 'history_15m_eth.json'],
    ['symbol' => 'BTCUSDT', 'interval' => '1h',  'file' => 'history_1h.json'],
    ['symbol' => 'BTCUSDT', 'interval' => '1d',  'file' => 'history_1d.json'],
];

$endpoints = [
    ['host' => 'data-api.binance.vision', 'path' => '/api/v3/klines'],
    ['host' => 'https://binance.com',         'path' => '/api/v3/klines'],
    ['host' => 'https://binance.com',        'path' => '/fapi/v1/klines'],
];

// Один общий Keep-Alive сокет на всё скачивание (без лишних DNS/SSL рукопожатий)
$ch = curl_init();
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 25,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TCP_KEEPALIVE  => 1,
    CURLOPT_ENCODING       => '',
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
]);

foreach ($tasks as $t) {
    $sym      = $t['symbol'];
    $interval = $t['interval'];
    $outFile  = $outDir . '/' . $t['file'];

    echo "⏳ Скачиваем {$sym} [{$interval}] за 2024–2025 годы...\n";

    $allCandles = [];
    $cursor     = $startMs;
    $reqCount   = 0;
    $epIdx      = 0;

    while ($cursor < $endMs) {
        $ep  = $endpoints[$epIdx % count($endpoints)];
        $url = 'https://' . $ep['host'] . $ep['path']
             . "?symbol={$sym}&interval={$interval}&startTime={$cursor}&endTime={$endMs}&limit=1000";

        curl_setopt($ch, CURLOPT_URL, $url);
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);

        if ($raw === false || $code !== 200) {
            echo "⚠️ [{$ep['host']}] HTTP {$code} ({$err}), переключаем зеркало...\n";
            $epIdx++;
            sleep(1);
            continue;
        }

        $batch = json_decode($raw, true);
        if (!is_array($batch) || empty($batch)) {
            break;
        }

        foreach ($batch as $candle) {
            $allCandles[] = $candle;
        }

        $lastOpenTime = (int)end($batch)[0];
        if ($lastOpenTime <= $cursor) {
            break;
        }
        $cursor = $lastOpenTime + 1;
        $reqCount++;

        if ($reqCount % 15 === 0) {
            echo "   ... загружено " . count($allCandles) . " свечей (до " . gmdate('Y-m-d', (int)($lastOpenTime / 1000)) . " UTC)\n";
        }

        usleep(40000);
    }

    file_put_contents($outFile, json_encode($allCandles));
    echo "✅ Готово: {$t['file']} — " . count($allCandles) . " свечей сохранено.\n\n";
}

curl_close($ch);
echo "🎉 Все 4 файла за 2024–2025 годы готовы в папке: {$outDir}\n";