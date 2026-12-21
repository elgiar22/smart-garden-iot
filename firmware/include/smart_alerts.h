#ifndef SMART_GARDEN_SMART_ALERTS_H
#define SMART_GARDEN_SMART_ALERTS_H

#include <math.h>
#include <stdint.h>
#include <stdio.h>
#include "config.h"

// =============================================================================
// SMART ALERT EVALUATION & CROSS-DEEP-SLEEP COOLDOWN / DEDUPLICATION
// Matches backend App\Services\AlertEvaluator threshold & fault rules.
// Alert state persists in ESP32 RTC_DATA_ATTR (zero flash wear across sleep!).
// =============================================================================

static constexpr uint16_t ALERT_BIT_DHT_FAULT     = 1u << 0;
static constexpr uint16_t ALERT_BIT_SOIL_FAULT    = 1u << 1;
static constexpr uint16_t ALERT_BIT_TEMP_HIGH     = 1u << 2;
static constexpr uint16_t ALERT_BIT_TEMP_LOW      = 1u << 3;
static constexpr uint16_t ALERT_BIT_HUMIDITY_HIGH = 1u << 4;
static constexpr uint16_t ALERT_BIT_HUMIDITY_LOW  = 1u << 5;
static constexpr uint16_t ALERT_BIT_SOIL_DRY      = 1u << 6;
static constexpr uint16_t ALERT_BIT_SOIL_WET      = 1u << 7;

struct AlertEvaluation {
  AlertSeverity severity;
  uint16_t activeMask;
  uint32_t faultFlags;
  uint32_t recommendedSleepSec;
  char summary[192];
};

struct RtcAlertState {
  uint32_t magic;
  uint16_t lastNotifiedMask;
  uint8_t  lastNotifiedSeverity;
  uint32_t lastNotificationEpoch;     // Real UTC epoch when clock is valid
  uint32_t elapsedSinceLastNotifySec; // Fallback counter across sleep when NTP unavailable
};

static constexpr uint32_t SG_ALERT_RTC_MAGIC = 0x5347414CUL;  // 'SGAL'

inline void initAlertStateIfNeeded(RtcAlertState& state) {
  if (state.magic != SG_ALERT_RTC_MAGIC) {
    state.magic = SG_ALERT_RTC_MAGIC;
    state.lastNotifiedMask = 0;
    state.lastNotifiedSeverity = static_cast<uint8_t>(AlertSeverity::NORMAL);
    state.lastNotificationEpoch = 0;
    state.elapsedSinceLastNotifySec = 0xFFFFFFFFUL;
  }
}

inline void advanceAlertFallbackClock(RtcAlertState& state, uint32_t sleptSec) {
  initAlertStateIfNeeded(state);
  if (state.elapsedSinceLastNotifySec < 0xF0000000UL) {
    state.elapsedSinceLastNotifySec += sleptSec;
  }
}

inline void appendSummary(char* buf, size_t bufSize, const char* text) {
  size_t len = strlen(buf);
  if (len >= bufSize - 1) return;
  if (len > 0) {
    snprintf(buf + len, bufSize - len, "; %s", text);
  } else {
    snprintf(buf, bufSize, "%s", text);
  }
}

inline AlertEvaluation evaluateAlerts(
    bool hasTemp,
    float tempC,
    bool hasHumidity,
    float humidityPct,
    bool hasSoilRaw,
    int soilRaw,
    bool hasSoilPct,
    float soilPct,
    const RemoteConfig& cfg,
    uint32_t reportedFaultFlags = 0) {
  AlertEvaluation ev{};
  ev.severity = AlertSeverity::NORMAL;
  ev.activeMask = 0;
  ev.faultFlags = reportedFaultFlags;
  ev.summary[0] = '\0';

  auto raiseSeverity = [&](AlertSeverity s) {
    if (static_cast<uint8_t>(s) > static_cast<uint8_t>(ev.severity)) {
      ev.severity = s;
    }
  };

  bool dhtFailed = !hasTemp || !hasHumidity || isnan(tempC) || isnan(humidityPct) ||
                   ((ev.faultFlags & FAULT_DHT_READ_FAILED) != 0);
  bool dhtOutOfRange = !dhtFailed && (tempC < -10.0f || tempC > 70.0f || humidityPct < 0.0f || humidityPct > 100.0f);

  if (dhtFailed || dhtOutOfRange) {
    ev.faultFlags |= dhtFailed ? FAULT_DHT_READ_FAILED : FAULT_DHT_OUT_OF_RANGE;
    ev.activeMask |= ALERT_BIT_DHT_FAULT;
    raiseSeverity(AlertSeverity::CRITICAL);
    appendSummary(ev.summary, sizeof(ev.summary), "DHT11 sensor fault");
  } else {
    if (tempC >= cfg.tempCritHigh) {
      ev.activeMask |= ALERT_BIT_TEMP_HIGH;
      raiseSeverity(AlertSeverity::CRITICAL);
      appendSummary(ev.summary, sizeof(ev.summary), "Critical high temperature");
    } else if (tempC >= cfg.tempWarnHigh) {
      ev.activeMask |= ALERT_BIT_TEMP_HIGH;
      raiseSeverity(AlertSeverity::WARNING);
      appendSummary(ev.summary, sizeof(ev.summary), "Elevated temperature");
    } else if (tempC <= cfg.tempCritLow) {
      ev.activeMask |= ALERT_BIT_TEMP_LOW;
      raiseSeverity(AlertSeverity::CRITICAL);
      appendSummary(ev.summary, sizeof(ev.summary), "Critical low temperature");
    } else if (tempC <= cfg.tempWarnLow) {
      ev.activeMask |= ALERT_BIT_TEMP_LOW;
      raiseSeverity(AlertSeverity::WARNING);
      appendSummary(ev.summary, sizeof(ev.summary), "Low temperature");
    }

    if (humidityPct >= cfg.humidityCritHigh) {
      ev.activeMask |= ALERT_BIT_HUMIDITY_HIGH;
      raiseSeverity(AlertSeverity::CRITICAL);
      appendSummary(ev.summary, sizeof(ev.summary), "Critical high humidity");
    } else if (humidityPct >= cfg.humidityWarnHigh) {
      ev.activeMask |= ALERT_BIT_HUMIDITY_HIGH;
      raiseSeverity(AlertSeverity::WARNING);
      appendSummary(ev.summary, sizeof(ev.summary), "High humidity");
    } else if (humidityPct <= cfg.humidityCritLow) {
      ev.activeMask |= ALERT_BIT_HUMIDITY_LOW;
      raiseSeverity(AlertSeverity::CRITICAL);
      appendSummary(ev.summary, sizeof(ev.summary), "Critical low humidity");
    } else if (humidityPct <= cfg.humidityWarnLow) {
      ev.activeMask |= ALERT_BIT_HUMIDITY_LOW;
      raiseSeverity(AlertSeverity::WARNING);
      appendSummary(ev.summary, sizeof(ev.summary), "Low humidity");
    }
  }

  bool soilFault = !hasSoilRaw || soilRaw <= 0 || soilRaw >= 4095 || ((ev.faultFlags & FAULT_SOIL_ADC_FAULT) != 0);
  if (soilFault) {
    ev.faultFlags |= FAULT_SOIL_ADC_FAULT;
    ev.activeMask |= ALERT_BIT_SOIL_FAULT;
    raiseSeverity(AlertSeverity::CRITICAL);
    appendSummary(ev.summary, sizeof(ev.summary), "Soil sensor ADC fault");
  } else if (hasSoilPct) {
    if (soilPct <= cfg.soilCritLow) {
      ev.activeMask |= ALERT_BIT_SOIL_DRY;
      raiseSeverity(AlertSeverity::CRITICAL);
      appendSummary(ev.summary, sizeof(ev.summary), "Critical dry soil");
    } else if (soilPct <= cfg.soilWarnLow) {
      ev.activeMask |= ALERT_BIT_SOIL_DRY;
      raiseSeverity(AlertSeverity::WARNING);
      appendSummary(ev.summary, sizeof(ev.summary), "Low soil moisture");
    } else if (soilPct >= cfg.soilWarnHigh) {
      ev.activeMask |= ALERT_BIT_SOIL_WET;
      raiseSeverity(AlertSeverity::WARNING);
      appendSummary(ev.summary, sizeof(ev.summary), "Soil oversaturated");
    }
  }

  if (ev.summary[0] == '\0') {
    snprintf(ev.summary, sizeof(ev.summary), "All sensors normal");
  }

  ev.recommendedSleepSec = sleepIntervalForSeverity(cfg, ev.severity);
  return ev;
}

// Decides whether edge notifications (SMTP/Telegram/ntfy) should be sent now,
// preventing duplicate notification storms across deep-sleep cycles while
// allowing immediate escalation (e.g. WARNING -> CRITICAL or a new alert bit).
inline bool shouldDispatchEdgeNotification(
    const AlertEvaluation& ev,
    RtcAlertState& state,
    const RemoteConfig& cfg,
    uint32_t currentUtcEpoch) {
  initAlertStateIfNeeded(state);

  if (ev.severity == AlertSeverity::NORMAL || ev.activeMask == 0) {
    // Condition recovered; clear active mask so future anomalies alert immediately
    state.lastNotifiedMask = 0;
    state.lastNotifiedSeverity = static_cast<uint8_t>(AlertSeverity::NORMAL);
    return false;
  }

  bool hasNewCondition = (ev.activeMask & ~state.lastNotifiedMask) != 0;
  bool escalated = static_cast<uint8_t>(ev.severity) > state.lastNotifiedSeverity;

  if (hasNewCondition || escalated) {
    return true;
  }

  if (cfg.alertCooldownSec == 0) {
    return true;
  }

  bool clockValid = currentUtcEpoch >= SG_MIN_VALID_EPOCH && state.lastNotificationEpoch >= SG_MIN_VALID_EPOCH;
  if (clockValid) {
    if (currentUtcEpoch >= state.lastNotificationEpoch &&
        (currentUtcEpoch - state.lastNotificationEpoch) >= cfg.alertCooldownSec) {
      return true;
    }
    return false;
  }

  return state.elapsedSinceLastNotifySec >= cfg.alertCooldownSec;
}

inline void recordEdgeNotificationSent(
    const AlertEvaluation& ev,
    RtcAlertState& state,
    uint32_t currentUtcEpoch) {
  initAlertStateIfNeeded(state);
  state.lastNotifiedMask = ev.activeMask;
  state.lastNotifiedSeverity = static_cast<uint8_t>(ev.severity);
  state.lastNotificationEpoch = (currentUtcEpoch >= SG_MIN_VALID_EPOCH) ? currentUtcEpoch : 0;
  state.elapsedSinceLastNotifySec = 0;
}

#endif  // SMART_GARDEN_SMART_ALERTS_H
