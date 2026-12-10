<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class BinanceService
{
    private string $apiKey;
    private string $secretKey;
    private string $baseUrl;
    private $curlHandle = null;

    public function __construct()
    {
        $this->apiKey    = config('services.binance.key');
        $this->secretKey = config('services.binance.secret');
        $this->baseUrl   = config('services.binance.base_url', 'https://binance.com');
    }

    public function __destruct()
    {
        if ($this->curlHandle !== null) {
            curl_close($this->curlHandle);
            $this->curlHandle = null;
        }
    }

    // ============================================
    // БЫСТРЫЙ HTTP С ПОСТОЯННЫМ KEEP-ALIVE СОКЕТОМ
    // ============================================
    private function fastHttp(string $method, string $url, array $headers = [], ?string $postBody = null): array
    {
        if ($this->curlHandle === null) {
            $this->curlHandle = curl_init();
            curl_setopt_array($this->curlHandle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TCP_KEEPALIVE  => 1,
                CURLOPT_TCP_KEEPIDLE   => 30,
                CURLOPT_TCP_KEEPINTVL  => 15,
                CURLOPT_ENCODING       => '', // gzip/deflate сжатие
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
        }

        curl_setopt($this->curlHandle, CURLOPT_URL, $url);
        curl_setopt($this->curlHandle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($this->curlHandle, CURLOPT_HTTPHEADER, $headers);

        if ($method === 'POST' && $postBody !== null) {
            curl_setopt($this->curlHandle, CURLOPT_POSTFIELDS, $postBody);
        } else {
            curl_setopt($this->curlHandle, CURLOPT_POSTFIELDS, null);
        }

        $raw      = curl_exec($this->curlHandle);
        $httpCode = curl_getinfo($this->curlHandle, CURLINFO_HTTP_CODE);
        $err      = curl_error($this->curlHandle);

        if ($raw === false) {
            curl_close($this->curlHandle);
            $this->curlHandle = null;
            return ['ok' => false, 'error' => $err ?: 'curl_exec failed', 'status' => 0, 'json' => null];
        }

        return [
            'ok'     => true,
            'status' => $httpCode,
            'json'   => json_decode($raw, true),
        ];
    }

    // ============================================
    // БАЗОВЫЙ ЗАПРОС С ПОДПИСЬЮ HMAC SHA256
    // ============================================
    private function request(string $method, string $endpoint, array $params = [], bool $signed = true): array
    {
        if ($signed) {
            $params['timestamp']  = round(microtime(true) * 1000);
            $params['recvWindow'] = 5000;

            $queryString = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            $signature   = hash_hmac('SHA256', $queryString, $this->secretKey);
            $queryString .= '&signature=' . $signature;
        } else {
            $queryString = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }

        $url     = $this->baseUrl . $endpoint;
        $headers = ['X-MBX-APIKEY: ' . $this->apiKey];

        if ($method === 'GET' || $method === 'DELETE') {
            $fullUrl = $queryString !== '' ? ($url . '?' . $queryString) : $url;
            $res     = $this->fastHttp($method, $fullUrl, $headers);
        } else {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $res       = $this->fastHttp('POST', $url, $headers, $queryString);
        }

        if (!$res['ok']) {
            return ['success' => false, 'error' => $res['error']];
        }

        $result   = $res['json'];
        $httpCode = $res['status'];

        $code = $result['code'] ?? 0;
        $allowedCodes = [0, 200, -4046]; // -4046 = "No need to change margin type"

        if ($httpCode !== 200 || ($code !== 0 && !in_array($code, $allowedCodes))) {
            return [
                'success' => false,
                'error'   => $result['msg'] ?? $result['message'] ?? 'Unknown error',
                'code'    => $code ?: $httpCode,
                'raw'     => $result,
            ];
        }

        return ['success' => true, 'data' => $result];
    }

    // ============================================
    // ПУБЛИЧНЫЕ МЕТОДЫ
    // ============================================

    // Текущая цена
    public function getPrice(string $symbol): array
    {
        $result = $this->request('GET', '/fapi/v1/ticker/price', ['symbol' => $symbol], false);
        if (!$result['success']) return $result;
        return ['success' => true, 'price' => (float)$result['data']['price']];
    }

    // Инфо о символе (кэшируем на 24 часа, чтобы не качать 2 МБ на каждой сделке)
    public function getExchangeInfo(string $symbol): array
    {
        $cacheKey = 'binance_exchange_info_' . md5($this->baseUrl . '_' . $symbol);

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $result = $this->request('GET', '/fapi/v1/exchangeInfo', [], false);
        if (!$result['success']) return $result;

        foreach ($result['data']['symbols'] as $s) {
            if ($s['symbol'] === $symbol) {
                $stepSize = 0.001;
                $tickSize = 0.1;
                $minNotional = 5;

                foreach ($s['filters'] as $f) {
                    if ($f['filterType'] === 'LOT_SIZE')      $stepSize    = (float)$f['stepSize'];
                    if ($f['filterType'] === 'PRICE_FILTER')  $tickSize    = (float)$f['tickSize'];
                    if ($f['filterType'] === 'MIN_NOTIONAL')  $minNotional = (float)$f['notional'];
                }

                $info = [
                    'success'     => true,
                    'stepSize'    => $stepSize,
                    'tickSize'    => $tickSize,
                    'minNotional' => $minNotional,
                ];

                Cache::put($cacheKey, $info, 86400);
                return $info;
            }
        }

        return ['success' => false, 'error' => 'Symbol not found'];
    }

    // Проверка позиции
    public function getPosition(string $symbol): array
    {
        $result = $this->request('GET', '/fapi/v2/positionRisk', ['symbol' => $symbol]);
        if (!$result['success']) return $result;

        foreach ($result['data'] as $pos) {
            if ($pos['symbol'] === $symbol) {
                $amt = (float)$pos['positionAmt'];
                return [
                    'success'      => true,
                    'has_position' => ($amt != 0),
                    'amount'       => $amt,
                    'entry_price'  => (float)$pos['entryPrice'],
                    'unrealized'   => (float)$pos['unRealizedProfit'],
                ];
            }
        }

        return ['success' => true, 'has_position' => false];
    }

    // Плечо
    public function setLeverage(string $symbol, int $leverage): array
    {
        return $this->request('POST', '/fapi/v1/leverage', [
            'symbol'   => $symbol,
            'leverage' => $leverage,
        ]);
    }

    // Тип маржи
    public function setMarginType(string $symbol, string $marginType = 'ISOLATED'): array
    {
        return $this->request('POST', '/fapi/v1/marginType', [
            'symbol'     => $symbol,
            'marginType' => $marginType,
        ]);
    }

    // Открыть SHORT
    public function openShort(string $symbol, float $quantity): array
    {
        $order = $this->request('POST', '/fapi/v1/order', [
            'symbol'   => $symbol,
            'side'     => 'SELL',
            'type'     => 'MARKET',
            'quantity' => $quantity,
        ]);

        if (!$order['success']) return $order;

        usleep(200000);

        $orderId = $order['data']['orderId'] ?? null;
        if ($orderId) {
            $fresh = $this->getOrder($symbol, $orderId);
            if ($fresh['success']) return $fresh;
        }

        return $order;
    }

    // Получить ордер по ID
    public function getOrder(string $symbol, int $orderId): array
    {
        return $this->request('GET', '/fapi/v1/order', [
            'symbol'  => $symbol,
            'orderId' => $orderId,
        ]);
    }

    // Закрыть позицию
    public function closePosition(string $symbol, float $quantity): array
    {
        return $this->request('POST', '/fapi/v1/order', [
            'symbol'   => $symbol,
            'side'     => 'BUY',
            'type'     => 'MARKET',
            'quantity' => $quantity,
        ]);
    }

    // SL
    public function setStopLoss(string $symbol, string $triggerPrice): array
    {
        return $this->request('POST', '/fapi/v1/algoOrder', [
            'algoType'      => 'CONDITIONAL',
            'symbol'        => $symbol,
            'side'          => 'BUY',
            'type'          => 'STOP_MARKET',
            'triggerPrice'  => $triggerPrice,
            'closePosition' => 'true',
            'workingType'   => 'MARK_PRICE',
        ]);
    }

    // TP
    public function setTakeProfit(string $symbol, string $triggerPrice): array
    {
        return $this->request('POST', '/fapi/v1/algoOrder', [
            'algoType'      => 'CONDITIONAL',
            'symbol'        => $symbol,
            'side'          => 'BUY',
            'type'          => 'TAKE_PROFIT_MARKET',
            'triggerPrice'  => $triggerPrice,
            'closePosition' => 'true',
            'workingType'   => 'MARK_PRICE',
        ]);
    }

    // Trailing Stop
    public function setTrailingStop(string $symbol, float $quantity, string $activationPrice, float $callbackRate): array
    {
        return $this->request('POST', '/fapi/v1/algoOrder', [
            'algoType'      => 'CONDITIONAL',
            'symbol'        => $symbol,
'side'          => 'BUY',
'type'          => 'TRAILING_STOP_MARKET',
'quantity'      => $quantity,
'activatePrice' => $activationPrice,
'callbackRate'  => $callbackRate,
'workingType'   => 'MARK_PRICE',
]);
}
public function cancelAllAlgoOrders(string $symbol): array
{
return $this->request('DELETE', '/fapi/v1/algoOpenOrders', [
'symbol' => $symbol,
]);
}
// Отменить ВСЕ открытые ордера по символу (обычные + условные + Algo)
public function cancelAllOpenOrders(string $symbol): array
{
return $this->request('DELETE', '/fapi/v1/allOpenOrders', [
'symbol' => $symbol,
]);
}
// Баланс
public function getBalance(): array
{
$result = $this->request('GET', '/fapi/v2/balance');
if (!$result['success']) return $result;
foreach ($result['data'] as $b) {
if ($b['asset'] === 'USDT') {
return ['success' => true, 'balance' => (float)$b['balance']];
}
}
return ['success' => false, 'error' => 'USDT balance not found'];
}
// Свечи с реального Binance (не testnet)
    public function getCandles(string $symbol = 'BTCUSDT', string $interval = '15m', int $limit = 4): array
    {
        $now = time();
        $key = "{$symbol}_{$interval}_{$limit}";
        if (($now - $this->slotCacheTs <= 30) && isset($this->slotCandleCache[$key])) {
            return $this->slotCandleCache[$key];
        }

        // Если запрашивали 4 свечи, а в кэше уже есть 30 или 200 свечей того же ТФ — берём хвост!
        foreach ([30, 200] as $bigLimit) {
            $bigKey = "{$symbol}_{$interval}_{$bigLimit}";
            if (($now - $this->slotCacheTs <= 30) && isset($this->slotCandleCache[$bigKey])) {
                $slice = array_slice($this->slotCandleCache[$bigKey]['data'], -$limit);
                return ['success' => true, 'data' => $slice];
            }
        }

        $endpoints = [
            ['host' => 'api' . '.binance.com',  'path' => '/api/v3/klines'],
            ['host' => 'fapi' . '.binance.com', 'path' => '/fapi/v1/klines'],
            ['host' => 'data-api.binance.vision', 'path' => '/api/v3/klines'],
        ];

        $lastErr = '';
        foreach ($endpoints as $ep) {
            $url = 'https://' . $ep['host'] . $ep['path'] . "?symbol={$symbol}&interval={$interval}&limit={$limit}";
            $res = $this->fastHttp('GET', $url);

            if ($res['ok'] && $res['status'] === 200 && is_array($res['json']) && !empty($res['json'])) {
                return ['success' => true, 'data' => $res['json']];
            }

            $lastErr = $ep['host'] . ' -> ' . ($res['error'] ?? ('HTTP ' . ($res['status'] ?? 0)));
        }

        return ['success' => false, 'error' => $lastErr];
    }

  private array $slotCandleCache = [];
    private int   $slotCacheTs     = 0;
    private       $batchMulti      = null;
    private array $batchHandles    = [];

    /**
     * Прогревает и загружает все нужные свечи параллельно через постоянные Keep-Alive сокеты (~0.3 сек).
     */
    public function prefetchCandlesBatch(array $requests): void
    {
        $now = time();
        if ($now - $this->slotCacheTs > 30) {
            $this->slotCandleCache = [];
            $this->slotCacheTs     = $now;
        }

        if ($this->batchMulti === null) {
            $this->batchMulti = curl_multi_init();
        }

        $apiHost = 'data-api.binance.vision';
        $activeHandles = [];

        foreach ($requests as $req) {
            [$sym, $tf, $limit] = $req;
            $key = "{$sym}_{$tf}_{$limit}";
            if (isset($this->slotCandleCache[$key])) {
                continue;
            }

            if (!isset($this->batchHandles[$key])) {
                $url = "https://{$apiHost}/api/v3/klines?symbol={$sym}&interval={$tf}&limit={$limit}";
                $ch  = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 4,
                    CURLOPT_CONNECTTIMEOUT => 2,
                    CURLOPT_TCP_KEEPALIVE  => 1,
                    CURLOPT_TCP_KEEPIDLE   => 30,
                    CURLOPT_TCP_KEEPINTVL  => 15,
                    CURLOPT_ENCODING       => '',
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                ]);
                $this->batchHandles[$key] = $ch;
            }

            curl_multi_add_handle($this->batchMulti, $this->batchHandles[$key]);
            $activeHandles[$key] = $this->batchHandles[$key];
        }

        if (empty($activeHandles)) {
            return;
        }

        do {
            $status = curl_multi_exec($this->batchMulti, $active);
            if ($active) {
                curl_multi_select($this->batchMulti, 0.5);
            }
        } while ($active && $status == CURLM_OK);

        foreach ($activeHandles as $key => $ch) {
            $raw  = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($raw !== false && $code === 200) {
                $json = json_decode($raw, true);
                if (is_array($json) && !empty($json)) {
                    $this->slotCandleCache[$key] = ['success' => true, 'data' => $json];
                }
            }
            curl_multi_remove_handle($this->batchMulti, $ch);
        }
    }
}