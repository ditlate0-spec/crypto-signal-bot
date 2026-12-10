"""
predict_one.py — принимает JSON-файл с данными одного сигнала,
возвращает JSON с вероятностью TP и прогнозом 4-й свечи (c4_pred).

Использование:
    python predict_one.py input.json output.json
"""

import sys
import os
import json
import joblib
import numpy as np
import pandas as pd

# ============================================
# НАСТРОЙКИ
# ============================================
BASE_DIR = os.path.dirname(os.path.abspath(__file__))
MODEL_PATH    = os.path.join(BASE_DIR, "tp_filter_model.pkl")
FEATURES_PATH = os.path.join(BASE_DIR, "tp_filter_features.pkl")
META_PATH     = os.path.join(BASE_DIR, "tp_filter_meta.pkl")
C4_MODEL_PATH = os.path.join(BASE_DIR, "c4_regressor.pkl")

DEFAULT_THRESHOLD = 0.80
MAYBE_MARGIN = 0.01

# ============================================
# ЗАГРУЗКА МОДЕЛИ, ПРИЗНАКОВ И ПОРОГА
# ============================================
if not os.path.exists(MODEL_PATH):
    print(f"ERROR: не найден файл модели: {MODEL_PATH}", file=sys.stderr)
    sys.exit(2)

if not os.path.exists(FEATURES_PATH):
    print(f"ERROR: не найден файл признаков: {FEATURES_PATH}", file=sys.stderr)
    sys.exit(2)

_model = joblib.load(MODEL_PATH)
_feature_names = joblib.load(FEATURES_PATH)

SCALER_PATH = os.path.join(BASE_DIR, "tp_filter_scaler.pkl")
if os.path.exists(SCALER_PATH):
    _scaler = joblib.load(SCALER_PATH)
    print("INFO: scaler loaded", file=sys.stderr)
else:
    _scaler = None
    print("WARN: scaler not found, using raw features", file=sys.stderr)

if os.path.exists(C4_MODEL_PATH):
    _c4_models = joblib.load(C4_MODEL_PATH)
    print("INFO: c4_regressor loaded", file=sys.stderr)
else:
    _c4_models = None
    print("WARN: c4_regressor not found", file=sys.stderr)

THRESHOLD = DEFAULT_THRESHOLD
print(f"INFO: using hardcoded threshold {THRESHOLD}", file=sys.stderr)


# ============================================
# ПОСТРОЕНИЕ ПРИЗНАКОВ
# ============================================
def candle_feats(c, idx):
    o, h, l, cl = float(c['open']), float(c['high']), float(c['low']), float(c['close'])
    rng = (h - l)
    if rng == 0:
        rng = np.nan

    def safe(num, den):
        try:
            return num / den
        except (ZeroDivisionError, TypeError):
            return np.nan

    return {
        f'c{idx}_ret':        safe(cl - o, o),
        f'c{idx}_range':      safe(rng, o),
        f'c{idx}_close_pos':  safe(cl - l, rng),
        f'c{idx}_dir':        float(np.sign(cl - o)),
        f'c{idx}_upper_wick': safe(h - max(o, cl), rng),
        f'c{idx}_lower_wick': safe(min(o, cl) - l, rng),
        f'c{idx}_body_ratio': safe(abs(cl - o), rng),
    }


def build_row(data):
    c1, c2, c3 = data['candles']
    entry_price = float(data['entry_price'])
    signal_time = pd.to_datetime(data['signal_time'])
    kf_data = data.get('kf_data', {}) or {}

    row = {}
    row.update(candle_feats(c1, 1))
    row.update(candle_feats(c2, 2))
    row.update(candle_feats(c3, 3))

    v1 = float(c1['vol']) if c1['vol'] else np.nan
    row['vol_c2_rel'] = (float(c2['vol']) / v1) if v1 else np.nan
    row['vol_c3_rel'] = (float(c3['vol']) / v1) if v1 else np.nan

    row['body_sum']        = row['c1_ret'] + row['c2_ret'] + row['c3_ret']
    row['dir_consistency'] = abs(row['c1_dir'] + row['c2_dir'] + row['c3_dir'])
    row['range_mean']      = np.nanmean([row['c1_range'], row['c2_range'], row['c3_range']])

    if row['c1_range'] and not np.isnan(row['c1_range']) and row['c1_range'] != 0:
        row['range_expansion'] = row['c3_range'] / row['c1_range']
    else:
        row['range_expansion'] = np.nan

    c1_o, c1_c = float(c1['open']), float(c1['close'])
    c2_o, c2_c = float(c2['open']), float(c2['close'])
    c3_o, c3_c = float(c3['open']), float(c3['close'])

    row['c3_engulfs_c2'] = int(
        (c3_o <= c2_o and c3_c >= c2_c) or (c3_o >= c2_o and c3_c <= c2_c)
    )
    row['c3_engulfs_c1'] = int(
        (c3_o <= c1_o and c3_c >= c1_c) or (c3_o >= c1_o and c3_c <= c1_c)
    )

    c3_high, c3_low = float(c3['high']), float(c3['low'])
    row['entry_vs_c3_close'] = (entry_price - c3_c) / c3_c if c3_c else np.nan
    rng3 = c3_high - c3_low
    row['entry_in_c3_range'] = (entry_price - c3_low) / rng3 if rng3 else np.nan

    for col in ['kf', 'kf_btc_15m_oth', 'kf_eth_15m_oth', 'kf_eth_15m_old',
                'kf_btc_1h_oth', 'kf_btc_1h_old', 'kf_btc_1d_oth', 'kf_btc_1d_old']:
        val = kf_data.get(col, np.nan)
        try:
            row[col] = float(val) if val is not None else np.nan
        except (TypeError, ValueError):
            row[col] = np.nan

    row['hour']      = int(signal_time.hour)
    row['dayofweek'] = int(signal_time.weekday())
    row['minute']    = int(signal_time.minute)

    row['bot_type']  = 0
    row['timeframe'] = 0
    row['symbol']    = 0

    return row


# ============================================
# ПРЕДСКАЗАНИЕ (1-в-1 как в бэктесте + c4_pred)
# ============================================
def predict(data):
    row = build_row(data)
    X = pd.DataFrame([row])

    for col in _feature_names:
        if col not in X.columns:
            X[col] = np.nan
    X = X[_feature_names].fillna(0)

    if _scaler is not None:
        X_arr = _scaler.transform(X)
    else:
        X_arr = X.values

    raw_score = float(_model.decision_function(X_arr)[0])
    proba_a = 1.0 / (1.0 + np.exp(-raw_score * 10.0))
    proba_a = round(float(proba_a), 4)

    decision = "TAKE" if proba_a >= THRESHOLD else "SKIP"

    c4_pred = None
    if _c4_models is not None:
        c1, c2, c3 = data['candles']
        signal_time = pd.to_datetime(data['signal_time'])

        o1, h1, l1, cl1, v1 = float(c1['open']), float(c1['high']), float(c1['low']), float(c1['close']), float(c1['vol'])
        o2, h2, l2, cl2, v2 = float(c2['open']), float(c2['high']), float(c2['low']), float(c2['close']), float(c2['vol'])
        o3, h3, l3, cl3, v3 = float(c3['open']), float(c3['high']), float(c3['low']), float(c3['close']), float(c3['vol'])

        ret1 = (cl1 - o1) / o1 * 100.0
        ret2 = (cl2 - o2) / o2 * 100.0
        ret3 = (cl3 - o3) / o3 * 100.0
        rng1 = (h1 - l1) / o1 * 100.0
        rng2 = (h2 - l2) / o2 * 100.0
        rng3 = (h3 - l3) / o3 * 100.0
        lw3 = (min(o3, cl3) - l3) / o3 * 100.0
        uw3 = (h3 - max(o3, cl3)) / o3 * 100.0
        vr31 = v3 / v1 if v1 > 0 else 1.0
        vr32 = v3 / v2 if v2 > 0 else 1.0
        atr_est = float(np.mean([rng1, rng2, rng3]))

        x_c4 = np.array([[
            ret1, ret2, ret3, rng1, rng2, rng3,
            lw3, uw3, vr31, vr32, vr32,
            ret3 - ret2, ret1 + ret2 + ret3, atr_est, int(signal_time.hour)
        ]], dtype=np.float32)

        p_cl = float(_c4_models["close_pct"].predict(x_c4)[0])
        p_lo = float(_c4_models["low_pct"].predict(x_c4)[0])
        p_hi = float(_c4_models["high_pct"].predict(x_c4)[0])

        c4_pred = {
            "close_pct": round(p_cl, 4),
            "low_pct": round(min(p_lo, p_cl, 0.0), 4),
            "high_pct": round(max(p_hi, p_cl, 0.0), 4),
        }

    return {
        "probability_tp": proba_a,
        "threshold": THRESHOLD,
        "decision": decision,
        "source": "ml",
        "c4_pred": c4_pred,
    }


# ============================================
# MAIN
# ============================================
def main():
    if len(sys.argv) != 3:
        print("Usage: python predict_one.py input.json output.json", file=sys.stderr)
        sys.exit(1)

    input_path  = sys.argv[1]
    output_path = sys.argv[2]

    try:
        with open(input_path, 'r', encoding='utf-8') as f:
            data = json.load(f)
    except Exception as e:
        print(f"ERROR: не удалось прочитать {input_path}: {e}", file=sys.stderr)
        sys.exit(3)

    try:
        if isinstance(data, list):
            result = [predict(item) for item in data]
        else:
            result = predict(data)
    except Exception as e:
        print(f"ERROR: prediction failed: {e}", file=sys.stderr)
        result = {
            "probability_tp": None,
            "threshold": THRESHOLD,
            "decision": "ERROR",
            "error": str(e),
        }

    try:
        with open(output_path, 'w', encoding='utf-8') as f:
            json.dump(result, f, ensure_ascii=False)
    except Exception as e:
        print(f"ERROR: не удалось записать {output_path}: {e}", file=sys.stderr)
        sys.exit(4)

    if not isinstance(data, list):
        print(json.dumps(result, ensure_ascii=False))


if __name__ == "__main__":
    main()