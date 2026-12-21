#ifndef SMART_GARDEN_CONFIG_H
#define SMART_GARDEN_CONFIG_H

#include <stdint.h>
#include <string.h>

// =============================================================================
// FEATURE FLAGS & COMPILE-TIME SAFETY GUARDS
// =============================================================================

// Firmware version reported to backend
#define FIRMWARE_VERSION "2.0.0"

// Legacy InfluxDB integration retained as optional, DISABLED by default
#ifndef ENABLE_INFLUXDB
#define ENABLE_INFLUXDB 0
#endif

// Adaptive deep sleep toggle (set 0 only for continuous Serial Monitor bench debugging)
#ifndef ENABLE_DEEP_SLEEP
#define ENABLE_DEEP_SLEEP 1
#endif

// Verified TLS MUST remain enabled in production (no insecure TLS fallback!)
#ifndef PRODUCTION_TLS_STRICT
#define PRODUCTION_TLS_STRICT 1
#endif

// Local-only HTTP development flag (MUST remain 0 in production)
#ifndef ALLOW_LOCAL_HTTP_DEV
#define ALLOW_LOCAL_HTTP_DEV 0
#endif

#if PRODUCTION_TLS_STRICT && ALLOW_LOCAL_HTTP_DEV
#error "ALLOW_LOCAL_HTTP_DEV cannot be enabled when PRODUCTION_TLS_STRICT is 1."
#endif

// Default operating profile when server is unreachable on first boot:
//   0 = Power Saving Mode (900s / 300s / 120s)
//   1 = Demo Mode         (60s  / 30s  / 15s)
#ifndef DEFAULT_DEMO_PROFILE
#define DEFAULT_DEMO_PROFILE 0
#endif

// Validated bounds matching backend config/smart_garden.php
static constexpr uint32_t SG_MIN_SLEEP_SEC = 15;
static constexpr uint32_t SG_MAX_SLEEP_SEC = 86400;
static constexpr uint32_t SG_WIFI_TIMEOUT_MS = 15000;
static constexpr uint32_t SG_NTP_TIMEOUT_MS = 6000;
static constexpr uint32_t SG_HTTP_TIMEOUT_MS = 10000;
static constexpr uint32_t SG_DHT_WARMUP_MS = 2000;
static constexpr uint32_t SG_MIN_VALID_EPOCH = 1704067200UL;  // 2024-01-01T00:00:00Z
static constexpr uint8_t  SG_BATCH_SYNC_LIMIT = 10;
static constexpr uint16_t SG_OFFLINE_BUFFER_CAPACITY = 120;

// Sensor fault bitmask (identical to backend config/smart_garden.php)
static constexpr uint32_t FAULT_DHT_READ_FAILED  = 1u;
static constexpr uint32_t FAULT_DHT_OUT_OF_RANGE = 2u;
static constexpr uint32_t FAULT_SOIL_ADC_FAULT   = 4u;
static constexpr uint32_t FAULT_POT_FAULT        = 8u;

enum class AlertSeverity : uint8_t {
  NORMAL = 0,
  WARNING = 1,
  CRITICAL = 2,
};

struct RemoteConfig {
  uint32_t magic;
  uint32_t version;
  bool isDemoProfile;

  // Adaptive deep sleep intervals (seconds)
  uint32_t sleepNormalSec;
  uint32_t sleepWarningSec;
  uint32_t sleepCriticalSec;

  // Soil calibration (provisional until verified with physical sensor)
  uint16_t soilDryRaw;
  uint16_t soilWetRaw;
  bool soilCalibrationVerified;

  // Temperature thresholds (C)
  float tempCritLow;
  float tempWarnLow;
  float tempWarnHigh;
  float tempCritHigh;

  // Humidity thresholds (%)
  float humidityCritLow;
  float humidityWarnLow;
  float humidityWarnHigh;
  float humidityCritHigh;

  // Calibrated soil moisture thresholds (%)
  float soilCritLow;
  float soilWarnLow;
  float soilWarnHigh;

  // Explainable Plant Health Score weights (must sum to 100)
  uint8_t weightSoil;
  uint8_t weightTemp;
  uint8_t weightHumidity;

  // Edge notification channels & cooldown
  bool emailEnabled;
  bool telegramEnabled;
  bool ntfyEnabled;
  uint32_t alertCooldownSec;
};

static constexpr uint32_t SG_CONFIG_MAGIC = 0x53474346UL;  // 'SGCF'

inline RemoteConfig makeDefaultConfig(bool demoProfile = (DEFAULT_DEMO_PROFILE != 0)) {
  RemoteConfig cfg{};
  cfg.magic = SG_CONFIG_MAGIC;
  cfg.version = 0;  // 0 indicates local default not yet synced from server
  cfg.isDemoProfile = demoProfile;

  if (demoProfile) {
    cfg.sleepNormalSec = 60;
    cfg.sleepWarningSec = 30;
    cfg.sleepCriticalSec = 15;
    cfg.alertCooldownSec = 120;
  } else {
    cfg.sleepNormalSec = 900;
    cfg.sleepWarningSec = 300;
    cfg.sleepCriticalSec = 120;
    cfg.alertCooldownSec = 1800;
  }

  // Provisional defaults — verify with physical soil moisture sensor
  cfg.soilDryRaw = 3200;
  cfg.soilWetRaw = 1200;
  cfg.soilCalibrationVerified = false;

  cfg.tempCritLow = 5.0f;
  cfg.tempWarnLow = 12.0f;
  cfg.tempWarnHigh = 32.0f;
  cfg.tempCritHigh = 38.0f;

  cfg.humidityCritLow = 20.0f;
  cfg.humidityWarnLow = 30.0f;
  cfg.humidityWarnHigh = 80.0f;
  cfg.humidityCritHigh = 90.0f;

  cfg.soilCritLow = 20.0f;
  cfg.soilWarnLow = 35.0f;
  cfg.soilWarnHigh = 85.0f;

  cfg.weightSoil = 50;
  cfg.weightTemp = 30;
  cfg.weightHumidity = 20;

  cfg.emailEnabled = true;
  cfg.telegramEnabled = true;
  cfg.ntfyEnabled = true;

  return cfg;
}

inline bool validateRemoteConfig(const RemoteConfig& c) {
  if (c.magic != SG_CONFIG_MAGIC) return false;

  if (c.sleepCriticalSec < SG_MIN_SLEEP_SEC || c.sleepNormalSec > SG_MAX_SLEEP_SEC) return false;
  if (c.sleepCriticalSec > c.sleepWarningSec || c.sleepWarningSec > c.sleepNormalSec) return false;

  if (c.soilDryRaw == c.soilWetRaw || c.soilDryRaw == 0 || c.soilDryRaw >= 4095 || c.soilWetRaw == 0 || c.soilWetRaw >= 4095) {
    return false;
  }

  if (!(c.tempCritLow < c.tempWarnLow && c.tempWarnLow < c.tempWarnHigh && c.tempWarnHigh < c.tempCritHigh)) {
    return false;
  }

  if (!(c.humidityCritLow < c.humidityWarnLow && c.humidityWarnLow < c.humidityWarnHigh && c.humidityWarnHigh < c.humidityCritHigh)) {
    return false;
  }

  if (!(c.soilCritLow < c.soilWarnLow && c.soilWarnLow < c.soilWarnHigh)) {
    return false;
  }

  if ((static_cast<uint16_t>(c.weightSoil) + c.weightTemp + c.weightHumidity) != 100) {
    return false;
  }

  if (c.alertCooldownSec > SG_MAX_SLEEP_SEC) return false;

  return true;
}

inline uint32_t sleepIntervalForSeverity(const RemoteConfig& cfg, AlertSeverity sev) {
  uint32_t sec = cfg.sleepNormalSec;
  if (sev == AlertSeverity::CRITICAL) {
    sec = cfg.sleepCriticalSec;
  } else if (sev == AlertSeverity::WARNING) {
    sec = cfg.sleepWarningSec;
  }
  if (sec < SG_MIN_SLEEP_SEC) sec = SG_MIN_SLEEP_SEC;
  if (sec > SG_MAX_SLEEP_SEC) sec = SG_MAX_SLEEP_SEC;
  return sec;
}

inline const char* severityToString(AlertSeverity sev) {
  switch (sev) {
    case AlertSeverity::CRITICAL: return "critical";
    case AlertSeverity::WARNING:  return "warning";
    default:                      return "normal";
  }
}

#endif  // SMART_GARDEN_CONFIG_H
