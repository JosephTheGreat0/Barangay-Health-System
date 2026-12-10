from datetime import date, timedelta
from typing import List
import numpy as np
from fastapi import FastAPI, HTTPException
from pydantic import BaseModel, Field
from sklearn.ensemble import RandomForestRegressor

app = FastAPI(title="BHIMS Local Forecast Service", version="1.0.0")

class DailyRecord(BaseModel):
    date: date
    count: int = Field(ge=0, le=100000)

class ForecastRequest(BaseModel):
    history: List[DailyRecord]
    days: int = Field(default=7, ge=1, le=31)


def features(day: date, lag7: float, avg7: float):
    return [day.weekday(), day.month, day.timetuple().tm_yday, day.toordinal(), lag7, avg7]

@app.get("/health")
def health():
    return {"status": "ok", "service": "BHIMS local forecasting", "model": "RandomForestRegressor"}

@app.post("/predict")
def predict(payload: ForecastRequest):
    records = sorted(payload.history, key=lambda x: x.date)
    if len(records) < 28:
        raise HTTPException(status_code=422, detail="At least 28 calendar days of arrival history are required.")
    counts_by_date = {r.date: r.count for r in records}
    start, end = records[0].date, records[-1].date
    expected_days = (end - start).days + 1
    if expected_days < 28:
        raise HTTPException(status_code=422, detail="History must span at least 28 calendar days.")
    series = [counts_by_date.get(start + timedelta(days=i), 0) for i in range(expected_days)]
    if sum(series) < 30:
        raise HTTPException(status_code=422, detail="At least 30 recorded arrivals are needed before forecasting.")
    if len(series) < 35:
        # Model still trains on observed dates, but the 7-day lag is seeded from available history.
        pass

    X, y = [], []
    for i in range(7, len(series)):
        day = start + timedelta(days=i)
        lag7 = series[i - 7]
        avg7 = float(np.mean(series[max(0, i - 7):i]))
        X.append(features(day, lag7, avg7))
        y.append(series[i])
    if len(X) < 21:
        raise HTTPException(status_code=422, detail="Not enough training samples. Collect more arrival history.")

    model = RandomForestRegressor(n_estimators=250, max_depth=8, min_samples_leaf=2,
                                  random_state=42, n_jobs=1)
    model.fit(np.asarray(X, dtype=float), np.asarray(y, dtype=float))

    forecast = []
    working = list(series)
    for step in range(1, payload.days + 1):
        day = end + timedelta(days=step)
        lag7 = working[-7] if len(working) >= 7 else float(np.mean(working))
        avg7 = float(np.mean(working[-7:]))
        estimate = max(0, int(round(float(model.predict([features(day, lag7, avg7)])[0]))))
        forecast.append({"date": day.isoformat(), "predicted_clients": estimate})
        working.append(estimate)

    return {
        "model": "RandomForestRegressor",
        "training_days": len(series),
        "training_samples": len(X),
        "total_historical_arrivals": int(sum(series)),
        "forecast": forecast,
        "notice": "Estimates are planning aids, not guaranteed counts. Accuracy improves with more complete arrival records."
    }
