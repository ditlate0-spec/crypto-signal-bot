<?php
set_time_limit(0);
ini_set('memory_limit', '4G');

// ============================================
// ЗАГРУЗКА ИСТОРИИ
// ============================================
$h15_btc = json_decode(file_get_contents(__DIR__ . '/history_15m.json'), true);
$h15_eth = json_decode(file_get_contents(__DIR__ . '/history_15m_eth.json'), true);
$h1h     = json_decode(file_get_contents(__DIR__ . '/history_1h.json'), true);
$h1d     = json_decode(file_get_contents(__DIR__ . '/history_1d.json'), true);

$common_start = max((int)$h15_btc[0][0], (int)$h15_eth[0][0]);
$common_end   = min((int)end($h15_btc)[0], (int)end($h15_eth)[0]);

$h15_btc = array_values(array_filter($h15_btc, fn($c) => $c[0] >= $common_start && $c[0] <= $common_end));
$h15_eth = array_values(array_filter($h15_eth, fn($c) => $c[0] >= $common_start && $c[0] <= $common_end));
$N = count($h15_btc);

// ============================================
// ФУНКЦИИ KF И ХЕЛПЕРЫ
// ============================================
function calcKF_oth_1d($c1,$c2,$c3,$o1,$o2,$o3,$m1,$m2,$m3){
    $PrIzm1=(($c2-$c1)/$c1)*100; $PrIzm2=(($c3-$c2)/$c2)*100;
    $PrOb1 =(($o2-$o1)/$o1)*100; $PrOb2 =(($o3-$o2)/$o2)*100;
    $lov1  =(($m1-$c1)/$c1)*100; $lov2  =(($m2-$c2)/$c2)*100; $lov3=(($m3-$c3)/$c3)*100;
    $lov2_high=-3;$lov2_low=-4;$prOb1_high=12;$kf_mid=45;$kf_add_high=65;
    $prIzm1_high=0.001;$prIzm1_low=0.1;$kf_high=8;$kf_low=20;$kf_base=18;
    $lov3_high=-20;$lov3_low=-4;$prOb2_high=10;$prOb2_mid=18;
    $kf_add_low=40;$kf_add_base=8;$prOb2_trigger=15;$prIzm2_crash=-6;$lov_crash=-1.5;
    $KF=0;
    if($c1>$c2){
        if($lov2<$lov2_high)$KF=0; else if($lov2<$lov2_low)$KF=0;
        else{
            if($PrOb1>$prOb1_high){
                if($PrIzm1<$prIzm1_high)$KF=$kf_high;
                else if($PrIzm1<$prIzm1_low)$KF=$kf_high/2;
                else $KF=0;
            } else if($PrOb1>25)$KF=$kf_mid;
            else if($PrOb1<10)$KF=$kf_low;
            else $KF=$kf_base;
        }
        if($c2>$c3){
            if($lov3<$lov3_high)$KF+=5; else if($lov3<$lov3_low)$KF+=5;
            else{
                if($PrOb2>$prOb2_high)$KF+=$kf_add_high;
                else if($PrOb2<$prOb2_mid)$KF+=$kf_add_low;
                else $KF+=$kf_add_base;
                if($PrOb2>$prOb2_trigger){
                    if($PrIzm2<$prIzm2_crash)$KF=0;
                    else{
                        if($lov1<$lov_crash)$KF-=10;
                        if($lov2<$lov_crash)$KF-=10;
                        if($lov3<$lov_crash)$KF-=15;
                    }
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
    } else $KF=0;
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
                    if($PrIzm2<-2){ } else {
                        if($lov1<-1)$KF-=10; if($lov2<-1)$KF-=10; if($lov3<-1)$KF-=20;
                    }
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
                    if($PrIzm2<-2){ } else {
                        if($lov1<-1)$KF-=10; if($lov2<-1)$KF-=10; if($lov3<-1)$KF-=20;
                    }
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
                    if($PrIzm2<-0.5){ } else {
                        if($lov1<-0.18)$KF-=15; if($lov2<-0.18)$KF-=20; if($lov3<-0.18)$KF-=30;
                    }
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

function modeBucketId($ts_ms, $mode) {
    $sec = intval($ts_ms / 1000);
    if ($mode === '1d') return intdiv($sec, 86400);
    if ($mode === '1h') return intdiv($sec, 3600);
    return intdiv($sec, 900);
}

function modeWindowEndTs($ts_ms, $mode) {
    $dt = new DateTime('@' . intval($ts_ms / 1000));
    $dt->setTimezone(new DateTimeZone('UTC'));
    if ($mode === '1d') $dt->modify('+1 day')->setTime(0, 0, 0)->modify('-1 second');
elseif ($mode === '1h') $dt->setTime((int)$dt->format('H'), 59, 59);
else { $m = (int)$dt->format('i'); $m = $m - ($m % 15) + 14; $dt->setTime((int)$dt->format('H'), $m, 59); }
return $dt->getTimestamp() * 1000;
}
function simulateShortTrailing($h15, $start_idx, $entry_price, $sl_pct, $activate_pct, $callback_pct, $max_candles) {
$sl_price         = $entry_price * (1 + $sl_pct / 100);
$activation_price = $entry_price * (1 - $activate_pct / 100);
$last  = count($h15);
$limit = min($start_idx + $max_candles, $last - 1);
$trailing_active = false; $best_low = null;
for ($i = $start_idx; $i <= $limit; $i++) {
$low = (float)$h15[$i][3]; $high = (float)$h15[$i][2];
if ($high >= $sl_price) return ['result' => 'SL', 'pnl_pct' => -$sl_pct];
if (!$trailing_active && $low <= $activation_price) { $trailing_active = true; $best_low = $low; }
if ($trailing_active) {
if ($low < $best_low) $best_low = $low;
$stop_price = $best_low * (1 + $callback_pct / 100);
if ($high >= $stop_price) return ['result' => 'TRAIL', 'pnl_pct' => (($entry_price - $stop_price) / $entry_price) * 100];
}
}
$close = (float)$h15[$limit][4];
return ['result' => 'TIMEOUT', 'pnl_pct' => (($entry_price - $close) / $entry_price) * 100];
}
// ============================================
// ПРЕДРАСЧЁТ KF И ТРЕНДА (EMA8)
// ============================================
echo "🔧 Предрасчёт KF и дневного тренда EMA8...\n";
$btc_15m_oth = array_fill(0, $N, 0.0); $btc_15m_old = array_fill(0, $N, 0.0);
$eth_15m_oth = array_fill(0, $N, 0.0); $eth_15m_old = array_fill(0, $N, 0.0);
$btc_1h_oth  = array_fill(0, $N, 0.0); $btc_1h_old  = array_fill(0, $N, 0.0);
$btc_1d_oth  = array_fill(0, $N, 0.0); $btc_1d_old  = array_fill(0, $N, 0.0);
$trend_arr   = array_fill(0, $N, false);
$d1_ema = []; $k = 2 / (8 + 1);
foreach ($h1d as $idx => $dc) {
$c = (float)$dc[4];
$d1_ema[$idx] = ($idx === 0) ? $c : ($c * $k + $d1_ema[$idx - 1] * (1 - $k));
}
for ($i = 2; $i < $N; $i++) {
$c1 = $h15_btc[$i - 2]; $c2 = $h15_btc[$i - 1]; $c3 = $h15_btc[$i];
$btc_15m_oth[$i] = calcKF_oth_15m((float)$c1[4], (float)$c2[4], (float)$c3[4], (float)$c1[5], (float)$c2[5], (float)$c3[5], (float)$c1[3], (float)$c2[3], (float)$c3[3]);
$btc_15m_old[$i] = calcKF_old_15m((float)$c1[4], (float)$c2[4], (float)$c3[4], (float)$c1[5], (float)$c2[5], (float)$c3[5], (float)$c1[3], (float)$c2[3], (float)$c3[3]);
$ts_close = (int)$h15_btc[$i][0] + 900000;
$idx_eth = findCandleAt($h15_eth, $ts_close - 900000);
if ($idx_eth >= 2) {
$e1 = $h15_eth[$idx_eth - 2]; $e2 = $h15_eth[$idx_eth - 1]; $e3 = $h15_eth[$idx_eth];
$eth_15m_oth[$i] = calcKF_oth_15m((float)$e1[4], (float)$e2[4], (float)$e3[4], (float)$e1[5], (float)$e2[5], (float)$e3[5], (float)$e1[3], (float)$e2[3], (float)$e3[3]);
$eth_15m_old[$i] = calcKF_old_15m((float)$e1[4], (float)$e2[4], (float)$e3[4], (float)$e1[5], (float)$e2[5], (float)$e3[5], (float)$e1[3], (float)$e2[3], (float)$e3[3]);
}
$idx_1h = findCandleAt($h1h, $ts_close - 3600000);
if ($idx_1h >= 2) {
$h1c1 = $h1h[$idx_1h - 2]; $h1c2 = $h1h[$idx_1h - 1]; $h1c3 = $h1h[$idx_1h];
$btc_1h_oth[$i] = calcKF_oth_1h((float)$h1c1[4], (float)$h1c2[4], (float)$h1c3[4], (float)$h1c1[5], (float)$h1c2[5], (float)$h1c3[5], (float)$h1c1[3], (float)$h1c2[3], (float)$h1c3[3]);
$btc_1h_old[$i] = calcKF_old_1h((float)$h1c1[4], (float)$h1c2[4], (float)$h1c3[4], (float)$h1c1[5], (float)$h1c2[5], (float)$h1c3[5], (float)$h1c1[3], (float)$h1c2[3], (float)$h1c3[3]);
}
$idx_1d = findCandleAt($h1d, $ts_close - 86400000);
if ($idx_1d >= 2) {
$d1 = $h1d[$idx_1d - 2]; $d2 = $h1d[$idx_1d - 1]; $d3 = $h1d[$idx_1d];
$btc_1d_oth[$i] = calcKF_oth_1d((float)$d1[4], (float)$d2[4], (float)$d3[4], (float)$d1[5], (float)$d2[5], (float)$d3[5], (float)$d1[3], (float)$d2[3], (float)$d3[3]);
$btc_1d_old[$i] = calcKF_old_1d((float)$d1[4], (float)$d2[4], (float)$d3[4], (float)$d1[5], (float)$d2[5], (float)$d3[5], (float)$d1[3], (float)$d2[3], (float)$d3[3]);
if ($idx_1d >= 8) {
$trend_arr[$i] = ((float)$d3[4] < $d1_ema[$idx_1d] && $d1_ema[$idx_1d] < $d1_ema[$idx_1d - 1]);
}
}
}
// ============================================
// СЕТКА ПОРОГОВ KF ДЛЯ ПЕРЕБОРА
// ============================================
$day_old_list     = array(35, 45, 55, 65);
$hour_old_str_list= array(60, 65, 75, 85);
$btc_15m_old_list = array(45, 55, 65, 75);
$eth_15m_old_list = array(50, 70, 85);
$LEVERAGE    = array('1d' => 45, '1h' => 45, '15m' => 50);
$MAX_CANDLES = array('15m' => 32, '1h' => 48, '1d' => 672);
$TRAIL       = array('15m' => array(0.30, 0.12), '1h' => array(0.40, 0.20), '1d' => array(0.80, 0.50));
$SL_PCT      = 1.0;
$MAX_WICK    = 0.50;
$FEE_MAKER   = 0.04;
$FEE_TAKER   = 0.10;
$results = array();
$t0 = microtime(true);
$total_combos = count($day_old_list) * count($hour_old_str_list) * count($btc_15m_old_list) * count($eth_15m_old_list);
echo "🚀 Перебор {$total_combos} комбинаций порогов KF...\n\n";
foreach ($day_old_list as $th_day_old) {
foreach ($hour_old_str_list as $th_h_str) {
foreach ($btc_15m_old_list as $th_b15) {
foreach ($eth_15m_old_list as $th_e15) {
$block_1d = 0; $block_1h = 0; $block_15m = 0;
$last_b_1d = null; $last_b_1h = null; $last_b_15m = null;
$n_tot = 0; $wins = 0; $sl_cnt = 0; $tr_cnt = 0;
$gross_lev = 0.0; $fee_m = 0.0; $fee_t = 0.0;
for ($i = 2; $i < $N - 2; $i++) {
if (!$trend_arr[$i]) continue;
$btc_day  = ($btc_1d_oth[$i] > 20 && $btc_1d_old[$i] > $th_day_old);
$btc_hour = ($btc_1h_oth[$i] > 10 && $btc_1h_old[$i] > 55);
$trig_15m = ($btc_15m_oth[$i] > 30 && $btc_15m_old[$i] > $th_b15 && $eth_15m_oth[$i] > 30 && $eth_15m_old[$i] > $th_e15);
$close_sec = (int)(((int)$h15_btc[$i][0] + 900000) / 1000);
$is_h_close = ($close_sec % 3600 === 0);
$is_d_close = ($close_sec % 86400 === 0);
$enter = false; $mode = null;
if ($btc_day) {
if ($btc_1d_old[$i] > 85 && $is_d_close) { $enter = true; $mode = '1d'; }
elseif ($btc_1d_old[$i] >= $th_day_old) {
if ($btc_hour && $btc_1h_old[$i] > $th_h_str && $is_h_close) { $enter = true; $mode = '1h'; }
elseif ($trig_15m) { $enter = true; $mode = '15m'; }
}
} elseif ($btc_hour && $trig_15m) {
$enter = true; $mode = '15m';
}
if (!$enter) continue;
$c3_low = (float)$h15_btc[$i][3]; $c3_close = (float)$h15_btc[$i][4];
if ($c3_low > 0 && (($c3_close - $c3_low) / $c3_low) * 100 > $MAX_WICK) continue;
if ($i <= $block_1d) continue;
if ($mode === '1h' && $i <= $block_1h) continue;
if ($mode === '15m' && ($i <= $block_1h || $i <= $block_15m)) continue;
$ts_ms = (int)$h15_btc[$i][0];
$bucket = modeBucketId($ts_ms, $mode);
if ($mode === '1d' && $last_b_1d !== null && $bucket === $last_b_1d + 1) continue;
if ($mode === '1h' && $last_b_1h !== null && $bucket === $last_b_1h + 1) continue;
if ($mode === '15m' && $last_b_15m !== null && $bucket === $last_b_15m + 1) continue;
$entry_idx = $i + 1;
if ($entry_idx >= $N - 1) break;
$entry_price = (float)$h15_btc[$entry_idx][1];
$tp_p = $TRAIL[$mode];
$sim = simulateShortTrailing($h15_btc, $entry_idx, $entry_price, $SL_PCT, $tp_p[0], $tp_p[1], $MAX_CANDLES[$mode]);
$lv = $LEVERAGE[$mode];
$pnl = $sim['pnl_pct'] * $lv;
$n_tot++;
$gross_lev += $pnl;
$fee_m += $lv * $FEE_MAKER;
$fee_t += $lv * $FEE_TAKER;
if ($pnl > 0) $wins++;
if ($sim['result'] === 'SL') $sl_cnt++;
elseif ($sim['result'] === 'TRAIL') $tr_cnt++;
$w_end = ($mode === '15m') ? modeWindowEndTs($ts_ms, '1h') + 3600000 : modeWindowEndTs($ts_ms, $mode);
$w_idx = $entry_idx;
while ($w_idx + 1 < $N && $h15_btc[$w_idx + 1][0] <= $w_end) $w_idx++;
if ($mode === '1d') { $block_1d = max($block_1d, $w_idx); $block_1h = max($block_1h, $w_idx); $block_15m = max($block_15m, $w_idx); $last_b_1d = $bucket; }
elseif ($mode === '1h') { $block_1h = max($block_1h, $w_idx); $block_15m = max($block_15m, $w_idx); $last_b_1h = $bucket; }
else { $block_15m = max($block_15m, $w_idx); $last_b_15m = $bucket; }
}
$results[] = array(
'day_old' => $th_day_old, 'h_str' => $th_h_str,
'b15_old' => $th_b15, 'e15_old' => $th_e15,
'n' => $n_tot, 'wr' => $n_tot > 0 ? round($wins / $n_tot * 100, 1) : 0,
'tr' => $tr_cnt, 'sl' => $sl_cnt,
'gross' => round($gross_lev, 2),
'net_maker' => round($gross_lev - $fee_m, 2),
'net_taker' => round($gross_lev - $fee_t, 2),
);
}
}
}
}
usort($results, fn($a, $b) => $b['net_maker'] <=> $a['net_maker']);
$fp = fopen(__DIR__ . '/optimization_kf_report.csv', 'w');
fputcsv($fp, array('DayOld', 'HourStrong', 'BTC15mOld', 'ETH15mOld', 'Trades', 'WR%', 'TRAIL', 'SL', 'Gross$', 'NetMaker$', 'NetTaker$'));
foreach ($results as $r) fputcsv($fp, $r);
fclose($fp);
$sec = round(microtime(true) - $t0, 2);
echo "✅ Готово за {$sec}с! Полная таблица в optimization_kf_report.csv\n";
echo str_repeat("=", 125) . "\n";
echo " ТОП-15 ПОРОГОВ KF (Депозит $100, ставка $100 на сделку):\n";
echo str_repeat("=", 125) . "\n";
echo " #  | DayOld | HourStr | BTC15m | ETH15m | Сделок | WR%   | TRAIL/SL | Gross$   | NetMaker$ | NetTaker$\n";
echo str_repeat("-", 125) . "\n";
foreach (array_slice($results, 0, 15) as $idx => $r) {
printf(
" %2d | %6d | %7d | %6d | %6d | %6d | %5.1f%% | %4d/%3d | %+8.2f | %+9.2f | %+9.2f\n",
$idx + 1, $r['day_old'], $r['h_str'], $r['b15_old'], $r['e15_old'],
$r['n'], $r['wr'], $r['tr'], $r['sl'],
$r['gross'], $r['net_maker'], $r['net_taker']
);
}
echo str_repeat("=", 125) . "\n";