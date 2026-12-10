<?php
ob_implicit_flush(true);
if (ob_get_level()) ob_end_flush();

set_time_limit(0);
ini_set('memory_limit', '4G');

$PYTHON_BIN       = PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
$PREDICT_SCRIPT   = __DIR__ . '/predict_one.py';
$INDICATOR_SCRIPT = __DIR__ . '/check_indicators.php';
$ML_TMP_DIR       = __DIR__ . '/ml_tmp';
$ML_TIMEOUT_SEC   = 30;

// Пути к истории (2025–2026)
$history_15m_btc_file = __DIR__ . '/history_15m.json';
$history_15m_eth_file = __DIR__ . '/history_15m_eth.json';
$history_1h_file      = __DIR__ . '/history_1h.json';
$history_1d_file      = __DIR__ . '/history_1d.json';

// Пороги каскада
$THRESH_DAY_OTH        = 20;
$THRESH_DAY_OLD        = 35;
$THRESH_DAY_OLD_STRONG = 85;

$THRESH_HOUR_OTH        = 10;
$THRESH_HOUR_OLD        = 55;
$THRESH_HOUR_OLD_STRONG = 85;

$THRESH_BTC_15M_OTH = 30;
$THRESH_BTC_15M_OLD = 55;
$THRESH_ETH_15M_OTH = 30;
$THRESH_ETH_15M_OLD = 70;

$DAY_START_HOUR = 0;

// Дневной тренд
$USE_DAY_TREND_FILTER = true;
$DAY_TREND_EMA_PERIOD = 5;

// Фильтры, ML и трейлинг
$USE_ML_FILTER       = true;
$ML_ACCEPT_THRESHOLD = 0.80;
$RSI_PROB_MIN        = 0.82;
$RSI_PROB_MAX        = 0.85;
$MAX_WICK_BOUNCE_PCT = 0.5;

$TRAIL_PARAMS = [
    '15m' => ['activate' => 0.30, 'callback' => 0.12],
    '1h'  => ['activate' => 0.40, 'callback' => 0.20],
    '1d'  => ['activate' => 0.80, 'callback' => 0.50],
];

$LEVERAGE = [
    '1d'  => 45,
    '1h'  => 45,
    '15m' => 50,
];

$SL_PCT          = 1.0;
$DEPOSIT_USD     = 500.0;
$STAKE_PCT       = 100.0;
$FEE_ROUND_TAKER = 0.10;
$FEE_ROUND_MAKER = 0.04;

$MAX_CANDLES_BY_MODE = [
    '15m' => 32,
    '1h'  => 48,
    '1d'  => 672,
];

if (!is_dir($ML_TMP_DIR)) @mkdir($ML_TMP_DIR, 0777, true);

$ANALYZE_FILE = __DIR__ . '/ml_signals_log.csv';
$analyze_fp   = fopen($ANALYZE_FILE, 'w');
fputcsv($analyze_fp, [
    'signal_time', 'entry_price', 'mode', 'result', 'candles',
    'pnl_price_pct', 'leverage', 'pnl_lev_pct', 'net_usd_taker',
    'ml_prob', 'ml_decision', 'rsi', 'rsi_decision', 'final_action', 'source',
]);

foreach ([$history_15m_btc_file, $history_15m_eth_file, $history_1h_file, $history_1d_file, $PREDICT_SCRIPT] as $f) {
    if (!file_exists($f)) die("❌ Не найден: $f\n");
}

$h15_btc = json_decode(file_get_contents($history_15m_btc_file), true);
$h15_eth = json_decode(file_get_contents($history_15m_eth_file), true);
$h1h     = json_decode(file_get_contents($history_1h_file), true);
$h1d     = json_decode(file_get_contents($history_1d_file), true);

function fmtTs($ts_ms) { return gmdate('Y-m-d H:i', (int)($ts_ms / 1000)); }

$common_start = max((int)$h15_btc[0][0], (int)$h15_eth[0][0]);
$common_end   = min((int)end($h15_btc)[0], (int)end($h15_eth)[0]);

$h15_btc = array_values(array_filter($h15_btc, fn($c) => $c[0] >= $common_start && $c[0] <= $common_end));
$h15_eth = array_values(array_filter($h15_eth, fn($c) => $c[0] >= $common_start && $c[0] <= $common_end));
$N       = count($h15_btc);

function calcKF_oth_1d($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3){
    $PrIzm1=(($c2-$c1)/$c1)*100; $PrIzm2=(($c3-$c2)/$c2)*100;
    $PrOb1 =(($o2-$o1)/$o1)*100; $PrOb2 =(($o3-$o2)/$o2)*100;
    $lov1  =(($m1-$c1)/$c1)*100; $lov2  =(($m2-$c2)/$c2)*100; $lov3=(($m3-$c3)/$c3)*100;
    $KF=0;
    if($c1>$c2){
        if($lov2<-3)$KF=0; else if($lov2<-4)$KF=0;
        else{
            if($PrOb1>12){ if($PrIzm1<0.001)$KF=8; else if($PrIzm1<0.1)$KF=4; else $KF=0; }
            else if($PrOb1>25)$KF=45; else if($PrOb1<10)$KF=20; else $KF=18;
        }
        if($c2>$c3){
            if($lov3<-20)$KF+=5; else if($lov3<-4)$KF+=5;
            else{
                if($PrOb2>10)$KF+=65; else if($PrOb2<18)$KF+=40; else $KF+=8;
                if($PrOb2>15){
                    if($PrIzm2<-6)$KF=0;
                    else{ if($lov1<-1.5)$KF-=10; if($lov2<-1.5)$KF-=10; if($lov3<-1.5)$KF-=15; }
                } else {
                    if($lov1<-8)$KF-=40; else if($lov1<-7)$KF-=35; else if($lov1<-6)$KF-=30;
                    else if($lov1<-5)$KF-=25; else if($lov1<-4)$KF-=20;
                    else{
                        if($lov2<-8)$KF-=40; else if($lov2<-7)$KF-=35; else if($lov2<-6)$KF-=30;
                        else if($lov2<-5)$KF-=25; else if($lov2<-4)$KF-=20;
                    }
                }
            }
        }
    }
    return $KF;
}

function calcKF_old_1d($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3){
    return calcKF_oth_1d($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3);
}

function calcKF_oth_1h($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3){
    $PrIzm1=(($c2-$c1)/$c1)*100;$PrIzm2=(($c3-$c2)/$c2)*100;
    $PrOb1=(($o2-$o1)/$o1)*100;$PrOb2=(($o3-$o2)/$o2)*100;
    $lov1=(($m1-$c1)/$c1)*100;$lov2=(($m2-$c2)/$c2)*100;$lov3=(($m3-$c3)/$c3)*100;
    $KF=0;
    if($c1>$c2){
        if($lov2<-3)$KF=0; else if($lov2<0)$KF=0;
        else{
            if($PrOb1>150){ if($PrIzm1<3)$KF=10; else if($PrIzm1<5)$KF=5; else $KF=0; }
            else if($PrOb1>25)$KF=50; else if($PrOb1<10)$KF=20; else $KF=35;
        }
        if($c2>$c3){
            if($lov3<-1.5)$KF+=5; else if($lov3<-1)$KF+=5;
            else{
                if($PrOb2>35)$KF+=40; else if($PrOb2<-20)$KF+=35;
                else if($PrOb2<0)$KF+=15; else if($PrOb2<20)$KF+=35; else $KF+=45;
                if($PrOb2>20){
                    if($PrIzm2<-2){} else { if($lov1<-1)$KF-=10; if($lov2<-1)$KF-=10; if($lov3<-1)$KF-=20; }
                } else {
                    if($lov1<-5)$KF-=40; else if($lov1<-4)$KF-=35; else if($lov1<-3)$KF-=30;
                    else if($lov1<-2)$KF-=25; else if($lov1<-1)$KF-=20;
                    else{
                        if($lov2<-5)$KF-=40; else if($lov2<-4)$KF-=35; else if($lov2<-3)$KF-=30;
                        else if($lov2<-2)$KF-=25; else if($lov2<-1)$KF-=20;
                    }
                }
            }
        }
    }
    return $KF;
}

function calcKF_old_1h($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3){
    $PrIzm1=(($c2-$c1)/$c1)*100;$PrIzm2=(($c3-$c2)/$c2)*100;
    $PrOb1=(($o2-$o1)/$o1)*100;$PrOb2=(($o3-$o2)/$o2)*100;
    $lov1=(($m1-$c1)/$c1)*100;$lov2=(($m2-$c2)/$c2)*100;$lov3=(($m3-$c3)/$c3)*100;
    $KF=0;
    if($c1>$c2){
        if($lov2<-1.5)$KF=0; else if($lov2<-1)$KF=0;
        else{
            if($PrOb1>130){ if($PrIzm1<3)$KF=10; else if($PrIzm1<7)$KF=5; else $KF=0; }
            else if($PrOb1>25)$KF=45; else if($PrOb1<10)$KF=20; else $KF=35;
        }
        if(-0.1<$PrIzm1 && $PrIzm1<0)$KF=0; else if(-0.2<$PrIzm1 && $PrIzm1<0)$KF=5;
        if($c2>$c3){
            if($lov3<-1.5)$KF+=5; else if($lov3<-1)$KF+=5;
            else{
                if($PrOb2>30)$KF+=55; else if($PrOb2<-20)$KF+=5;
                else if($PrOb2<0)$KF+=15; else if($PrOb2<15)$KF+=35; else $KF+=45;
                if($PrOb2>25){
                    if($PrIzm2<-2){} else { if($lov1<-1)$KF-=10; if($lov2<-1)$KF-=10; if($lov3<-1)$KF-=20; }
                } else {
                    if($lov1<-5)$KF-=40; else if($lov1<-4)$KF-=35; else if($lov1<-3)$KF-=30;
                    else if($lov1<-2)$KF-=25; else if($lov1<-1)$KF-=20;
                    else{
                        if($lov2<-5)$KF-=40; else if($lov2<-4)$KF-=35; else if($lov2<-3)$KF-=30;
                        else if($lov2<-2)$KF-=25; else if($lov2<-1)$KF-=20;
                    }
                }
            }
        }
    }
    return $KF;
}

function calcKF_oth_15m($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3){
    $PrIzm1=(($c2-$c1)/$c1)*100;$PrIzm2=(($c3-$c2)/$c2)*100;
    $PrOb1=(($o2-$o1)/$o1)*100;$PrOb2=(($o3-$o2)/$o2)*100;
    $lov1=(($m1-$c1)/$c1)*100;$lov2=(($m2-$c2)/$c2)*100;$lov3=(($m3-$c3)/$c3)*100;
    $KF=0;
    if($c1>$c2){
        if($lov2<-2.5)$KF=0; else if($lov2<-0.4)$KF=0;
        else{
            if($PrOb1>70){ if($PrIzm1<-0.3)$KF=10; else if($PrIzm1<-0.9)$KF=5; else $KF=0; }
            else if($PrOb1>15)$KF=70; else if($PrOb1<0)$KF=30; else $KF=8;
        }
        if(-0.02<$PrIzm1 && $PrIzm1<0)$KF=0; else if(-0.04<$PrIzm1 && $PrIzm1<0)$KF=10;
        if($c2>$c3){
            if($lov3<-1.2)$KF+=5; else if($lov3<-0.6)$KF+=5;
            else{
                if($PrOb2>40){ $KF+=20; if($PrIzm2<-0.13)$KF+=15; }
                else if($PrOb2<-20)$KF+=35; else if($PrOb2<0)$KF+=40;
                else if($PrOb2<15)$KF+=45; else $KF+=45;
                if($PrOb2>45){
                    if($PrIzm2<-0.5)$KF=0;
                    else{ if($lov1<-0.3)$KF-=15; if($lov2<-0.3)$KF-=20; if($lov3<-0.3)$KF-=30; }
                } else {
                    if($lov1<-0.5)$KF-=40; else if($lov1<-0.4)$KF-=35; else if($lov1<-0.3)$KF-=30;
                    else if($lov1<-0.25)$KF-=25; else if($lov1<-0.2)$KF-=20;
                    else{
                        if($lov2<-0.5)$KF-=40; else if($lov2<-0.4)$KF-=35; else if($lov2<-0.3)$KF-=30;
                        else if($lov2<-0.25)$KF-=25; else if($lov2<-0.2)$KF-=20;
                    }
                }
            }
        }
    }
    return $KF;
}

function calcKF_old_15m($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3){
    $PrIzm1=(($c2-$c1)/$c1)*100;$PrIzm2=(($c3-$c2)/$c2)*100;
    $PrOb1=(($o2-$o1)/$o1)*100;$PrOb2=(($o3-$o2)/$o2)*100;
    $lov1=(($m1-$c1)/$c1)*100;$lov2=(($m2-$c2)/$c2)*100;$lov3=(($m3-$c3)/$c3)*100;
    $KF=0;
    if($c1>$c2){
        if($lov2<-0.40)$KF=0; else if($lov2<-0.30)$KF=0;
        else{
            if($PrOb1>80){ if($PrIzm1<-0.1)$KF=7; else if($PrIzm1<-0.2)$KF=3; else $KF=0; }
            else if($PrOb1>15)$KF=55; else if($PrOb1<0)$KF=30; else $KF=7;
        }
        if(-0.02<$PrIzm1 && $PrIzm1<0)$KF=0; else if(-0.04<$PrIzm1 && $PrIzm1<0)$KF=10;
        if($c2>$c3){
            if($lov3<-0.4)$KF+=5; else if($lov3<-0.26)$KF+=5;
            else{
                if($PrOb2>30){ $KF+=22; if($PrIzm2<-0.13)$KF+=15; }
                else if($PrOb2<-20)$KF+=40; else if($PrOb2<0)$KF+=37;
                else if($PrOb2<15)$KF+=50; else $KF+=50;
                if($PrOb2>25){
                    if($PrIzm2<-0.5){} else { if($lov1<-0.18)$KF-=15; if($lov2<-0.18)$KF-=20; if($lov3<-0.18)$KF-=30; }
                    } else {
if($lov1<-0.5)$KF-=40; else if($lov1<-0.4)$KF-=35; else if($lov1<-0.3)$KF-=30;
else if($lov1<-0.25)$KF-=25; else if($lov1<-0.2)$KF-=20;
else{
if($lov2<-0.5)$KF-=40; else if($lov2<-0.4)$KF-=35; else if($lov2<-0.3)$KF-=30;
else if($lov2<-0.25)$KF-=25; else if($lov2<-0.2)$KF-=20;
}
}
}
}
}
return $KF;
}
function findCandleAt($history, $ts_ms) {
$lo = 0; $hi = count($history) - 1; $found = -1;
while ($lo <= $hi) {
$mid = (int)(($lo + $hi) / 2);
if ($history[$mid][0] <= $ts_ms) { $found = $mid; $lo = $mid + 1; }
else { $hi = $mid - 1; }
}
return $found;
}
function modeBucketId($ts_ms, $mode, $dayStartHour = 0) {
$sec = intval($ts_ms / 1000);
if ($mode === '1d') return intdiv($sec - $dayStartHour * 3600, 86400);
if ($mode === '1h') return intdiv($sec, 3600);
return intdiv($sec, 900);
}
function modeWindowEndTs($ts_ms, $mode, $dayStartHour = 0) {
$dt = new DateTime('@' . intval($ts_ms / 1000));
$dt->setTimezone(new DateTimeZone('UTC'));
if ($mode === '1d') {
$hour = (int)$dt->format('H');
if ($hour >= $dayStartHour) $dt->modify('+1 day')->setTime($dayStartHour, 0, 0)->modify('-1 second');
else $dt->setTime($dayStartHour, 0, 0)->modify('-1 second');
} elseif ($mode === '1h') {
$dt->setTime((int)$dt->format('H'), 59, 59);
} else {
$m = (int)$dt->format('i');
$m = $m - ($m % 15) + 14;
$dt->setTime((int)$dt->format('H'), $m, 59);
}
return $dt->getTimestamp() * 1000;
}
function simulateShortHybridBeC4($h15, $start_idx, $entry_price, $sl_pct, $be_trigger_price, $activate_pct, $callback_pct, $max_candles) {
$sl_price         = $entry_price * (1 + $sl_pct / 100);
$activation_price = $entry_price * (1 - $activate_pct / 100);
$be_stop_price    = $entry_price * (1 - 0.11 / 100);
$last  = count($h15);
$limit = min($start_idx + $max_candles, $last - 1);
$be_active       = false;
$trailing_active = false;
$best_low        = null;
for ($i = $start_idx; $i <= $limit; $i++) {
$low  = (float)$h15[$i][3];
$high = (float)$h15[$i][2];
$current_sl = $be_active ? $be_stop_price : $sl_price;
if ($high >= $current_sl) {
$pnl = (($entry_price - $current_sl) / $entry_price) * 100;
return ['result' => $be_active ? 'BE_C4' : 'SL', 'pnl_pct' => $pnl, 'candles' => $i - $start_idx];
}
if (!$be_active && $low <= $be_trigger_price) {
$be_active = true;
}
if (!$trailing_active && $low <= $activation_price) {
$trailing_active = true;
$best_low = $low;
}
if ($trailing_active) {
if ($low < $best_low) $best_low = $low;
$stop_price = $best_low * (1 + $callback_pct / 100);
if ($high >= $stop_price) {
$pnl = (($entry_price - $stop_price) / $entry_price) * 100;
return ['result' => 'TRAIL', 'pnl_pct' => $pnl, 'candles' => $i - $start_idx];
}
}
}
$close  = (float)$h15[$limit][4];
$change = (($entry_price - $close) / $entry_price) * 100;
return ['result' => 'TIMEOUT', 'pnl_pct' => $change, 'candles' => $limit - $start_idx];
}
function packCandle($c) {
return ['open' => (float)$c[1], 'high' => (float)$c[2], 'low' => (float)$c[3], 'close' => (float)$c[4], 'vol' => (float)$c[5]];
}
function calcRsiLocal($h15, $idx, $period = 7) {
if ($idx < $period) return null;
$gains = 0.0; $losses = 0.0;
for ($k = $idx - $period + 1; $k <= $idx; $k++) {
$change = (float)$h15[$k][4] - (float)$h15[$k - 1][4];
if ($change > 0) $gains += $change;
else $losses += abs($change);
}
$avgGain = $gains / $period;
$avgLoss = $losses / $period;
if ($avgLoss == 0.0) return 100.0;
return round(100.0 - (100.0 / (1.0 + $avgGain / $avgLoss)), 2);
}
function callPredictor($python_bin, $script, $tmp_dir, $payload, $timeout_sec) {
$uniq     = getmypid() . '' . uniqid();
$in_path  = $tmp_dir . '/ml_in'  . $uniq . '.json';
$out_path = $tmp_dir . '/ml_out_' . $uniq . '.json';
file_put_contents($in_path, json_encode($payload, JSON_UNESCAPED_UNICODE));
$cmd = escapeshellarg($python_bin) . ' ' . escapeshellarg($script) . ' '
. escapeshellarg($in_path) . ' ' . escapeshellarg($out_path) . ' 2>&1';
shell_exec($cmd);
$raw = file_exists($out_path) ? file_get_contents($out_path) : '';
@unlink($in_path);
@unlink($out_path);
$res = json_decode($raw, true);
return is_array($res) ? $res : null;
}
// Предрасчёт KF
$btc_15m_oth_arr     = array_fill(0, $N, 0.0);
$btc_15m_old_arr     = array_fill(0, $N, 0.0);
$eth_15m_oth_arr     = array_fill(0, $N, 0.0);
$eth_15m_old_arr     = array_fill(0, $N, 0.0);
$btc_1h_oth_arr      = array_fill(0, $N, 0.0);
$btc_1h_old_arr      = array_fill(0, $N, 0.0);
$btc_1d_oth_arr      = array_fill(0, $N, 0.0);
$btc_1d_old_arr      = array_fill(0, $N, 0.0);
$btc_day_short_trend = array_fill(0, $N, false);
$d1_ema = [];
$k_ema  = 2 / ($DAY_TREND_EMA_PERIOD + 1);
foreach ($h1d as $idx => $dc) {
$close_d      = (float)$dc[4];
$d1_ema[$idx] = ($idx === 0) ? $close_d : ($close_d * $k_ema + $d1_ema[$idx - 1] * (1 - $k_ema));
}
for ($i = 2; $i < $N; $i++) {
$c1 = $h15_btc[$i - 2]; $c2 = $h15_btc[$i - 1]; $c3 = $h15_btc[$i];
$btc_15m_oth_arr[$i] = calcKF_oth_15m((float)$c1[4],(float)$c2[4],(float)$c3[4],(float)$c1[5],(float)$c2[5],(float)$c3[5],(float)$c1[3],(float)$c2[3],(float)$c3[3]);
$btc_15m_old_arr[$i] = calcKF_old_15m((float)$c1[4],(float)$c2[4],(float)$c3[4],(float)$c1[5],(float)$c2[5],(float)$c3[5],(float)$c1[3],(float)$c2[3],(float)$c3[3]);
$ts_close = (int)$h15_btc[$i][0] + 900000;
$idx_eth = findCandleAt($h15_eth, $ts_close - 900000);
if ($idx_eth >= 2) {
$e1 = $h15_eth[$idx_eth - 2]; $e2 = $h15_eth[$idx_eth - 1]; $e3 = $h15_eth[$idx_eth];
$eth_15m_oth_arr[$i] = calcKF_oth_15m((float)$e1[4],(float)$e2[4],(float)$e3[4],(float)$e1[5],(float)$e2[5],(float)$e3[5],(float)$e1[3],(float)$e2[3],(float)$e3[3]);
$eth_15m_old_arr[$i] = calcKF_old_15m((float)$e1[4],(float)$e2[4],(float)$e3[4],(float)$e1[5],(float)$e2[5],(float)$e3[5],(float)$e1[3],(float)$e2[3],(float)$e3[3]);
}
$idx_1h = findCandleAt($h1h, $ts_close - 3600000);
if ($idx_1h >= 2) {
$h1c1 = $h1h[$idx_1h - 2]; $h1c2 = $h1h[$idx_1h - 1]; $h1c3 = $h1h[$idx_1h];
$btc_1h_oth_arr[$i] = calcKF_oth_1h((float)$h1c1[4],(float)$h1c2[4],(float)$h1c3[4],(float)$h1c1[5],(float)$h1c2[5],(float)$h1c3[5],(float)$h1c1[3],(float)$h1c2[3],(float)$h1c3[3]);
$btc_1h_old_arr[$i] = calcKF_old_1h((float)$h1c1[4],(float)$h1c2[4],(float)$h1c3[4],(float)$h1c1[5],(float)$h1c2[5],(float)$h1c3[5],(float)$h1c1[3],(float)$h1c2[3],(float)$h1c3[3]);
}
$idx_1d = findCandleAt($h1d, $ts_close - 86400000);
if ($idx_1d >= 2) {
$d1 = $h1d[$idx_1d - 2]; $d2 = $h1d[$idx_1d - 1]; $d3 = $h1d[$idx_1d];
$btc_1d_oth_arr[$i] = calcKF_oth_1d((float)$d1[4],(float)$d2[4],(float)$d3[4],(float)$d1[5],(float)$d2[5],(float)$d3[5],(float)$d1[3],(float)$d2[3],(float)$d3[3]);
$btc_1d_old_arr[$i] = calcKF_old_1d((float)$d1[4],(float)$d2[4],(float)$d3[4],(float)$d1[5],(float)$d2[5],(float)$d3[5],(float)$d1[3],(float)$d2[3],(float)$d3[3]);
if ($idx_1d >= $DAY_TREND_EMA_PERIOD) {
$btc_day_short_trend[$i] = ((float)$d3[4] < $d1_ema[$idx_1d] && $d1_ema[$idx_1d] < $d1_ema[$idx_1d - 1]);
}
}
}
// Пакетный предрасчёт ML
$ml_batch_map  = [];
$batch_payload = [];
$batch_keys    = [];
for ($i = 2; $i < $N - 2; $i++) {
if ($USE_DAY_TREND_FILTER && !$btc_day_short_trend[$i]) continue;
$btc_day_strong    = ($btc_1d_oth_arr[$i] > $THRESH_DAY_OTH && $btc_1d_old_arr[$i] > $THRESH_DAY_OLD);
$btc_hour_strong   = ($btc_1h_oth_arr[$i] > $THRESH_HOUR_OTH && $btc_1h_old_arr[$i] > $THRESH_HOUR_OLD);
$trigger_15m_ready = ($btc_15m_oth_arr[$i] > $THRESH_BTC_15M_OTH && $btc_15m_old_arr[$i] > $THRESH_BTC_15M_OLD
&& $eth_15m_oth_arr[$i] > $THRESH_ETH_15M_OTH && $eth_15m_old_arr[$i] > $THRESH_ETH_15M_OLD);
$close_sec     = (int)(((int)$h15_btc[$i][0] + 900000) / 1000);
$is_hour_close = ($close_sec % 3600 === 0);
$is_day_close  = (($close_sec - $DAY_START_HOUR * 3600) % 86400 === 0);
$enter = false; $mode = null;
if ($btc_day_strong) {
if ($btc_1d_old_arr[$i] > $THRESH_DAY_OLD_STRONG && $is_day_close) { $enter = true; $mode = '1d'; }
elseif ($btc_1d_old_arr[$i] >= $THRESH_DAY_OLD) {
if ($btc_hour_strong && $btc_1h_old_arr[$i] > $THRESH_HOUR_OLD_STRONG && $is_hour_close) { $enter = true; $mode = '1h'; }
elseif ($trigger_15m_ready) { $enter = true; $mode = '15m'; }
}
} elseif ($btc_hour_strong && $trigger_15m_ready) { $enter = true; $mode = '15m'; }
if (!$enter) continue;
$c3_o = (float)$h15_btc[$i][1]; $c3_l = (float)$h15_btc[$i][3]; $c3_c = (float)$h15_btc[$i][4];
if ($c3_l > 0 && (($c3_c - $c3_l) / $c3_l) * 100 > $MAX_WICK_BOUNCE_PCT) continue;
if ($c3_o > 0 && (($c3_o - $c3_c) / $c3_o) * 100 < 0.05) continue;
if ($mode === '15m' && (float)$h15_btc[$i][5] <= 120.0) continue;
$t_str           = gmdate('Y-m-d H:i:s', (int)($h15_btc[$i][0] / 1000));
$batch_keys[]    = $t_str;
$batch_payload[] = [
'signal_time' => $t_str,
'entry_price' => (float)$h15_btc[$i + 1][1],
'candles'     => [packCandle($h15_btc[$i - 2]), packCandle($h15_btc[$i - 1]), packCandle($h15_btc[$i])],
'kf_data'     => [
'kf_btc_15m_oth' => $btc_15m_oth_arr[$i], 'kf_btc_15m_old' => $btc_15m_old_arr[$i],
'kf_eth_15m_oth' => $eth_15m_oth_arr[$i], 'kf_eth_15m_old' => $eth_15m_old_arr[$i],
'kf_btc_1h_oth'  => $btc_1h_oth_arr[$i],  'kf_btc_1h_old'  => $btc_1h_old_arr[$i],
'kf_btc_1d_oth'  => $btc_1d_oth_arr[$i],  'kf_btc_1d_old'  => $btc_1d_old_arr[$i],
],
];
}
if (!empty($batch_payload)) {
$batch_res = callPredictor($PYTHON_BIN, $PREDICT_SCRIPT, $ML_TMP_DIR, $batch_payload, 120);
if (is_array($batch_res)) {
foreach ($batch_keys as $k_idx => $k_time) {
$ml_batch_map[$k_time] = $batch_res[$k_idx] ?? null;
}
}
}
// Основной прогон и печать ровной таблицы сделок
$t_start        = microtime(true);
$trade_num      = 0;
$pure_trail_cnt = 0;
$be_c4_count    = 0;
$sl_count       = 0;
$timeout_count  = 0;
$sum_pnl_lev    = 0.0;
$by_mode = [
'1d'  => ['n' => 0, 'pnl_lev' => 0.0, 'wins' => 0, 'sl' => 0],
'1h'  => ['n' => 0, 'pnl_lev' => 0.0, 'wins' => 0, 'sl' => 0],
'15m' => ['n' => 0, 'pnl_lev' => 0.0, 'wins' => 0, 'sl' => 0],
];
$block_until_1d = 0; $block_until_1h = 0; $block_until_15m = 0;
$last_bucket_1d = null; $last_bucket_1h = null; $last_bucket_15m = null;
$win_usd_list  = [];
$loss_usd_list = [];
$equity_taker  = $DEPOSIT_USD;
$peak_equity   = $DEPOSIT_USD;
$max_dd_usd    = 0.0;
$max_dd_pct    = 0.0;
$monthly_stats = [];
echo "\n";
echo str_repeat("─", 118) . "\n";
echo " №  | Дата и время (UTC)   | ТФ  | Плечо | ML prob | Выход    | Движ. цены | Доход с плечом | Чистыми (рынок)\n";
echo str_repeat("─", 118) . "\n";
for ($i = 2; $i < $N - 2; $i++) {
if ($USE_DAY_TREND_FILTER && !$btc_day_short_trend[$i]) continue;
$blocked_all    = ($i <= $block_until_1d);
$blocked_1h_15m = ($i <= $block_until_1h);
$blocked_15m    = ($i <= $block_until_15m);
$btc_day_strong    = ($btc_1d_oth_arr[$i] > $THRESH_DAY_OTH && $btc_1d_old_arr[$i] > $THRESH_DAY_OLD);
$btc_hour_strong   = ($btc_1h_oth_arr[$i] > $THRESH_HOUR_OTH && $btc_1h_old_arr[$i] > $THRESH_HOUR_OLD);
$trigger_15m_ready = ($btc_15m_oth_arr[$i] > $THRESH_BTC_15M_OTH && $btc_15m_old_arr[$i] > $THRESH_BTC_15M_OLD
&& $eth_15m_oth_arr[$i] > $THRESH_ETH_15M_OTH && $eth_15m_old_arr[$i] > $THRESH_ETH_15M_OLD);
$close_sec     = (int)(((int)$h15_btc[$i][0] + 900000) / 1000);
$is_hour_close = ($close_sec % 3600 === 0);
$is_day_close  = (($close_sec - $DAY_START_HOUR * 3600) % 86400 === 0);
$enter = false; $mode = null;
if ($btc_day_strong) {
if ($btc_1d_old_arr[$i] > $THRESH_DAY_OLD_STRONG && $is_day_close) { $enter = true; $mode = '1d'; }
elseif ($btc_1d_old_arr[$i] >= $THRESH_DAY_OLD) {
if ($btc_hour_strong && $btc_1h_old_arr[$i] > $THRESH_HOUR_OLD_STRONG && $is_hour_close) { $enter = true; $mode = '1h'; }
elseif ($trigger_15m_ready) { $enter = true; $mode = '15m'; }
}
} elseif ($btc_hour_strong && $trigger_15m_ready) { $enter = true; $mode = '15m'; }
if (!$enter) continue;
$c3_open  = (float)$h15_btc[$i][1];
$c3_low   = (float)$h15_btc[$i][3];
$c3_close = (float)$h15_btc[$i][4];
if ($c3_low > 0 && (($c3_close - $c3_low) / $c3_low) * 100 > $MAX_WICK_BOUNCE_PCT) continue;
if ($c3_open > 0 && (($c3_open - $c3_close) / $c3_open) * 100 < 0.05) continue;
if ($mode === '15m' && (float)$h15_btc[$i][5] <= 120.0) continue;
$signal_ts_ms = (int)$h15_btc[$i][0];
if ($blocked_all) continue;
if ($mode === '1h' && $blocked_1h_15m) continue;
if ($mode === '15m' && ($blocked_1h_15m || $blocked_15m)) continue;
$bucket = modeBucketId($signal_ts_ms, $mode, $DAY_START_HOUR);
if ($mode === '1d' && $last_bucket_1d !== null && $bucket === $last_bucket_1d + 1) continue;
if ($mode === '1h' && $last_bucket_1h !== null && $bucket === $last_bucket_1h + 1) continue;
if ($mode === '15m' && $last_bucket_15m !== null && $bucket === $last_bucket_15m + 1) continue;
$entry_idx = $i + 1;
if ($entry_idx >= $N - 1) break;
$entry_price     = (float)$h15_btc[$entry_idx][1];
$signal_time_str = gmdate('Y-m-d H:i:s', (int)($h15_btc[$i][0] / 1000));
$ml_res     = $ml_batch_map[$signal_time_str] ?? null;
$ml_prob    = $ml_res['probability_tp'] ?? null;
$ml_dec     = $ml_res['decision'] ?? 'ERR';
$ml_accept  = ($ml_prob !== null && $ml_prob >= $ML_ACCEPT_THRESHOLD);
$rsi_accept = false;
$rsi        = null;
$rsi_dec    = '-';
if (!$ml_accept && $ml_prob !== null && $ml_prob >= $RSI_PROB_MIN && $ml_prob < $RSI_PROB_MAX && $i >= 50) {
$rsi = calcRsiLocal($h15_btc, $i, 7);
if ($rsi !== null && $rsi > 15) { $rsi_dec = 'TAKE'; $rsi_accept = true; }
else { $rsi_dec = 'SKIP'; }
}
if (!$ml_accept && !$rsi_accept) continue;
$source = $ml_accept ? 'ml' : 'rsi';
$tp_params        = $TRAIL_PARAMS[$mode];
$max_candles_mode = $MAX_CANDLES_BY_MODE[$mode];
$c4p              = $ml_res['c4_pred'] ?? null;
$predLowPct       = (is_array($c4p) && isset($c4p['low_pct'])) ? abs((float)$c4p['low_pct']) : 0.20;
$beTrigger        = $entry_price * (1 - max(0.15, $predLowPct) / 100.0);
$sim = simulateShortHybridBeC4(
$h15_btc, $entry_idx, $entry_price, $SL_PCT, $beTrigger,
$tp_params['activate'], $tp_params['callback'], $max_candles_mode
);
$lev     = $LEVERAGE[$mode];
$pnl_lev = $sim['pnl_pct'] * $lev;
$window_end_ts = ($mode === '15m')
? modeWindowEndTs($signal_ts_ms, '1h', $DAY_START_HOUR) + 3600000
: modeWindowEndTs($signal_ts_ms, $mode, $DAY_START_HOUR);
$window_end_idx = $entry_idx;
while ($window_end_idx + 1 < $N && $h15_btc[$window_end_idx + 1][0] <= $window_end_ts) {
$window_end_idx++;
}
if ($mode === '1d') {
$block_until_1d = max($block_until_1d, $window_end_idx);
$block_until_1h = max($block_until_1h, $window_end_idx);
$block_until_15m = max($block_until_15m, $window_end_idx);
$last_bucket_1d = $bucket;
} elseif ($mode === '1h') {
$block_until_1h = max($block_until_1h, $window_end_idx);
$block_until_15m = max($block_until_15m, $window_end_idx);
$last_bucket_1h = $bucket;
} else {
$block_until_15m = max($block_until_15m, $window_end_idx);
$last_bucket_15m = $bucket;
}
if ($sim['result'] === 'TRAIL')      $pure_trail_cnt++;
elseif ($sim['result'] === 'BE_C4')  $be_c4_count++;
elseif ($sim['result'] === 'SL')     $sl_count++;
else                                 $timeout_count++;
$sum_pnl_lev += $pnl_lev;
$by_mode[$mode]['n']++;
$by_mode[$mode]['pnl_lev'] += $pnl_lev;
if ($sim['result'] === 'SL') $by_mode[$mode]['sl']++;
$stake_usd    = $DEPOSIT_USD * ($STAKE_PCT / 100.0);
$fee_usd      = ($stake_usd * $lev) * ($FEE_ROUND_TAKER / 100.0);
$net_usd      = ($stake_usd * ($pnl_lev / 100.0)) - $fee_usd;
$equity_taker += $net_usd;
if ($net_usd >= 0) {
$win_usd_list[] = $net_usd;
$by_mode[$mode]['wins']++;
} else {
$loss_usd_list[] = $net_usd;
}
if ($equity_taker > $peak_equity) $peak_equity = $equity_taker;
$dd = $peak_equity - $equity_taker;
if ($dd > $max_dd_usd) {
$max_dd_usd = $dd;
$max_dd_pct = $peak_equity > 0 ? ($dd / $peak_equity) * 100 : 0.0;
}
$ym = substr($signal_time_str, 0, 7);
if (!isset($monthly_stats[$ym])) $monthly_stats[$ym] = ['n' => 0, 'wins' => 0, 'net_usd' => 0.0];
$monthly_stats[$ym]['n']++;
if ($net_usd >= 0) $monthly_stats[$ym]['wins']++;
$monthly_stats[$ym]['net_usd'] += $net_usd;
fputcsv($analyze_fp, [
$signal_time_str, $entry_price, $mode, $sim['result'], $sim['candles'],
$sim['pnl_pct'], $lev, $pnl_lev, round($net_usd, 2),
$ml_prob, $ml_dec, $rsi, $rsi_dec, 'TAKE', $source,
]);
$trade_num++;
$resLabel = match($sim['result']) {
'TRAIL'   => '✅ TRAIL ',
'BE_C4'   => '🛡 BE_C4 ',
'SL'      => '❌ STOP  ',
'TIMEOUT' => '⏰ TIME  ',
default   => $sim['result'],
};
printf(
" %2d | %s  | %-3s | %3dx  |  %5.1f%% | %s |  %+6.2f%%   |   %+7.2f%%     |   %+7.2f$\n",
$trade_num,
substr($signal_time_str, 0, 16),
$mode,
$lev,
($ml_prob ?? 0) * 100,
$resLabel,
$sim['pnl_pct'],
$pnl_lev,
$net_usd
);
}
fclose($analyze_fp);
$elapsed = round(microtime(true) - $t_start, 2);
$total_taken   = $trade_num;
$wins_total    = count($win_usd_list);
$losses_total  = count($loss_usd_list);
$winrate       = $total_taken > 0 ? round($wins_total / $total_taken * 100, 2) : 0;
$stake_usd     = $DEPOSIT_USD * ($STAKE_PCT / 100.0);
$gross_usd     = 0.0;
$fee_taker_usd = 0.0;
$fee_maker_usd = 0.0;
foreach ($by_mode as $m => $s) {
if ($s['n'] == 0) continue;
$pos_size       = $stake_usd * $LEVERAGE[$m];
$gross_usd     += $stake_usd * ($s['pnl_lev'] / 100.0);
$fee_taker_usd += $s['n'] * $pos_size * ($FEE_ROUND_TAKER / 100.0);
$fee_maker_usd += $s['n'] * $pos_size * ($FEE_ROUND_MAKER / 100.0);
}
$net_taker_usd = $gross_usd - $fee_taker_usd;
$net_maker_usd = $gross_usd - $fee_maker_usd;
$avg_win_usd   = $wins_total > 0 ? array_sum($win_usd_list) / $wins_total : 0.0;
$avg_loss_usd  = $losses_total > 0 ? array_sum($loss_usd_list) / $losses_total : 0.0;
$max_win_usd   = $wins_total > 0 ? max($win_usd_list) : 0.0;
$max_loss_usd  = $losses_total > 0 ? min($loss_usd_list) : 0.0;
$profit_factor = ($losses_total > 0 && abs(array_sum($loss_usd_list)) > 0)
? round(array_sum($win_usd_list) / abs(array_sum($loss_usd_list)), 2)
: 99.9;
echo str_repeat("─", 118) . "\n\n";
echo "╔══════════════════════════════════════════════════════════════════════════════════════════╗\n";
echo "║                     ИТОГОВЫЙ ФИНАНСОВЫЙ ОТЧЁТ СТРАТЕГИИ (за {$elapsed} сек)                    ║\n";
echo "╠══════════════════════════════════════════════════════════════════════════════════════════╣\n";
echo sprintf("║  Период теста:        %-66s ║\n", fmtTs($common_start) . " → " . fmtTs($common_end) . " UTC");
echo sprintf("║  Стартовый депозит:   $%-10.2f | Ставка на сделку: $%-10.2f (плечо 45x–50x)        ║\n", $DEPOSIT_USD, $stake_usd);
echo "╠══════════════════════════════════════════════════════════════════════════════════════════╣\n";
echo "║  1. СТАТИСТИКА СДЕЛОК                                                                    ║\n";
echo sprintf("║     • Всего открыто сделок:          %-4d (ТФ 1h: %-2d | ТФ 15m: %-2d)                      ║\n", $total_taken, $by_mode['1h']['n'], $by_mode['15m']['n']);
echo sprintf("║     • Закрыто в плюс (TRAIL):        %-4d                                                ║\n", $pure_trail_cnt);
echo sprintf("║     • Спасено в безубыток (BE_C4):   %-4d (защита по низу 4-й свечи)                     ║\n", $be_c4_count);
echo sprintf("║     • Закрыто по стопу (SL -1%%):     %-4d                                                ║\n", $sl_count);
echo sprintf("║     • Закрыто по времени (TIMEOUT):  %-4d                                                ║\n", $timeout_count);
echo sprintf("║     • Процент побед (Winrate):       %-6.2f%%  |  Профит-фактор: %-6.2f                 ║\n", $winrate, $profit_factor);
echo "╠══════════════════════════════════════════════════════════════════════════════════════════╣\n";
echo "║  2. ПЛЮСЫ И МИНУСЫ В ДЕНЬГАХ (ПОСЛЕ КОМИССИИ БИРЖИ)                                      ║\n";
echo sprintf("║     • Средняя плюсовая сделка:       +$%-7.2f  (лучшая сделка: +$%-7.2f)               ║\n", $avg_win_usd, $max_win_usd);
echo sprintf("║     • Средняя минусовая сделка:      -$%-7.2f  (худший стоп:   -$%-7.2f)               ║\n", abs($avg_loss_usd), abs($max_loss_usd));
echo sprintf("║     • Макс. просадка от пика:        -$%-7.2f  (%.1f%% от пикового баланса)              ║\n", $max_dd_usd, $max_dd_pct);
echo "╠══════════════════════════════════════════════════════════════════════════════════════════╣\n";
echo "║  3. ИТОГОВЫЙ ЗАРАБОТОК (БЕЗ РЕИНВЕСТИРОВАНИЯ, СТАВКА $100)                               ║\n";
echo sprintf("║     • Грязная прибыль (до комиссий): +$%-8.2f                                          ║\n", $gross_usd);
echo sprintf("║     • Комиссия биржи (рынок 0.10%%):  -$%-8.2f  |  Лимитками (0.04%%): -$%-8.2f        ║\n", $fee_taker_usd, $fee_maker_usd);
echo "║     ──────────────────────────────────────────────────────────────────────────────────── ║\n";
echo sprintf("║     • ЧИСТЫМИ (рыночные ордера):     +$%-8.2f  →  Итого баланс: $%-8.2f             ║\n", $net_taker_usd, $DEPOSIT_USD + $net_taker_usd);
echo sprintf("║     • ЧИСТЫМИ (лимитные ордера):     +$%-8.2f  →  Итого баланс: $%-8.2f             ║\n", $net_maker_usd, $DEPOSIT_USD + $net_maker_usd);
echo "╠══════════════════════════════════════════════════════════════════════════════════════════╣\n";
echo "║  4. ПОМЕСЯЧНАЯ ДОХОДНОСТЬ (ЧИСТЫМИ ПОСЛЕ КОМИССИИ)                                       ║\n";
foreach ($monthly_stats as $ym => $ms) {
$bar  = str_repeat('#', max(1, min(32, (int)round(abs($ms['net_usd']) / 5))));
$sign = $ms['net_usd'] >= 0 ? '+' : '-';
echo sprintf(
"║     %s  |  Сделок: %2d (плюс: %2d)  |  %s$%-7.2f  %-32s ║\n",
$ym, $ms['n'], $ms['wins'], $sign, abs($ms['net_usd']), $bar
);
}
echo "╚══════════════════════════════════════════════════════════════════════════════════════════╝\n";
echo "\n🔎 РАЗБОР МИНУСОВЫХ СДЕЛОК (почему сработал стоп или таймаут):\n";
echo str_repeat("─", 105) . "\n";
$tsMap = [];
foreach ($h15_btc as $idx => $c) {
    $tsMap[gmdate('Y-m-d H:i:s', (int)($c[0] / 1000))] = $idx;
}
$csvRows = array_map('str_getcsv', file($ANALYZE_FILE));
$csvHdr  = array_shift($csvRows);
foreach ($csvRows as $row) {
    $d = array_combine($csvHdr, $row);
    if ((float)$d['net_usd_taker'] >= 0) continue;
    $idx = $tsMap[$d['signal_time']] ?? 0;
    if ($idx < 8) continue;

    $c1 = $h15_btc[$idx - 2];
    $c2 = $h15_btc[$idx - 1];
    $c3 = $h15_btc[$idx];
    $drop2h = (((float)$c3[4] - (float)$h15_btc[$idx - 7][1]) / (float)$h15_btc[$idx - 7][1]) * 100;
    $body3  = (((float)$c3[1] - (float)$c3[4]) / (float)$c3[1]) * 100;
    $volR   = (float)$c2[5] > 0 ? (float)$c3[5] / (float)$c2[5] : 0;

    printf(
        " %s | %-3s | %-7s | Убыток: %+6.2f$ | Падение за 2ч: %+6.2f%% | Свеча c3: %4.2f%% | Объём x%.2f\n",
        $d['signal_time'], $d['mode'], $d['result'], $d['net_usd_taker'], $drop2h, $body3, $volR
    );
}
echo str_repeat("─", 105) . "\n";