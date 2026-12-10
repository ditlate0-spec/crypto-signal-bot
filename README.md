
Botcoin — Trading System with ML Filtering and 4th Candle Forecasting
[English](README.md) | [Русский](README.ru.md)
A trading system for Binance Futures implementing a short-only strategy on downward momentum impulses. A daily trend filter (EMA5) combined with two KF bots detects dump patterns, a LightGBM classifier filters out low-confidence signals, a 4th-candle regressor (c4_regressor) calculates price targets and moves the stop-loss to breakeven, and a Rust microservice executes orders with built-in risk protection.

How the Pipeline Works (3 Stages)

1. Stage 1 — Global Daily Trend (EMA5):
	• Trading is permitted only when a confirmed daily downtrend is active (Close < EMA5 and EMA5 is sloping downward).
2. Stage 2 — KF Coefficient Cascade (1D → 1H → 15M):
	• Two independent algorithms (OTH and OLD) analyze closed candles for BTCUSDT (1d, 1h, 15m) and ETHUSDT (15m), evaluating candle bodies, wicks, volume, and price drops.
	• The cascade selects the entry timeframe (1d / 1h / 15m), validates the signal candle c3 (lower wick ≤ 0.5%, body ≥ 0.05%, 15m volume > 120 BTC), and prevents overlapping trades.
3. Stage 3 — ML Filtering & 4th Candle Forecast (c4*):
	• A persistent background Python ML server (ml_server.py, port 5001) evaluates take-profit probability (LightGBM).
	• ML Entry: probability_tp >= 0.80.
	• RSI(7) Fallback: Within the gray zone [0.82, 0.85), an additional RSI(7) > 15 check is performed.
	• c4_regressor.pkl Regressor: Forecasts the range of the upcoming 4th candle (open, high, low, close), renders it on the dashboard, and sends the target low (fc_Low) to Rust to trigger breakeven protection.

Backtest Results (2025–2026)
## Screenshots
![Backtest Report](screen/back.png)
Tested on historical data from 2025-01-01 → 2026-10-08 UTC (initial balance $100, fixed $100 stake per trade, no compounding):
• Total Trades: 66 (1h: 31 trades, 15m: 35 trades)
• Closed via Trailing Stop (TRAIL): 31
• Saved at Breakeven via 4th Candle (BE_C4): 30
• Stop-Loss (SL -1.0%): 3
• Closed by Timeout (TIMEOUT): 2
• Winrate (net of fees): 93.94%
• Profit Factor: 3.74
• Max Drawdown from Peak: -$55.00 (11.0%)
• Net Profit (Market orders, 0.10% fee): +$544.36 (final balance $644.36)
• Net Profit (Limit orders, 0.04% fee): +$733.06 (final balance $833.06)

Risk Management & Rust Executor

• Stop-Loss: Fixed +1.0% above entry price (STOP_MARKET, workingType=MARK_PRICE). If placing the stop-loss fails, Rust immediately closes the position.
• 4th Candle Breakeven (BE_C4): A background watcher in Rust polls the price every 400 ms; once the predicted 4th-candle low (be_trigger_percent) is touched, the initial SL is canceled and a new STOP_MARKET is placed at -0.11% from entry (fully covering market order fees).
• Trailing Stop by Timeframe:
	• 15m (50x leverage): activation -0.30%, callback 0.12%
	• 1h (45x leverage): activation -0.40%, callback 0.20%
	• 1d (45x leverage): activation -0.80%, callback 0.50%
• Duplicate Protection: Active position checks (positionRisk) and 24-hour idempotency via idempotency_key.

Tech Stack

• Backend & Dashboard: PHP 8.2, Laravel 12
• Order Executor: Rust 1.90 (axum, tokio, reqwest)
• ML Server & Models: Python 3.13 (LightGBM, scikit-learn, pandas, joblib)
• Database: MariaDB 10.4
• Infrastructure: Docker, Docker Compose, Nginx

Quick Start

1. Copy the environment configuration:bash
cp .env.example .env
Используйте код с осторожностью.
Add your Binance API keys and Telegram bot credentials to .env.
2. Start the containerized services:bash
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
Используйте код с осторожностью.
3. Open the monitoring dashboard in your browser at http://localhost:8000.

Project Structure

• app/ — Trading loop, signal cascade, and exchange integration
• executor/ — Rust order execution and breakeven watcher microservice
• python/ — Background inference server and model training scripts
• resources/views/ — Web terminal interface
• database/ — Migrations and database schema

Changelog


3.0.0

• Added global daily downtrend filter using EMA5.
• Introduced 4th-candle forecasting model and automatic breakeven stop-loss (-0.11%) upon reaching the predicted low.
• Optimized classifier threshold (0.80) and parallel candle prefetching.

2.1.0

• Synchronized signal validation logic between the web terminal and the background loop.
• Added skip-reason indicators in the oscillator block.

2.0.0

• Migrated order execution to a dedicated Rust microservice.
• Implemented cascade filtering and gradient boosting classification.

License & Author

Distributed under the PolyForm Noncommercial 1.0.0 license (commercial use without written permission is prohibited).
• Developer Profile: GitHub
• Social Media: Instagram prod_23b
