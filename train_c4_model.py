import os
import json
import joblib
import numpy as np
import pandas as pd
from sklearn.ensemble import HistGradientBoostingRegressor
from sklearn.metrics import mean_absolute_error

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
H15_PATH = os.path.join(BASE_DIR, "history_15m.json")
OUT_MODEL = os.path.join(BASE_DIR, "c4_regressor.pkl")

if not os.path.exists(H15_PATH):
    raise FileNotFoundError(f"Не найден файл {H15_PATH}")

with open(H15_PATH, "r", encoding="utf-8") as f:
    h15 = json.load(f)

rows = []
y_close = []
y_low = []
y_high = []

for i in range(16, len(h15) - 2):
    c1, c2, c3, c4 = h15[i - 2], h15[i - 1], h15[i], h15[i + 1]
    o1, h1, l1, cl1, v1 = map(float, c1[1:6])
    o2, h2, l2, cl2, v2 = map(float, c2[1:6])
    o3, h3, l3, cl3, v3 = map(float, c3[1:6])
    o4, h4, l4, cl4, v4 = map(float, c4[1:6])

    if min(o1, o2, o3, cl3, o4) <= 0:
        continue

    # ATR14 в процентах от цены
    trs = []
    for j in range(i - 13, i + 1):
        hj, lj, pc = float(h15[j][2]), float(h15[j][3]), float(h15[j - 1][4])
        trs.append(max(hj - lj, abs(hj - pc), abs(lj - pc)) / pc * 100.0)
    atr_pct = float(np.mean(trs))

    # Признаки динамики 3 свечей, объёма, ускорения падения и теней
    ret1 = (cl1 - o1) / o1 * 100.0
    ret2 = (cl2 - o2) / o2 * 100.0
    ret3 = (cl3 - o3) / o3 * 100.0

    rng1 = (h1 - l1) / o1 * 100.0
    rng2 = (h2 - l2) / o2 * 100.0
    rng3 = (h3 - l3) / o3 * 100.0

    lower_wick3 = (min(o3, cl3) - l3) / o3 * 100.0
    upper_wick3 = (h3 - max(o3, cl3)) / o3 * 100.0

    vol_ratio_3_1 = v3 / v1 if v1 > 0 else 1.0
    vol_ratio_3_2 = v3 / v2 if v2 > 0 else 1.0
    vol_ma10 = np.mean([float(h15[k][5]) for k in range(i - 9, i + 1)])
    vol_spike = v3 / vol_ma10 if vol_ma10 > 0 else 1.0

    # Ускорение импульса (насколько c3 сильнее c2 и c1)
    accel = ret3 - ret2
    body_sum3 = ret1 + ret2 + ret3

    ts_hour = int((int(c3[0]) // 1000 // 3600) % 24)

    rows.append([
        ret1, ret2, ret3,
        rng1, rng2, rng3,
        lower_wick3, upper_wick3,
        vol_ratio_3_1, vol_ratio_3_2, vol_spike,
        accel, body_sum3, atr_pct, ts_hour
    ])

    # Целевые значения 4-й свечи в % от цены закрытия c3
    y_close.append((cl4 - cl3) / cl3 * 100.0)
    y_low.append((l4 - cl3) / cl3 * 100.0)
    y_high.append((h4 - cl3) / cl3 * 100.0)

X = np.array(rows, dtype=np.float32)
y_close = np.array(y_close, dtype=np.float32)
y_low = np.array(y_low, dtype=np.float32)
y_high = np.array(y_high, dtype=np.float32)

split = int(len(X) * 0.85)
X_tr, X_val = X[:split], X[split:]

models = {}
for name, y_arr in [("close_pct", y_close), ("low_pct", y_low), ("high_pct", y_high)]:
    reg = HistGradientBoostingRegressor(
        loss="absolute_error",
        max_iter=250,
        max_depth=5,
        learning_rate=0.05,
        l2_regularization=1.0,
        random_state=42
    )
    reg.fit(X_tr, y_arr[:split])
    preds = reg.predict(X_val)
    mae = mean_absolute_error(y_arr[split:], preds)
    print(f"✅ Модель [{name}] обучена | Ошибка на тесте (MAE): {mae:.3f}%")
    # Дообучаем на всех данных для продакшена
    reg.fit(X, y_arr)
    models[name] = reg

joblib.dump(models, OUT_MODEL)
print(f"💾 Сохранено в {OUT_MODEL}")