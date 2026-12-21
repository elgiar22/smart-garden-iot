/*
 * =============================================================================
 * Smart Garden IoT — Standalone ESP32 Arduino IDE Sketch (Smart_Garden.ino)
 * =============================================================================
 *
 * Single self-contained Arduino IDE sketch merging:
 *   1. Preserved team integrations: DHT11, power-gated Soil Moisture,
 *      Potentiometer, ReadyMail SMTP, CallMeBot Telegram, ntfy, and optional
 *      legacy InfluxDB (disabled by default: ENABLE_INFLUXDB 0).
 *   2. Self-hosted Laravel 13 REST API client (verified TLS in production,
 *      config-first wakeup, modular sendToAPI(), explicit-ack batch sync,
 *      heartbeat, and diagnostics).
 *   3. Adaptive Deep Sleep with Demo Mode (60/30/15s) & Power Saving Mode
 *      (900/300/120s), RTC_DATA_ATTR state persistence (zero flash wear).
 *   4. Explainable Plant Health Score (0-100 environmental heuristic, NOT a
 *      scientifically validated botanical diagnosis) & provisional calibration.
 *   5. Smart Alerts with sensor fault detection, cross-sleep cooldown/dedup,
 *      and backend alert ownership (merges notified_channels).
 *   6. Flash-wear-aware LittleFS Offline Ring Buffer (max 120 records; zero
 *      flash writes during normal online cycles; removes only server-acked IDs).
 *
 * REQUIRED ARDUINO IDE SETUP:
 *   - Board Manager: "esp32" by Espressif Systems (select your ESP32 board,
 *     e.g., ESP32 Dev Module)
 *   - Library Manager (install these libraries):
 *       1. DHT sensor library (by Adafruit)
 *       2. Adafruit Unified Sensor (by Adafruit)
 *       3. ArduinoJson (v7.x by Benoit Blanchon)
 *       4. ReadyMail (by Mobizt) — for preserved SMTP email notifications
 *       5. ESP8266 Influxdb (by Tobias Schurg) — ONLY if ENABLE_INFLUXDB == 1
 *   - Built-in ESP32 core libraries used automatically:
 *       WiFi, WiFiClientSecure, HTTPClient, LittleFS, time, esp_sleep
 *
 * IMPORTANT — HARDWARE PINS NOT GUESSED:
 *   Pin assignments depend on the physical board.
 *   Fill in your team's exact GPIO pins in Section 1 below
 *   (and verify readSoilRaw / readPotentiometer match your original logic),
 *   then set PINS_VERIFIED_FROM_ORIGINAL_SKETCH to 1 before compiling/flashing.
 * =============================================================================
 */

// =============================================================================
// SECTION 1: HARDWARE GPIO PIN ASSIGNMENTS (FILL FROM ORIGINAL TEAM SKETCH)
// =============================================================================

#define PINS_VERIFIED_FROM_ORIGINAL_SKETCH 0

#define DHTPIN          -1      // Replace with your team's DHT11 GPIO pin
#define DHTTYPE         DHT11
#define SOIL_POWER_PIN  -1      // Replace with your team's soil sensor power pin
#define SOIL_ADC_PIN    -1      // Replace with your team's soil sensor ADC pin (ADC1 recommended)
#define POT_ADC_PIN     -1      // Replace with your team's potentiometer ADC pin (ADC1 recommended)

#if !PINS_VERIFIED_FROM_ORIGINAL_SKETCH
#error "Set DHTPIN, SOIL_POWER_PIN, SOIL_ADC_PIN, and POT_ADC_PIN from your original team sketch, then set PINS_VERIFIED_FROM_ORIGINAL_SKETCH to 1."
#endif

// =============================================================================
// SECTION 2: PRIVATE CREDENTIALS & SERVER CONFIGURATION (REPLACE PLACEHOLDERS)
// =============================================================================
// Keep real secrets out of shared/tracked repositories!

// Wi-Fi Credentials
#define WIFI_SSID               "YOUR_WIFI_SSID"
#define WIFI_PASSWORD           "YOUR_WIFI_PASSWORD"

// Self-Hosted Smart Garden Laravel API (HTTPS with verified TLS required in production)
#define API_BASE_URL            "https://garden.yourdomain.example"
#define DEVICE_UID              "your-device-uid"
#define DEVICE_API_TOKEN        "sg_replace_with_one_time_token_from_dashboard"

// Root CA Certificate in PEM format (e.g., Let's Encrypt ISRG Root X1)
// Required when PRODUCTION_TLS_STRICT == 1. Do NOT use setInsecure() in production.
static const char API_ROOT_CA_PEM[] = R"EOF(
-----BEGIN CERTIFICATE-----
REPLACE_WITH_YOUR_SERVER_ROOT_CA_PEM_CERTIFICATE_E_G_ISRG_ROOT_X1
-----END CERTIFICATE-----
)EOF";

// SMTP Email (ReadyMail — preserved from original team firmware)
#define SMTP_HOST               "smtp.gmail.com"
#define SMTP_PORT               465
#define sender_email            "your-sender@example.com"
#define sender_password         "your-smtp-app-password"
#define Recipient_name          "Demo Recipient"
#define Recipient_email         "your-recipient@example.com"

// Telegram via CallMeBot (preserved from original team firmware)
#define TELEGRAM_USER           "@your_telegram_username"

// ntfy Push Notifications (preserved from original team firmware)
#define NTFY_TOPIC              "your-private-smart-garden-topic"

// Optional Legacy InfluxDB (DISABLED by default — set ENABLE_INFLUXDB 1 to use)
#define INFLUXDB_URL            "https://your-legacy-influxdb.example"
#define INFLUXDB_TOKEN          "YOUR_INFLUXDB_TOKEN"
#define INFLUXDB_ORG            "your-org"
#define INFLUXDB_BUCKET         "your-bucket"

// =============================================================================
// SECTION 3: FEATURE FLAGS & COMPILE-TIME SAFETY GUARDS
// =============================================================================

#define FIRMWARE_VERSION        "2.0.0-standalone"

// Legacy InfluxDB retained as optional, DISABLED by default
#define ENABLE_INFLUXDB         0

// Adaptive deep sleep (set 0 only for continuous Serial Monitor bench debugging)
#define ENABLE_DEEP_SLEEP       1

// Verified TLS MUST stay 1 in production (no insecure TLS fallback!)
#define PRODUCTION_TLS_STRICT   1

// Local-only HTTP bench testing flag (MUST stay 0 in production)
#define ALLOW_LOCAL_HTTP_DEV    0

#if PRODUCTION_TLS_STRICT && ALLOW_LOCAL_HTTP_DEV
#error "ALLOW_LOCAL_HTTP_DEV cannot be enabled when PRODUCTION_TLS_STRICT is 1."
#endif

// Local fallback operating profile when server is unreachable on first boot:
//   0 = Power Saving Mode (900s / 300s / 120s, cooldown 1800s)
//   1 = Demo Mode         (60s  / 30s  / 15s,  cooldown 120s)
#define DEFAULT_DEMO_PROFILE    0

// =============================================================================
// SECTION 4: STANDARD & ARDUINO LIBRARY INCLUDES
// =============================================================================

#include <Arduino.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <LittleFS.h>
#include <ArduinoJson.h>
#include <DHT.h>
#include <esp_sleep.h>
#include <esp_system.h>
#include <math.h>
#include <stdint.h>
#include <stdio.h>
#include <string.h>
#include <time.h>

#define ENABLE_SMTP
#include <ReadyMail.h>

#if ENABLE_INFLUXDB
#include <InfluxDbClient.h>
#include <InfluxDbCloud.h>
#endif

// =============================================================================
// SECTION 5: SHARED CONSTANTS, REMOTE CONFIG & VALIDATION
// =============================================================================

static constexpr uint32_t SG_MIN_SLEEP_SEC           = 15;
static constexpr uint32_t SG_MAX_SLEEP_SEC           = 86400;
static constexpr uint32_t SG_WIFI_TIMEOUT_MS         = 15000;
static constexpr uint32_t SG_NTP_TIMEOUT_MS          = 6000;
static constexpr uint32_t SG_HTTP_TIMEOUT_MS         = 10000;
static constexpr uint32_t SG_DHT_WARMUP_MS           = 2000;
static constexpr uint32_t SG_MIN_VALID_EPOCH         = 1704067200UL;  // 2024-01-01T00:00:00Z
static constexpr uint8_t  SG_BATCH_SYNC_LIMIT        = 10;
static constexpr uint16_t SG_OFFLINE_BUFFER_CAPACITY = 120;

// Sensor fault bitmask (identical to Laravel backend config/smart_garden.php)
static constexpr uint32_t FAULT_DHT_READ_FAILED      = 1u;
static constexpr uint32_t FAULT_DHT_OUT_OF_RANGE     = 2u;
static constexpr uint32_t FAULT_SOIL_ADC_FAULT       = 4u;
static constexpr uint32_t FAULT_POT_FAULT            = 8u;

// Alert bitmask for cross-deep-sleep RTC deduplication
static constexpr uint16_t ALERT_BIT_DHT_FAULT        = 1u << 0;
static constexpr uint16_t ALERT_BIT_SOIL_FAULT       = 1u << 1;
static constexpr uint16_t ALERT_BIT_TEMP_HIGH        = 1u << 2;
static constexpr uint16_t ALERT_BIT_TEMP_LOW         = 1u << 3;
static constexpr uint16_t ALERT_BIT_HUMIDITY_HIGH    = 1u << 4;
static constexpr uint16_t ALERT_BIT_HUMIDITY_LOW     = 1u << 5;
static constexpr uint16_t ALERT_BIT_SOIL_DRY         = 1u << 6;
static constexpr uint16_t ALERT_BIT_SOIL_WET         = 1u << 7;

static constexpr uint32_t SG_CONFIG_MAGIC            = 0x53474346UL;  // 'SGCF'
static constexpr uint32_t SG_ALERT_RTC_MAGIC         = 0x5347414CUL;  // 'SGAL'
static constexpr uint32_t SG_POWER_RTC_MAGIC         = 0x53475057UL;  // 'SGPW'
static constexpr uint32_t SG_BUFFER_FILE_MAGIC       = 0x53474246UL;  // 'SGBF'
static constexpr uint16_t SG_BUFFER_FILE_VERSION     = 1;

static constexpr const char* SG_BUFFER_FILE_PATH     = "/sg_offline_buf.bin";
static constexpr const char* SG_CONFIG_FILE_PATH     = "/sg_remote_cfg.bin";

enum class AlertSeverity : uint8_t {
  NORMAL   = 0,
  WARNING  = 1,
  CRITICAL = 2,
};

struct RemoteConfig {
  uint32_t magic;
  uint32_t version;
  bool     isDemoProfile;

  // Adaptive deep sleep intervals (seconds)
  uint32_t sleepNormalSec;
  uint32_t sleepWarningSec;
  uint32_t sleepCriticalSec;

  // Soil calibration (PROVISIONAL until verified with physical sensor)
  uint16_t soilDryRaw;
  uint16_t soilWetRaw;
  bool     soilCalibrationVerified;

  // Temperature thresholds (C)
  float    tempCritLow;
  float    tempWarnLow;
  float    tempWarnHigh;
  float    tempCritHigh;

  // Humidity thresholds (%)
  float    humidityCritLow;
  float    humidityWarnLow;
  float    humidityWarnHigh;
  float    humidityCritHigh;

  // Calibrated soil moisture thresholds (%)
  float    soilCritLow;
  float    soilWarnLow;
  float    soilWarnHigh;

  // Explainable Plant Health Score heuristic weights (sum to 100)
  uint8_t  weightSoil;
  uint8_t  weightTemp;
  uint8_t  weightHumidity;

  // Edge notification channels & cooldown
  bool     emailEnabled;
  bool     telegramEnabled;
  bool     ntfyEnabled;
  uint32_t alertCooldownSec;
};

struct PlantHealthResult {
  bool        soilPctValid;
  float       soilPct;
  bool        scoreValid;
  uint8_t     score;      // 0..100 heuristic indicator (not a botanical diagnosis)
  const char* status;     // "healthy" | "warning" | "critical" | "unknown"
};

struct AlertEvaluation {
  AlertSeverity severity;
  uint16_t      activeMask;
  uint32_t      faultFlags;
  uint32_t      recommendedSleepSec;
  char          summary[192];
};

struct RtcAlertState {
  uint32_t magic;
  uint16_t lastNotifiedMask;
  uint8_t  lastNotifiedSeverity;
  uint32_t lastNotificationEpoch;
  uint32_t elapsedSinceLastNotifySec;
};

struct RtcPowerState {
  uint32_t      magic;
  uint32_t      bootNonce;           // Hardware TRNG nonce per cold boot / power loss
  uint32_t      readingSeq;          // Monotonic sequence across deep-sleep cycles
  uint32_t      lastSleptSec;
  uint16_t      consecutiveOffline;
  uint16_t      reserved;
  RemoteConfig  cachedConfig;
  RtcAlertState alertState;
};

struct BufferedReading {
  char     clientReadingId[64];
  uint32_t recordedAtEpoch;          // 0 = missing/unreliable (sent as JSON null)
  uint8_t  hasTemp;
  uint8_t  hasHumidity;
  uint8_t  hasSoilRaw;
  uint8_t  hasPotRaw;
  uint8_t  hasHealthScore;
  uint8_t  healthScore;
  uint8_t  alertLevel;
  uint8_t  reserved;
  float    temperatureC;
  float    humidityPct;
  int16_t  soilRaw;
  int16_t  potentiometerRaw;
  int16_t  wifiRssi;
  int16_t  reserved2;
  uint32_t sensorFaultFlags;
  uint32_t configVersionUsed;
  uint32_t sleepSecApplied;
};

struct OfflineBufferHeader {
  uint32_t magic;
  uint16_t version;
  uint16_t count;
};

static RemoteConfig makeDefaultConfig(bool demoProfile = (DEFAULT_DEMO_PROFILE != 0)) {
  RemoteConfig cfg{};
  cfg.magic = SG_CONFIG_MAGIC;
  cfg.version = 0;
  cfg.isDemoProfile = demoProfile;

  if (demoProfile) {
    cfg.sleepNormalSec   = 60;
    cfg.sleepWarningSec  = 30;
    cfg.sleepCriticalSec = 15;
    cfg.alertCooldownSec = 120;
  } else {
    cfg.sleepNormalSec   = 900;
    cfg.sleepWarningSec  = 300;
    cfg.sleepCriticalSec = 120;
    cfg.alertCooldownSec = 1800;
  }

  // Provisional defaults — verify dry & wet ADC values with physical sensor
  cfg.soilDryRaw = 3200;
  cfg.soilWetRaw = 1200;
  cfg.soilCalibrationVerified = false;

  cfg.tempCritLow  = 5.0f;
  cfg.tempWarnLow  = 12.0f;
  cfg.tempWarnHigh = 32.0f;
  cfg.tempCritHigh = 38.0f;

  cfg.humidityCritLow  = 20.0f;
  cfg.humidityWarnLow  = 30.0f;
  cfg.humidityWarnHigh = 80.0f;
  cfg.humidityCritHigh = 90.0f;

  cfg.soilCritLow  = 20.0f;
  cfg.soilWarnLow  = 35.0f;
  cfg.soilWarnHigh = 85.0f;

  cfg.weightSoil     = 50;
  cfg.weightTemp     = 30;
  cfg.weightHumidity = 20;

  cfg.emailEnabled    = true;
  cfg.telegramEnabled = true;
  cfg.ntfyEnabled     = true;
  return cfg;
}

static bool validateRemoteConfig(const RemoteConfig& c) {
  if (c.magic != SG_CONFIG_MAGIC) return false;
  if (c.sleepCriticalSec < SG_MIN_SLEEP_SEC || c.sleepNormalSec > SG_MAX_SLEEP_SEC) return false;
  if (c.sleepCriticalSec > c.sleepWarningSec || c.sleepWarningSec > c.sleepNormalSec) return false;
  if (c.soilDryRaw == c.soilWetRaw || c.soilDryRaw == 0 || c.soilDryRaw >= 4095 || c.soilWetRaw == 0 || c.soilWetRaw >= 4095) return false;
  if (!(c.tempCritLow < c.tempWarnLow && c.tempWarnLow < c.tempWarnHigh && c.tempWarnHigh < c.tempCritHigh)) return false;
  if (!(c.humidityCritLow < c.humidityWarnLow && c.humidityWarnLow < c.humidityWarnHigh && c.humidityWarnHigh < c.humidityCritHigh)) return false;
  if (!(c.soilCritLow < c.soilWarnLow && c.soilWarnLow < c.soilWarnHigh)) return false;
  if ((static_cast<uint16_t>(c.weightSoil) + c.weightTemp + c.weightHumidity) != 100) return false;
  if (c.alertCooldownSec > SG_MAX_SLEEP_SEC) return false;
  return true;
}

static uint32_t sleepIntervalForSeverity(const RemoteConfig& cfg, AlertSeverity sev) {
  uint32_t sec = cfg.sleepNormalSec;
  if (sev == AlertSeverity::CRITICAL) sec = cfg.sleepCriticalSec;
  else if (sev == AlertSeverity::WARNING) sec = cfg.sleepWarningSec;
  if (sec < SG_MIN_SLEEP_SEC) sec = SG_MIN_SLEEP_SEC;
  if (sec > SG_MAX_SLEEP_SEC) sec = SG_MAX_SLEEP_SEC;
  return sec;
}

static const char* severityToString(AlertSeverity sev) {
  switch (sev) {
    case AlertSeverity::CRITICAL: return "critical";
    case AlertSeverity::WARNING:  return "warning";
    default:                      return "normal";
  }
}

// =============================================================================
// SECTION 6: PLANT HEALTH SCORE HEURISTIC (MATCHES LARAVEL BACKEND IDENTICALLY)
// =============================================================================

static bool calibrateSoilMoisture(int soilRaw, const RemoteConfig& cfg, float& outPct) {
  if (soilRaw <= 0 || soilRaw >= 4095 || cfg.soilDryRaw == cfg.soilWetRaw) {
    return false;
  }
  float pct = (static_cast<float>(cfg.soilDryRaw - soilRaw) /
               static_cast<float>(static_cast<int>(cfg.soilDryRaw) - static_cast<int>(cfg.soilWetRaw))) * 100.0f;
  if (pct < 0.0f) pct = 0.0f;
  if (pct > 100.0f) pct = 100.0f;
  outPct = roundf(pct * 100.0f) / 100.0f;
  return true;
}

static float scoreSoilComponent(float soilPct, const RemoteConfig& cfg) {
  if (soilPct >= cfg.soilWarnLow && soilPct <= cfg.soilWarnHigh) return 100.0f;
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

static float scoreBandComponent(float value, float critLow, float warnLow, float warnHigh, float critHigh) {
  if (value >= warnLow && value <= warnHigh) return 100.0f;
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

static PlantHealthResult evaluatePlantHealth(
    bool hasTemp, float tempC,
    bool hasHumidity, float humidityPct,
    bool hasSoilRaw, int soilRaw,
    const RemoteConfig& cfg,
    uint32_t faultFlags = 0) {
  PlantHealthResult res{};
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
    int rounded = static_cast<int>(roundf(weightedSum / static_cast<float>(activeWeight)));
    if (rounded < 0) rounded = 0;
    if (rounded > 100) rounded = 100;
    res.scoreValid = true;
    res.score = static_cast<uint8_t>(rounded);
    res.status = (res.score >= 75) ? "healthy" : (res.score >= 45 ? "warning" : "critical");
  }
  return res;
}

// =============================================================================
// SECTION 7: SMART ALERTS & CROSS-DEEP-SLEEP COOLDOWN / DEDUPLICATION
// =============================================================================

static void initAlertStateIfNeeded(RtcAlertState& state) {
  if (state.magic != SG_ALERT_RTC_MAGIC) {
    state.magic = SG_ALERT_RTC_MAGIC;
    state.lastNotifiedMask = 0;
    state.lastNotifiedSeverity = static_cast<uint8_t>(AlertSeverity::NORMAL);
    state.lastNotificationEpoch = 0;
    state.elapsedSinceLastNotifySec = 0xFFFFFFFFUL;
  }
}

static void advanceAlertFallbackClock(RtcAlertState& state, uint32_t sleptSec) {
  initAlertStateIfNeeded(state);
  if (state.elapsedSinceLastNotifySec < 0xF0000000UL) {
    state.elapsedSinceLastNotifySec += sleptSec;
  }
}

static void appendSummary(char* buf, size_t bufSize, const char* text) {
  size_t len = strlen(buf);
  if (len >= bufSize - 1) return;
  if (len > 0) snprintf(buf + len, bufSize - len, "; %s", text);
  else snprintf(buf, bufSize, "%s", text);
}

static AlertEvaluation evaluateAlerts(
    bool hasTemp, float tempC,
    bool hasHumidity, float humidityPct,
    bool hasSoilRaw, int soilRaw,
    bool hasSoilPct, float soilPct,
    const RemoteConfig& cfg,
    uint32_t reportedFaultFlags = 0) {
  AlertEvaluation ev{};
  ev.severity = AlertSeverity::NORMAL;
  ev.faultFlags = reportedFaultFlags;
  ev.summary[0] = '\0';

  auto raiseSeverity = [&](AlertSeverity s) {
    if (static_cast<uint8_t>(s) > static_cast<uint8_t>(ev.severity)) ev.severity = s;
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

  if (ev.summary[0] == '\0') snprintf(ev.summary, sizeof(ev.summary), "All sensors normal");
  ev.recommendedSleepSec = sleepIntervalForSeverity(cfg, ev.severity);
  return ev;
}

static bool shouldDispatchEdgeNotification(
    const AlertEvaluation& ev,
    RtcAlertState& state,
    const RemoteConfig& cfg,
    uint32_t currentUtcEpoch) {
  initAlertStateIfNeeded(state);

  if (ev.severity == AlertSeverity::NORMAL || ev.activeMask == 0) {
    state.lastNotifiedMask = 0;
    state.lastNotifiedSeverity = static_cast<uint8_t>(AlertSeverity::NORMAL);
    return false;
  }

  bool hasNewCondition = (ev.activeMask & ~state.lastNotifiedMask) != 0;
  bool escalated = static_cast<uint8_t>(ev.severity) > state.lastNotifiedSeverity;
  if (hasNewCondition || escalated || cfg.alertCooldownSec == 0) {
    return true;
  }

  bool clockValid = currentUtcEpoch >= SG_MIN_VALID_EPOCH && state.lastNotificationEpoch >= SG_MIN_VALID_EPOCH;
  if (clockValid) {
    return currentUtcEpoch >= state.lastNotificationEpoch &&
           (currentUtcEpoch - state.lastNotificationEpoch) >= cfg.alertCooldownSec;
  }
  return state.elapsedSinceLastNotifySec >= cfg.alertCooldownSec;
}

static void recordEdgeNotificationSent(
    const AlertEvaluation& ev,
    RtcAlertState& state,
    uint32_t currentUtcEpoch) {
  initAlertStateIfNeeded(state);
  state.lastNotifiedMask = ev.activeMask;
  state.lastNotifiedSeverity = static_cast<uint8_t>(ev.severity);
  state.lastNotificationEpoch = (currentUtcEpoch >= SG_MIN_VALID_EPOCH) ? currentUtcEpoch : 0;
  state.elapsedSinceLastNotifySec = 0;
}

// =============================================================================
// SECTION 8: FLASH-WEAR-AWARE LITTLEFS OFFLINE BUFFER (EXPLICIT ACKS ONLY)
// =============================================================================

class OfflineBufferStore {
 public:
  OfflineBufferStore() : count_(0), dirty_(false) {}

  uint16_t count() const { return count_; }
  bool empty() const { return count_ == 0; }

  bool push(const BufferedReading& item) {
    if (item.clientReadingId[0] == '\0') return false;
    for (uint16_t i = 0; i < count_; ++i) {
      if (strncmp(items_[i].clientReadingId, item.clientReadingId, sizeof(item.clientReadingId)) == 0) {
        return false;
      }
    }
    if (count_ >= SG_OFFLINE_BUFFER_CAPACITY) {
      memmove(&items_[0], &items_[1], sizeof(BufferedReading) * (SG_OFFLINE_BUFFER_CAPACITY - 1));
      count_ = SG_OFFLINE_BUFFER_CAPACITY - 1;
    }
    items_[count_++] = item;
    dirty_ = true;
    return true;
  }

  uint16_t peekOldest(BufferedReading* out, uint16_t maxCount) const {
    uint16_t n = count_ < maxCount ? count_ : maxCount;
    for (uint16_t i = 0; i < n; ++i) out[i] = items_[i];
    return n;
  }

  uint16_t removeAcknowledged(const char* const* ackIds, size_t ackCount) {
    if (ackCount == 0 || count_ == 0) return 0;
    uint16_t writeIdx = 0;
    uint16_t removed = 0;
    for (uint16_t readIdx = 0; readIdx < count_; ++readIdx) {
      bool acked = false;
      for (size_t a = 0; a < ackCount; ++a) {
        if (ackIds[a] != nullptr &&
            strncmp(items_[readIdx].clientReadingId, ackIds[a], sizeof(items_[readIdx].clientReadingId)) == 0) {
          acked = true;
          break;
        }
      }
      if (acked) {
        removed++;
      } else {
        if (writeIdx != readIdx) items_[writeIdx] = items_[readIdx];
        writeIdx++;
      }
    }
    if (removed > 0) {
      count_ = writeIdx;
      dirty_ = true;
    }
    return removed;
  }

  bool loadFromLittleFS() {
    count_ = 0;
    dirty_ = false;
    if (!LittleFS.exists(SG_BUFFER_FILE_PATH)) return true;

    File f = LittleFS.open(SG_BUFFER_FILE_PATH, FILE_READ);
    if (!f) return false;

    OfflineBufferHeader hdr{};
    if (f.read(reinterpret_cast<uint8_t*>(&hdr), sizeof(hdr)) != sizeof(hdr) ||
        hdr.magic != SG_BUFFER_FILE_MAGIC ||
        hdr.version != SG_BUFFER_FILE_VERSION ||
        hdr.count > SG_OFFLINE_BUFFER_CAPACITY) {
      f.close();
      LittleFS.remove(SG_BUFFER_FILE_PATH);
      return false;
    }

    if (hdr.count > 0) {
      size_t bytesNeeded = sizeof(BufferedReading) * hdr.count;
      if (f.read(reinterpret_cast<uint8_t*>(items_), bytesNeeded) != bytesNeeded) {
        f.close();
        count_ = 0;
        return false;
      }
      count_ = hdr.count;
    }
    f.close();
    return true;
  }

  // Writes to LittleFS ONLY when dirty_ == true (zero flash writes when online!)
  bool saveToLittleFSIfDirty() {
    if (!dirty_) return true;
    if (count_ == 0) {
      if (LittleFS.exists(SG_BUFFER_FILE_PATH)) LittleFS.remove(SG_BUFFER_FILE_PATH);
      dirty_ = false;
      return true;
    }
    File f = LittleFS.open(SG_BUFFER_FILE_PATH, FILE_WRITE);
    if (!f) return false;

    OfflineBufferHeader hdr{SG_BUFFER_FILE_MAGIC, SG_BUFFER_FILE_VERSION, count_};
    bool ok = (f.write(reinterpret_cast<const uint8_t*>(&hdr), sizeof(hdr)) == sizeof(hdr));
    if (ok) {
      size_t bytes = sizeof(BufferedReading) * count_;
      ok = (f.write(reinterpret_cast<const uint8_t*>(items_), bytes) == bytes);
    }
    f.flush();
    f.close();
    if (ok) dirty_ = false;
    return ok;
  }

 private:
  BufferedReading items_[SG_OFFLINE_BUFFER_CAPACITY];
  uint16_t count_;
  bool dirty_;
};

static bool loadConfigFromLittleFS(RemoteConfig& outCfg) {
  if (!LittleFS.exists(SG_CONFIG_FILE_PATH)) return false;
  File f = LittleFS.open(SG_CONFIG_FILE_PATH, FILE_READ);
  if (!f) return false;
  RemoteConfig candidate{};
  bool ok = (f.read(reinterpret_cast<uint8_t*>(&candidate), sizeof(candidate)) == sizeof(candidate));
  f.close();
  if (ok && validateRemoteConfig(candidate)) {
    outCfg = candidate;
    return true;
  }
  return false;
}

static bool saveConfigToLittleFS(const RemoteConfig& cfg) {
  if (!validateRemoteConfig(cfg)) return false;
  File f = LittleFS.open(SG_CONFIG_FILE_PATH, FILE_WRITE);
  if (!f) return false;
  bool ok = (f.write(reinterpret_cast<const uint8_t*>(&cfg), sizeof(cfg)) == sizeof(cfg));
  f.flush();
  f.close();
  return ok;
}

// =============================================================================
// SECTION 9: ADAPTIVE DEEP SLEEP & RTC POWER STATE
// =============================================================================

static void initRtcPowerState(RtcPowerState& state, uint32_t hardwareRandomNonce) {
  if (state.magic != SG_POWER_RTC_MAGIC) {
    state.magic = SG_POWER_RTC_MAGIC;
    state.bootNonce = hardwareRandomNonce != 0 ? hardwareRandomNonce : 0xA5A55A5AUL;
    state.readingSeq = 0;
    state.lastSleptSec = 0;
    state.consecutiveOffline = 0;
    state.cachedConfig = makeDefaultConfig();
    state.alertState.magic = 0;
    initAlertStateIfNeeded(state.alertState);
  } else {
    advanceAlertFallbackClock(state.alertState, state.lastSleptSec);
  }
  state.readingSeq++;
}

static void formatUniqueReadingId(
    char* out, size_t outSize,
    const char* deviceUid,
    uint32_t bootNonce,
    uint32_t readingSeq,
    uint16_t randomSalt) {
  snprintf(
      out, outSize, "%s-%08lx-%04x-%lu",
      deviceUid != nullptr ? deviceUid : "esp32",
      static_cast<unsigned long>(bootNonce),
      static_cast<unsigned int>(randomSalt),
      static_cast<unsigned long>(readingSeq));
}

static uint32_t computeOfflineBackoffSleepSec(const RemoteConfig& cfg, uint16_t consecutiveOffline) {
  uint32_t base = cfg.sleepWarningSec;
  if (consecutiveOffline >= 4) base = cfg.sleepNormalSec;
  else if (consecutiveOffline >= 2) {
    uint32_t doubled = cfg.sleepWarningSec * 2;
    base = doubled < cfg.sleepNormalSec ? doubled : cfg.sleepNormalSec;
  }
  if (base < SG_MIN_SLEEP_SEC) base = SG_MIN_SLEEP_SEC;
  if (base > SG_MAX_SLEEP_SEC) base = SG_MAX_SLEEP_SEC;
  return base;
}

static void enterAdaptiveDeepSleep(uint32_t sleepSec, int soilPowerPin, RtcPowerState& rtcState) {
  if (sleepSec < SG_MIN_SLEEP_SEC) sleepSec = SG_MIN_SLEEP_SEC;
  if (sleepSec > SG_MAX_SLEEP_SEC) sleepSec = SG_MAX_SLEEP_SEC;

  rtcState.lastSleptSec = sleepSec;
  digitalWrite(soilPowerPin, LOW);

  WiFi.disconnect(true, false);
  WiFi.mode(WIFI_OFF);

  Serial.printf("[POWER] Entering adaptive deep sleep for %lu seconds...\n",
                static_cast<unsigned long>(sleepSec));
  Serial.flush();

  esp_sleep_enable_timer_wakeup(static_cast<uint64_t>(sleepSec) * 1000000ULL);
  esp_deep_sleep_start();
}

// =============================================================================
// SECTION 10: VERIFIED-TLS LARAVEL REST API CLIENT
// =============================================================================

static bool formatIso8601Utc(uint32_t epochSec, char* out, size_t outSize) {
  if (epochSec < SG_MIN_VALID_EPOCH) return false;
  time_t raw = static_cast<time_t>(epochSec);
  struct tm utc{};
  gmtime_r(&raw, &utc);
  return strftime(out, outSize, "%Y-%m-%dT%H:%M:%SZ", &utc) > 0;
}

static bool beginApiHttp(HTTPClient& http, WiFiClientSecure& secureClient, WiFiClient& plainClient, const String& path) {
  String base = String(API_BASE_URL);
  while (base.endsWith("/")) base.remove(base.length() - 1);
  String fullUrl = base + path;

  http.setConnectTimeout(SG_HTTP_TIMEOUT_MS);
  http.setTimeout(SG_HTTP_TIMEOUT_MS);

  if (fullUrl.startsWith("https://")) {
    secureClient.setCACert(API_ROOT_CA_PEM);
    if (!http.begin(secureClient, fullUrl)) return false;
  } else {
#if PRODUCTION_TLS_STRICT
    Serial.println("[API] Refused non-HTTPS URL while PRODUCTION_TLS_STRICT=1.");
    return false;
#else
    if (!http.begin(plainClient, fullUrl)) return false;
#endif
  }

  http.addHeader("Authorization", String("Bearer ") + DEVICE_API_TOKEN);
  http.addHeader("Accept", "application/json");
  http.addHeader("Content-Type", "application/json");
  return true;
}

static bool fetchRemoteConfig(RemoteConfig& activeCfg, bool& configChanged) {
  configChanged = false;
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;

  String path = "/api/v1/device/config";
  if (activeCfg.version > 0) path += "?version=" + String(activeCfg.version);
  if (!beginApiHttp(http, secureClient, plainClient, path)) return false;
  if (activeCfg.version > 0) http.addHeader("If-None-Match", "\"cfg-v" + String(activeCfg.version) + "\"");

  int code = http.GET();
  if (code == 304) {
    Serial.printf("[API] Remote config v%lu unchanged (304).\n", static_cast<unsigned long>(activeCfg.version));
    http.end();
    return true;
  }
  if (code != 200) {
    Serial.printf("[API] Config fetch failed (HTTP %d); using validated local config.\n", code);
    http.end();
    return false;
  }

  String body = http.getString();
  http.end();

  JsonDocument doc;
  if (deserializeJson(doc, body)) {
    Serial.println("[API] Config JSON parse error.");
    return false;
  }

  RemoteConfig c = activeCfg;
  c.magic                   = SG_CONFIG_MAGIC;
  c.version                 = doc["config_version"] | activeCfg.version;
  c.isDemoProfile           = (strcmp(doc["operating_profile"] | "power_saving", "demo") == 0);
  c.sleepNormalSec          = doc["sleep"]["normal_sec"] | c.sleepNormalSec;
  c.sleepWarningSec         = doc["sleep"]["warning_sec"] | c.sleepWarningSec;
  c.sleepCriticalSec        = doc["sleep"]["critical_sec"] | c.sleepCriticalSec;
  c.soilDryRaw              = doc["soil_calibration"]["dry_raw"] | c.soilDryRaw;
  c.soilWetRaw              = doc["soil_calibration"]["wet_raw"] | c.soilWetRaw;
  c.soilCalibrationVerified = doc["soil_calibration"]["verified"] | c.soilCalibrationVerified;
  c.tempCritLow             = doc["thresholds"]["temperature_c"]["crit_low"] | c.tempCritLow;
  c.tempWarnLow             = doc["thresholds"]["temperature_c"]["warn_low"] | c.tempWarnLow;
  c.tempWarnHigh            = doc["thresholds"]["temperature_c"]["warn_high"] | c.tempWarnHigh;
  c.tempCritHigh            = doc["thresholds"]["temperature_c"]["crit_high"] | c.tempCritHigh;
  c.humidityCritLow         = doc["thresholds"]["humidity_pct"]["crit_low"] | c.humidityCritLow;
  c.humidityWarnLow         = doc["thresholds"]["humidity_pct"]["warn_low"] | c.humidityWarnLow;
  c.humidityWarnHigh        = doc["thresholds"]["humidity_pct"]["warn_high"] | c.humidityWarnHigh;
  c.humidityCritHigh        = doc["thresholds"]["humidity_pct"]["crit_high"] | c.humidityCritHigh;
  c.soilCritLow             = doc["thresholds"]["soil_pct"]["crit_low"] | c.soilCritLow;
  c.soilWarnLow             = doc["thresholds"]["soil_pct"]["warn_low"] | c.soilWarnLow;
  c.soilWarnHigh            = doc["thresholds"]["soil_pct"]["warn_high"] | c.soilWarnHigh;
  c.weightSoil              = doc["health_score"]["weights"]["soil"] | c.weightSoil;
  c.weightTemp              = doc["health_score"]["weights"]["temp"] | c.weightTemp;
  c.weightHumidity          = doc["health_score"]["weights"]["humidity"] | c.weightHumidity;
  c.emailEnabled            = doc["notifications"]["email_enabled"] | c.emailEnabled;
  c.telegramEnabled         = doc["notifications"]["telegram_enabled"] | c.telegramEnabled;
  c.ntfyEnabled             = doc["notifications"]["ntfy_enabled"] | c.ntfyEnabled;
  c.alertCooldownSec        = doc["notifications"]["cooldown_sec"] | c.alertCooldownSec;

  if (!validateRemoteConfig(c)) {
    Serial.println("[API] Remote config failed validation; keeping previous config.");
    return false;
  }

  configChanged = (c.version != activeCfg.version);
  activeCfg = c;
  Serial.printf("[API] Applied remote config v%lu (%s: %lu/%lu/%lus).\n",
                static_cast<unsigned long>(activeCfg.version),
                activeCfg.isDemoProfile ? "demo" : "power_saving",
                static_cast<unsigned long>(activeCfg.sleepNormalSec),
                static_cast<unsigned long>(activeCfg.sleepWarningSec),
                static_cast<unsigned long>(activeCfg.sleepCriticalSec));
  return true;
}

static void populateTelemetryJson(
    JsonObject obj,
    const BufferedReading& r,
    bool isBuffered,
    bool enteringSleep,
    const char* const* notifiedChannels,
    size_t notifiedCount) {
  obj["client_reading_id"] = r.clientReadingId;

  char iso[32];
  if (formatIso8601Utc(r.recordedAtEpoch, iso, sizeof(iso))) obj["recorded_at"] = iso;
  else obj["recorded_at"] = nullptr;

  obj["is_buffered"] = isBuffered;
  if (r.hasTemp) obj["temperature_c"] = r.temperatureC; else obj["temperature_c"] = nullptr;
  if (r.hasHumidity) obj["humidity_pct"] = r.humidityPct; else obj["humidity_pct"] = nullptr;
  if (r.hasSoilRaw) obj["soil_raw"] = r.soilRaw; else obj["soil_raw"] = nullptr;
  if (r.hasPotRaw) obj["potentiometer_raw"] = r.potentiometerRaw; else obj["potentiometer_raw"] = nullptr;

  obj["sensor_fault_flags"] = r.sensorFaultFlags;
  if (r.configVersionUsed > 0) obj["config_version_used"] = r.configVersionUsed;
  obj["wifi_rssi"] = r.wifiRssi;
  obj["sleep_sec_applied"] = r.sleepSecApplied;
  obj["entering_sleep"] = enteringSleep;
  obj["firmware_version"] = FIRMWARE_VERSION;
  if (r.hasHealthScore) obj["firmware_health_score"] = r.healthScore;

  if (notifiedChannels != nullptr && notifiedCount > 0) {
    JsonArray arr = obj["notified_channels"].to<JsonArray>();
    for (size_t i = 0; i < notifiedCount; ++i) arr.add(notifiedChannels[i]);
  }
}

static bool sendToAPI(
    const BufferedReading& reading,
    const char* const* notifiedChannels,
    size_t notifiedCount,
    bool enteringSleep) {
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;
  if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/telemetry")) return false;

  JsonDocument doc;
  populateTelemetryJson(doc.to<JsonObject>(), reading, false, enteringSleep, notifiedChannels, notifiedCount);
  String payload;
  serializeJson(doc, payload);

  int code = http.POST(payload);
  String responseBody = http.getString();
  http.end();

  if (code == 200 || code == 201) {
    JsonDocument resp;
    if (!deserializeJson(resp, responseBody) && (resp["acknowledged"] | false)) {
      Serial.printf("[API] Telemetry %s acknowledged (HTTP %d).\n", reading.clientReadingId, code);
      return true;
    }
  }
  Serial.printf("[API] Telemetry upload failed (HTTP %d)\n", code);
  return false;
}

static bool syncOfflineBatch(OfflineBufferStore& buffer, uint16_t& totalAcknowledged) {
  totalAcknowledged = 0;
  while (!buffer.empty()) {
    BufferedReading chunk[SG_BATCH_SYNC_LIMIT];
    uint16_t chunkCount = buffer.peekOldest(chunk, SG_BATCH_SYNC_LIMIT);
    if (chunkCount == 0) break;

    WiFiClientSecure secureClient;
    WiFiClient plainClient;
    HTTPClient http;
    if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/telemetry/batch")) return false;

    JsonDocument doc;
    JsonArray arr = doc["readings"].to<JsonArray>();
    for (uint16_t i = 0; i < chunkCount; ++i) {
      populateTelemetryJson(arr.add<JsonObject>(), chunk[i], true, false, nullptr, 0);
    }

    String payload;
    serializeJson(doc, payload);

    int code = http.POST(payload);
    String responseBody = http.getString();
    http.end();

    if (code != 200) return false;

    JsonDocument resp;
    if (deserializeJson(resp, responseBody)) return false;

    JsonArray ackArray = resp["acknowledged_ids"].as<JsonArray>();
    if (ackArray.isNull() || ackArray.size() == 0) return false;

    const char* ackPtrs[SG_BATCH_SYNC_LIMIT];
    size_t ackCount = 0;
    for (JsonVariant v : ackArray) {
      if (v.is<const char*>() && ackCount < SG_BATCH_SYNC_LIMIT) {
        ackPtrs[ackCount++] = v.as<const char*>();
      }
    }

    uint16_t removed = buffer.removeAcknowledged(ackPtrs, ackCount);
    totalAcknowledged += removed;
    if (removed == 0) break;
  }
  return true;
}

static bool sendHeartbeat(const char* state, const char* sleepMode, uint32_t expectedSleepSec, int wifiRssi, uint16_t bufferedCount) {
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;
  if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/device/heartbeat")) return false;

  JsonDocument doc;
  doc["state"] = state;
  doc["sleep_mode"] = sleepMode;
  doc["expected_sleep_sec"] = expectedSleepSec;
  doc["wifi_rssi"] = wifiRssi;
  doc["free_heap"] = ESP.getFreeHeap();
  doc["buffered_count"] = bufferedCount;
  doc["firmware_version"] = FIRMWARE_VERSION;

  String payload;
  serializeJson(doc, payload);
  int code = http.POST(payload);
  http.end();
  return code == 200;
}

static bool sendDiagnostic(const char* level, const char* codeStr, const char* message, uint32_t occurredEpoch) {
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;
  if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/device/diagnostics")) return false;

  JsonDocument doc;
  doc["level"] = level;
  doc["code"] = codeStr;
  doc["message"] = message;
  char iso[32];
  if (formatIso8601Utc(occurredEpoch, iso, sizeof(iso))) doc["occurred_at"] = iso;
  else doc["occurred_at"] = nullptr;

  String payload;
  serializeJson(doc, payload);
  int code = http.POST(payload);
  http.end();
  return code == 200 || code == 201;
}

// =============================================================================
// SECTION 11: HARDWARE OBJECTS, SENSORS & PRESERVED TEAM INTEGRATIONS
// =============================================================================

DHT dht(DHTPIN, DHTTYPE);
WiFiClientSecure tls_client;
WiFiClientSecure httpsClient;
SMTPClient smtp(tls_client);

#if ENABLE_INFLUXDB
InfluxDBClient influx(INFLUXDB_URL, INFLUXDB_ORG, INFLUXDB_BUCKET, INFLUXDB_TOKEN, InfluxDbCloud2CACert);
Point sensorPoint("smart_garden");
#endif

RTC_DATA_ATTR RtcPowerState rtcPowerState;
static OfflineBufferStore offlineBuffer;
static bool littleFsMounted = false;
static unsigned long dhtInitMillis = 0;

bool connectWiFi() {
  if (WiFi.status() == WL_CONNECTED) return true;
  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

  Serial.print("Connecting to Wi-Fi");
  unsigned long start = millis();
  while (WiFi.status() != WL_CONNECTED && (millis() - start) < SG_WIFI_TIMEOUT_MS) {
    delay(250);
    Serial.print(".");
  }
  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {
    Serial.print("Wi-Fi connected. IP: ");
    Serial.println(WiFi.localIP());
    return true;
  }
  Serial.println("Wi-Fi unavailable; entering offline buffer mode.");
  return false;
}

bool syncTime() {
  if (time(nullptr) >= static_cast<time_t>(SG_MIN_VALID_EPOCH)) return true;
  configTime(0, 0, "pool.ntp.org", "time.nist.gov");
  unsigned long start = millis();
  while (time(nullptr) < static_cast<time_t>(SG_MIN_VALID_EPOCH) && (millis() - start) < SG_NTP_TIMEOUT_MS) {
    delay(200);
  }
  return time(nullptr) >= static_cast<time_t>(SG_MIN_VALID_EPOCH);
}

uint32_t getReliableUtcEpoch() {
  time_t nowSec = time(nullptr);
  return (nowSec >= static_cast<time_t>(SG_MIN_VALID_EPOCH)) ? static_cast<uint32_t>(nowSec) : 0;
}

// Verify readSoilRaw() and readPotentiometer() match your team's original sketch
int readSoilRaw() {
  digitalWrite(SOIL_POWER_PIN, HIGH);
  delay(50);
  long sum = 0;
  for (int i = 0; i < 5; i++) {
    sum += analogRead(SOIL_ADC_PIN);
    delay(10);
  }
  digitalWrite(SOIL_POWER_PIN, LOW);
  return static_cast<int>(sum / 5);
}

int readPotentiometer() {
  long sum = 0;
  for (int i = 0; i < 5; i++) {
    sum += analogRead(POT_ADC_PIN);
    delay(5);
  }
  return static_cast<int>(sum / 5);
}

String urlEncode(const String& value) {
  String encoded;
  encoded.reserve(value.length() * 2);
  const char* hex = "0123456789ABCDEF";
  for (size_t i = 0; i < value.length(); i++) {
    char c = value.charAt(i);
    if (isalnum(static_cast<unsigned char>(c)) || c == '-' || c == '_' || c == '.' || c == '~') {
      encoded += c;
    } else {
      encoded += '%';
      encoded += hex[(c >> 4) & 0x0F];
      encoded += hex[c & 0x0F];
    }
  }
  return encoded;
}

#if ENABLE_INFLUXDB
void sendToInflux(float temperature, float humidity, int soilRaw, int potVal) {
  sensorPoint.clearFields();
  if (!isnan(temperature)) sensorPoint.addField("temperature", temperature);
  if (!isnan(humidity)) sensorPoint.addField("humidity", humidity);
  sensorPoint.addField("soil_raw", soilRaw);
  sensorPoint.addField("potentiometer", potVal);
  if (!influx.writePoint(sensorPoint)) {
    Serial.print("InfluxDB write failed: ");
    Serial.println(influx.getLastErrorMessage());
  }
}
#endif

// ================= SMTP EMAIL (PRESERVED TEAM INTEGRATION) =================

bool sendEmail(const String& messageText) {
  tls_client.setInsecure();

  if (!smtp.connect(SMTP_HOST, SMTP_PORT)) {
    Serial.println("SMTP connection failed");
    return false;
  }

  smtp.authenticate(
    sender_email,
    sender_password,
    readymail_auth_password
  );

  if (!smtp.isAuthenticated()) {
    Serial.println("SMTP authentication failed");
    smtp.stop();
    return false;
  }

  SMTPMessage msg;

  msg.headers.add(
    rfc822_from,
    "ESP32 <" sender_email ">"
  );

  msg.headers.add(
    rfc822_to,
    Recipient_name " <" Recipient_email ">"
  );

  msg.headers.add(
    rfc822_subject,
    "ESP32 IoT Monitoring Update"
  );

  msg.text.body(messageText.c_str());

  bool sent = smtp.send(msg);
  smtp.stop();
  return sent;
}

// ================= TELEGRAM (PRESERVED TEAM INTEGRATION) =================

bool sendTelegramMessage(const String& message) {
  String url =
    "http://api.callmebot.com/text.php?user=" +
    String(TELEGRAM_USER) +
    "&text=" + urlEncode(message);

  HTTPClient http;
  http.setTimeout(SG_HTTP_TIMEOUT_MS);
  http.begin(url);

  int code = http.GET();

  if (code == 200) {
    Serial.println("Telegram message sent!");
  } else {
    Serial.printf("Telegram Error: %d\n", code);
  }

  http.end();
  return code == 200;
}

// ================= NTFY (PRESERVED TEAM INTEGRATION) =================

bool sendNotification(const String& message) {
  String url = String("https://ntfy.sh/") + NTFY_TOPIC;

  httpsClient.setInsecure();

  HTTPClient http;
  http.setTimeout(SG_HTTP_TIMEOUT_MS);
  http.begin(httpsClient, url);

  http.addHeader("Content-Type", "text/plain");

  int code = http.POST(message);

  if (code == 200) {
    Serial.println("ntfy notification sent!");
  } else {
    Serial.printf("ntfy Error: %d\n", code);
  }

  http.end();
  return code == 200;
}

// =============================================================================
// SECTION 12: MAIN MONITORING CYCLE, SETUP & LOOP
// =============================================================================

uint32_t runMonitoringCycle() {
  if (!littleFsMounted) {
    littleFsMounted = LittleFS.begin(true);
  }

  if (littleFsMounted && rtcPowerState.cachedConfig.version == 0) {
    RemoteConfig stored{};
    if (loadConfigFromLittleFS(stored)) {
      rtcPowerState.cachedConfig = stored;
    }
  }

  bool wifiConnected = connectWiFi();
  if (wifiConnected) {
    syncTime();

    // Config-first: retrieve & validate remote config BEFORE evaluating readings/alerts/sleep
    bool configChanged = false;
    if (fetchRemoteConfig(rtcPowerState.cachedConfig, configChanged) && configChanged && littleFsMounted) {
      saveConfigToLittleFS(rtcPowerState.cachedConfig);
    }
  }

  if (!validateRemoteConfig(rtcPowerState.cachedConfig)) {
    rtcPowerState.cachedConfig = makeDefaultConfig();
  }
  const RemoteConfig& activeCfg = rtcPowerState.cachedConfig;

  unsigned long elapsedSinceDht = millis() - dhtInitMillis;
  if (elapsedSinceDht < SG_DHT_WARMUP_MS) {
    delay(SG_DHT_WARMUP_MS - elapsedSinceDht);
  }

  float temperature = dht.readTemperature();
  float humidity = dht.readHumidity();
  int soilRaw = readSoilRaw();
  int potVal = readPotentiometer();

  bool hasTemp = !isnan(temperature);
  bool hasHumidity = !isnan(humidity);

  PlantHealthResult health = evaluatePlantHealth(
    hasTemp, temperature,
    hasHumidity, humidity,
    true, soilRaw,
    activeCfg, 0
  );

  AlertEvaluation alertEval = evaluateAlerts(
    hasTemp, temperature,
    hasHumidity, humidity,
    true, soilRaw,
    health.soilPctValid, health.soilPct,
    activeCfg, 0
  );

  uint32_t utcEpoch = getReliableUtcEpoch();
  uint32_t sleepSec = alertEval.recommendedSleepSec;

  Serial.println("\n===== ESP32 IoT MONITORING =====");
  if (hasTemp && hasHumidity) {
    Serial.printf("Temperature: %.1f C | Humidity: %.1f %%\n", temperature, humidity);
  } else {
    Serial.println("DHT11 reading failed!");
  }
  Serial.printf("Soil Moisture Raw: %d (%.1f%% %s)\n",
                soilRaw,
                health.soilPctValid ? health.soilPct : -1.0f,
                activeCfg.soilCalibrationVerified ? "verified" : "provisional");
  Serial.printf("Potentiometer Value: %d\n", potVal);
  Serial.printf("Plant Health Heuristic: %u/100 (%s) | Alert: %s | Sleep: %lus\n",
                static_cast<unsigned int>(health.scoreValid ? health.score : 0),
                health.status,
                severityToString(alertEval.severity),
                static_cast<unsigned long>(sleepSec));

  BufferedReading reading{};
  formatUniqueReadingId(
    reading.clientReadingId, sizeof(reading.clientReadingId),
    DEVICE_UID, rtcPowerState.bootNonce, rtcPowerState.readingSeq,
    static_cast<uint16_t>(esp_random() & 0xFFFFu)
  );
  reading.recordedAtEpoch   = utcEpoch;
  reading.hasTemp           = hasTemp ? 1 : 0;
  reading.hasHumidity       = hasHumidity ? 1 : 0;
  reading.hasSoilRaw        = 1;
  reading.hasPotRaw         = 1;
  reading.hasHealthScore    = health.scoreValid ? 1 : 0;
  reading.healthScore       = health.score;
  reading.alertLevel        = static_cast<uint8_t>(alertEval.severity);
  reading.temperatureC      = hasTemp ? temperature : 0.0f;
  reading.humidityPct       = hasHumidity ? humidity : 0.0f;
  reading.soilRaw           = static_cast<int16_t>(soilRaw);
  reading.potentiometerRaw  = static_cast<int16_t>(potVal);
  reading.wifiRssi          = wifiConnected ? static_cast<int16_t>(WiFi.RSSI()) : 0;
  reading.sensorFaultFlags  = alertEval.faultFlags;
  reading.configVersionUsed = activeCfg.version;
  reading.sleepSecApplied   = sleepSec;

  // Smart gated edge notifications (reuses preserved SMTP, Telegram, ntfy)
  const char* notifiedChannels[3];
  size_t notifiedCount = 0;

  if (wifiConnected && shouldDispatchEdgeNotification(alertEval, rtcPowerState.alertState, activeCfg, utcEpoch)) {
    String msg = "ESP32 Smart Garden Alert [" + String(severityToString(alertEval.severity)) + "]\n";
    msg += "Device: " + String(DEVICE_UID) + "\n";
    msg += "Summary: " + String(alertEval.summary) + "\n";
    msg += "Temperature: " + (hasTemp ? String(temperature, 1) + " C" : String("FAULT")) + "\n";
    msg += "Humidity: " + (hasHumidity ? String(humidity, 1) + " %" : String("FAULT")) + "\n";
    msg += "Soil Raw: " + String(soilRaw) + " (" + (health.soilPctValid ? String(health.soilPct, 1) + "%" : String("FAULT")) + ")\n";
    msg += "Potentiometer: " + String(potVal) + "\n";
    msg += "Plant Health Heuristic: " + (health.scoreValid ? String(health.score) + "/100 (" + String(health.status) + ")" : String("unavailable"));

    if (activeCfg.emailEnabled && sendEmail(msg)) notifiedChannels[notifiedCount++] = "smtp";
    if (activeCfg.telegramEnabled && sendTelegramMessage(msg)) notifiedChannels[notifiedCount++] = "telegram";
    if (activeCfg.ntfyEnabled && sendNotification(msg)) notifiedChannels[notifiedCount++] = "ntfy";

    if (notifiedCount > 0) {
      recordEdgeNotificationSent(alertEval, rtcPowerState.alertState, utcEpoch);
    }
  }

  bool uploaded = false;
  if (wifiConnected) {
    uploaded = sendToAPI(reading, notifiedChannels, notifiedCount, (ENABLE_DEEP_SLEEP != 0));
  }

  if (uploaded) {
    rtcPowerState.consecutiveOffline = 0;

    if (littleFsMounted && LittleFS.exists(SG_BUFFER_FILE_PATH)) {
      if (offlineBuffer.loadFromLittleFS() && !offlineBuffer.empty()) {
        uint16_t syncedCount = 0;
        syncOfflineBatch(offlineBuffer, syncedCount);
        offlineBuffer.saveToLittleFSIfDirty();
      }
    }

    if (alertEval.faultFlags != 0) {
      sendDiagnostic("error", "SENSOR_FAULT", alertEval.summary, utcEpoch);
    }

#if ENABLE_INFLUXDB
    sendToInflux(temperature, humidity, soilRaw, potVal);
#endif

    sendHeartbeat(
      (ENABLE_DEEP_SLEEP != 0) ? "sleeping" : "online",
      severityToString(alertEval.severity),
      sleepSec,
      WiFi.RSSI(),
      offlineBuffer.count()
    );
  } else {
    rtcPowerState.consecutiveOffline++;
    if (littleFsMounted) {
      offlineBuffer.loadFromLittleFS();
      if (offlineBuffer.push(reading)) {
        offlineBuffer.saveToLittleFSIfDirty();
      }
    }
    sleepSec = computeOfflineBackoffSleepSec(activeCfg, rtcPowerState.consecutiveOffline);
  }

  return sleepSec;
}

void setup() {
  Serial.begin(115200);
  delay(100);

  pinMode(SOIL_POWER_PIN, OUTPUT);
  digitalWrite(SOIL_POWER_PIN, LOW);

  analogReadResolution(12);

  dht.begin();
  dhtInitMillis = millis();

  initRtcPowerState(rtcPowerState, esp_random());

#if ENABLE_INFLUXDB
  sensorPoint.addTag("device", DEVICE_UID);
#endif

#if ENABLE_DEEP_SLEEP
  uint32_t sleepSec = runMonitoringCycle();
  enterAdaptiveDeepSleep(sleepSec, SOIL_POWER_PIN, rtcPowerState);
#endif
}

void loop() {
#if !ENABLE_DEEP_SLEEP
  uint32_t sleepSec = runMonitoringCycle();
  rtcPowerState.readingSeq++;
  advanceAlertFallbackClock(rtcPowerState.alertState, sleepSec);
  delay(sleepSec * 1000UL);
#endif
}
