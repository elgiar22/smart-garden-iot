#ifndef SMART_GARDEN_PLANT_HEALTH_H
#define SMART_GARDEN_PLANT_HEALTH_H

#include <math.h>
#include <stdint.h>
#include "config.h"

// =============================================================================
// EXPLAINABLE ENVIRONMENTAL HEURISTIC (0-100)
// Matches backend App\Services\PlantHealthCalculator identically.
// Clearly a configurable heuristic indicator — NOT a botanical diagnosis.
// =============================================================================

struct PlantHealthResult {
  bool soilPctValid;
  float soilPct;
  bool scoreValid;
  uint8_t score;        // 0..100
  const char* status;   // "healthy" | "warning" | "critical" | "unknown"
};

inline bool calibrateSoilMoisture(int soilRaw, const RemoteConfig& cfg, float& outPct) {
  if (soilRaw <= 0 || soilRaw >= 4095) {
    return false;
  }
  if (cfg.soilDryRaw == cfg.soilWetRaw) {
    return false;
  }
  float pct = (static_cast<float>(cfg.soilDryRaw - soilRaw) /
               static_cast<float>(static_cast<int>(cfg.soilDryRaw) - static_cast<int>(cfg.soilWetRaw))) *
              100.0f;
  if (pct < 0.0f) pct = 0.0f;
  if (pct > 100.0f) pct = 100.0f;
  outPct = roundf(pct * 100.0f) / 100.0f;
  return true;
}

inline float scoreSoilComponent(float soilPct, const RemoteConfig& cfg) {
  if (soilPct >= cfg.soilWarnLow && soilPct <= cfg.soilWarnHigh) {
    return 100.0f;
  }
  if (soilPct < cfg.soilWarnLow) {
    if (soilPct >= cfg.soilCritLow) {
      float span = fmaxf(1.0f, cfg.soilWarnLow - cfg.soilCritLow);
      return 40.0f + (60.0f * ((soilPct - cfg.soilCritLow) / span));
    }
    float critSpan = fmaxf(5.0f, cfg.soilCritLow);
    return fmaxf(0.0f, 40.0f * (soilPct / critSpan));
  }
  float highSpan = fmaxf(1.0f, 100.0f - cfg.soilWarnHigh);
  return fmaxf(50.0f, 100.0f - (50.0f * ((soilPct - cfg.soilWarnHigh) / highSpan)));
}

inline float scoreBandComponent(float value, float critLow, float warnLow, float warnHigh, float critHigh) {
  if (value >= warnLow && value <= warnHigh) {
    return 100.0f;
  }
  if (value < warnLow) {
    if (value >= critLow) {
      float span = fmaxf(1.0f, warnLow - critLow);
      return 40.0f + (60.0f * ((value - critLow) / span));
    }
    float margin = fmaxf(5.0f, (warnLow - critLow) * 0.75f);
    return fmaxf(0.0f, 40.0f * (1.0f - ((critLow - value) / margin)));
  }
  if (value <= critHigh) {
    float span = fmaxf(1.0f, critHigh - warnHigh);
    return 40.0f + (60.0f * ((critHigh - value) / span));
  }
  float margin = fmaxf(5.0f, (critHigh - warnHigh) * 0.75f);
  return fmaxf(0.0f, 40.0f * (1.0f - ((value - critHigh) / margin)));
}

inline PlantHealthResult evaluatePlantHealth(
    bool hasTemp,
    float tempC,
    bool hasHumidity,
    float humidityPct,
    bool hasSoilRaw,
    int soilRaw,
    const RemoteConfig& cfg,
    uint32_t faultFlags = 0) {
  PlantHealthResult res{};
  res.soilPctValid = false;
  res.soilPct = 0.0f;
  res.scoreValid = false;
  res.score = 0;
  res.status = "unknown";

  bool dhtValid = hasTemp && hasHumidity && !isnan(tempC) && !isnan(humidityPct) &&
                  ((faultFlags & (FAULT_DHT_READ_FAILED | FAULT_DHT_OUT_OF_RANGE)) == 0) &&
                  tempC >= -10.0f && tempC <= 70.0f &&
                  humidityPct >= 0.0f && humidityPct <= 100.0f;

  bool soilValid = hasSoilRaw && ((faultFlags & FAULT_SOIL_ADC_FAULT) == 0);
  if (soilValid) {
    res.soilPctValid = calibrateSoilMoisture(soilRaw, cfg, res.soilPct);
  }

  float weightedSum = 0.0f;
  uint16_t activeWeight = 0;

  if (res.soilPctValid && cfg.weightSoil > 0) {
    weightedSum += scoreSoilComponent(res.soilPct, cfg) * cfg.weightSoil;
    activeWeight += cfg.weightSoil;
  }
  if (dhtValid && cfg.weightTemp > 0) {
    weightedSum += scoreBandComponent(tempC, cfg.tempCritLow, cfg.tempWarnLow, cfg.tempWarnHigh, cfg.tempCritHigh) * cfg.weightTemp;
    activeWeight += cfg.weightTemp;
  }
  if (dhtValid && cfg.weightHumidity > 0) {
    weightedSum += scoreBandComponent(humidityPct, cfg.humidityCritLow, cfg.humidityWarnLow, cfg.humidityWarnHigh, cfg.humidityCritHigh) * cfg.weightHumidity;
    activeWeight += cfg.weightHumidity;
  }

  if (activeWeight > 0) {
    float avg = weightedSum / static_cast<float>(activeWeight);
    int rounded = static_cast<int>(roundf(avg));
    if (rounded < 0) rounded = 0;
    if (rounded > 100) rounded = 100;
    res.scoreValid = true;
    res.score = static_cast<uint8_t>(rounded);

    if (res.score >= 75) {
      res.status = "healthy";
    } else if (res.score >= 45) {
      res.status = "warning";
    } else {
      res.status = "critical";
    }
  }

  return res;
}

#endif  // SMART_GARDEN_PLANT_HEALTH_H
