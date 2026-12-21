#ifndef SMART_GARDEN_API_CLIENT_H
#define SMART_GARDEN_API_CLIENT_H

#ifdef ARDUINO

#include <Arduino.h>
#include <ArduinoJson.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <time.h>

#include "config.h"
#include "offline_buffer.h"
#include "secrets.h"

// =============================================================================
// SELF-HOSTED LARAVEL REST API CLIENT (VERIFIED TLS REQUIRED IN PRODUCTION)
// =============================================================================

inline bool formatIso8601Utc(uint32_t epochSec, char* out, size_t outSize) {
  if (epochSec < SG_MIN_VALID_EPOCH) {
    return false;
  }
  time_t raw = static_cast<time_t>(epochSec);
  struct tm utc{};
  gmtime_r(&raw, &utc);
  return strftime(out, outSize, "%Y-%m-%dT%H:%M:%SZ", &utc) > 0;
}

inline bool beginApiHttp(HTTPClient& http, WiFiClientSecure& secureClient, WiFiClient& plainClient, const String& path) {
  String base = String(API_BASE_URL);
  while (base.endsWith("/")) {
    base.remove(base.length() - 1);
  }
  String fullUrl = base + path;

  http.setConnectTimeout(SG_HTTP_TIMEOUT_MS);
  http.setTimeout(SG_HTTP_TIMEOUT_MS);

  if (fullUrl.startsWith("https://")) {
    // Verified TLS with pinned Root CA certificate — NO setInsecure() fallback!
    secureClient.setCACert(API_ROOT_CA_PEM);
    if (!http.begin(secureClient, fullUrl)) {
      return false;
    }
  } else {
#if PRODUCTION_TLS_STRICT
    Serial.println("[API] Refused non-HTTPS URL while PRODUCTION_TLS_STRICT=1.");
    return false;
#else
    if (!http.begin(plainClient, fullUrl)) {
      return false;
    }
#endif
  }

  http.addHeader("Authorization", String("Bearer ") + DEVICE_API_TOKEN);
  http.addHeader("Accept", "application/json");
  http.addHeader("Content-Type", "application/json");
  return true;
}

// Config-first retrieval: called BEFORE evaluating sensors, health, alerts, and sleep.
inline bool fetchRemoteConfig(RemoteConfig& activeCfg, bool& configChanged) {
  configChanged = false;
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;

  String path = "/api/v1/device/config";
  if (activeCfg.version > 0) {
    path += "?version=" + String(activeCfg.version);
  }

  if (!beginApiHttp(http, secureClient, plainClient, path)) {
    return false;
  }

  if (activeCfg.version > 0) {
    http.addHeader("If-None-Match", "\"cfg-v" + String(activeCfg.version) + "\"");
  }

  int code = http.GET();
  if (code == 304) {
    Serial.printf("[API] Remote config v%lu unchanged (304).\n",
                  static_cast<unsigned long>(activeCfg.version));
    http.end();
    return true;
  }

  if (code != 200) {
    Serial.printf("[API] Config fetch failed (HTTP %d); retaining validated local config.\n", code);
    http.end();
    return false;
  }

  String body = http.getString();
  http.end();

  JsonDocument doc;
  DeserializationError err = deserializeJson(doc, body);
  if (err) {
    Serial.printf("[API] Config JSON parse error: %s\n", err.c_str());
    return false;
  }

  RemoteConfig candidate = activeCfg;
  candidate.magic = SG_CONFIG_MAGIC;
  candidate.version = doc["config_version"] | activeCfg.version;
  const char* profileStr = doc["operating_profile"] | "power_saving";
  candidate.isDemoProfile = (strcmp(profileStr, "demo") == 0);

  candidate.sleepNormalSec = doc["sleep"]["normal_sec"] | candidate.sleepNormalSec;
  candidate.sleepWarningSec = doc["sleep"]["warning_sec"] | candidate.sleepWarningSec;
  candidate.sleepCriticalSec = doc["sleep"]["critical_sec"] | candidate.sleepCriticalSec;

  candidate.soilDryRaw = doc["soil_calibration"]["dry_raw"] | candidate.soilDryRaw;
  candidate.soilWetRaw = doc["soil_calibration"]["wet_raw"] | candidate.soilWetRaw;
  candidate.soilCalibrationVerified = doc["soil_calibration"]["verified"] | candidate.soilCalibrationVerified;

  candidate.tempCritLow = doc["thresholds"]["temperature_c"]["crit_low"] | candidate.tempCritLow;
  candidate.tempWarnLow = doc["thresholds"]["temperature_c"]["warn_low"] | candidate.tempWarnLow;
  candidate.tempWarnHigh = doc["thresholds"]["temperature_c"]["warn_high"] | candidate.tempWarnHigh;
  candidate.tempCritHigh = doc["thresholds"]["temperature_c"]["crit_high"] | candidate.tempCritHigh;

  candidate.humidityCritLow = doc["thresholds"]["humidity_pct"]["crit_low"] | candidate.humidityCritLow;
  candidate.humidityWarnLow = doc["thresholds"]["humidity_pct"]["warn_low"] | candidate.humidityWarnLow;
  candidate.humidityWarnHigh = doc["thresholds"]["humidity_pct"]["warn_high"] | candidate.humidityWarnHigh;
  candidate.humidityCritHigh = doc["thresholds"]["humidity_pct"]["crit_high"] | candidate.humidityCritHigh;

  candidate.soilCritLow = doc["thresholds"]["soil_pct"]["crit_low"] | candidate.soilCritLow;
  candidate.soilWarnLow = doc["thresholds"]["soil_pct"]["warn_low"] | candidate.soilWarnLow;
  candidate.soilWarnHigh = doc["thresholds"]["soil_pct"]["warn_high"] | candidate.soilWarnHigh;

  candidate.weightSoil = doc["health_score"]["weights"]["soil"] | candidate.weightSoil;
  candidate.weightTemp = doc["health_score"]["weights"]["temp"] | candidate.weightTemp;
  candidate.weightHumidity = doc["health_score"]["weights"]["humidity"] | candidate.weightHumidity;

  candidate.emailEnabled = doc["notifications"]["email_enabled"] | candidate.emailEnabled;
  candidate.telegramEnabled = doc["notifications"]["telegram_enabled"] | candidate.telegramEnabled;
  candidate.ntfyEnabled = doc["notifications"]["ntfy_enabled"] | candidate.ntfyEnabled;
  candidate.alertCooldownSec = doc["notifications"]["cooldown_sec"] | candidate.alertCooldownSec;

  if (!validateRemoteConfig(candidate)) {
    Serial.println("[API] Remote config failed local validation; keeping previous config.");
    return false;
  }

  configChanged = (candidate.version != activeCfg.version);
  activeCfg = candidate;
  Serial.printf("[API] Applied validated remote config v%lu (%s: %lu/%lu/%lus).\n",
                static_cast<unsigned long>(activeCfg.version),
                activeCfg.isDemoProfile ? "demo" : "power_saving",
                static_cast<unsigned long>(activeCfg.sleepNormalSec),
                static_cast<unsigned long>(activeCfg.sleepWarningSec),
                static_cast<unsigned long>(activeCfg.sleepCriticalSec));
  return true;
}

inline void populateTelemetryJson(
    JsonObject obj,
    const BufferedReading& r,
    bool isBuffered,
    bool enteringSleep,
    const char* const* notifiedChannels,
    size_t notifiedCount) {
  obj["client_reading_id"] = r.clientReadingId;

  char iso[32];
  if (formatIso8601Utc(r.recordedAtEpoch, iso, sizeof(iso))) {
    obj["recorded_at"] = iso;
  } else {
    // NEVER fabricate measurement time when clock is missing or unreliable
    obj["recorded_at"] = nullptr;
  }

  obj["is_buffered"] = isBuffered;

  if (r.hasTemp) obj["temperature_c"] = r.temperatureC;
  else obj["temperature_c"] = nullptr;

  if (r.hasHumidity) obj["humidity_pct"] = r.humidityPct;
  else obj["humidity_pct"] = nullptr;

  if (r.hasSoilRaw) obj["soil_raw"] = r.soilRaw;
  else obj["soil_raw"] = nullptr;

  if (r.hasPotRaw) obj["potentiometer_raw"] = r.potentiometerRaw;
  else obj["potentiometer_raw"] = nullptr;

  obj["sensor_fault_flags"] = r.sensorFaultFlags;
  if (r.configVersionUsed > 0) {
    obj["config_version_used"] = r.configVersionUsed;
  }
  obj["wifi_rssi"] = r.wifiRssi;
  obj["sleep_sec_applied"] = r.sleepSecApplied;
  obj["entering_sleep"] = enteringSleep;
  obj["firmware_version"] = FIRMWARE_VERSION;

  if (r.hasHealthScore) {
    obj["firmware_health_score"] = r.healthScore;
  }

  if (notifiedChannels != nullptr && notifiedCount > 0) {
    JsonArray arr = obj["notified_channels"].to<JsonArray>();
    for (size_t i = 0; i < notifiedCount; ++i) {
      arr.add(notifiedChannels[i]);
    }
  }
}

// Modular single-reading API transmission (POST /api/v1/telemetry)
inline bool sendToAPI(
    const BufferedReading& reading,
    const char* const* notifiedChannels,
    size_t notifiedCount,
    bool enteringSleep) {
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;

  if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/telemetry")) {
    return false;
  }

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

  Serial.printf("[API] Telemetry upload failed (HTTP %d): %s\n", code, responseBody.c_str());
  return false;
}

// Explicit per-item acknowledgment batch sync (POST /api/v1/telemetry/batch)
inline bool syncOfflineBatch(OfflineBufferStore& buffer, uint16_t& totalAcknowledged) {
  totalAcknowledged = 0;

  while (!buffer.empty()) {
    BufferedReading chunk[SG_BATCH_SYNC_LIMIT];
    uint16_t chunkCount = buffer.peekOldest(chunk, SG_BATCH_SYNC_LIMIT);
    if (chunkCount == 0) break;

    WiFiClientSecure secureClient;
    WiFiClient plainClient;
    HTTPClient http;

    if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/telemetry/batch")) {
      return false;
    }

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

    if (code != 200) {
      Serial.printf("[API] Batch sync failed (HTTP %d).\n", code);
      return false;
    }

    JsonDocument resp;
    if (deserializeJson(resp, responseBody)) {
      Serial.println("[API] Batch sync response JSON invalid; preserving buffer.");
      return false;
    }

    JsonArray ackArray = resp["acknowledged_ids"].as<JsonArray>();
    if (ackArray.isNull() || ackArray.size() == 0) {
      Serial.println("[API] No readings explicitly acknowledged in batch; preserving buffer.");
      return false;
    }

    const char* ackPtrs[SG_BATCH_SYNC_LIMIT];
    size_t ackCount = 0;
    for (JsonVariant v : ackArray) {
      if (v.is<const char*>() && ackCount < SG_BATCH_SYNC_LIMIT) {
        ackPtrs[ackCount++] = v.as<const char*>();
      }
    }

    uint16_t removed = buffer.removeAcknowledged(ackPtrs, ackCount);
    totalAcknowledged += removed;

    Serial.printf("[API] Batch sync acknowledged & removed %u/%u buffered readings.\n",
                  static_cast<unsigned int>(removed),
                  static_cast<unsigned int>(chunkCount));

    if (removed == 0) {
      break;  // Safety guard against infinite loop if acks didn't match queue
    }
  }

  return true;
}

inline bool sendHeartbeat(
    const char* state,
    const char* sleepMode,
    uint32_t expectedSleepSec,
    int wifiRssi,
    uint16_t bufferedCount) {
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;

  if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/device/heartbeat")) {
    return false;
  }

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

inline bool sendDiagnostic(
    const char* level,
    const char* codeStr,
    const char* message,
    uint32_t occurredEpoch) {
  WiFiClientSecure secureClient;
  WiFiClient plainClient;
  HTTPClient http;

  if (!beginApiHttp(http, secureClient, plainClient, "/api/v1/device/diagnostics")) {
    return false;
  }

  JsonDocument doc;
  doc["level"] = level;
  doc["code"] = codeStr;
  doc["message"] = message;

  char iso[32];
  if (formatIso8601Utc(occurredEpoch, iso, sizeof(iso))) {
    doc["occurred_at"] = iso;
  } else {
    doc["occurred_at"] = nullptr;
  }

  String payload;
  serializeJson(doc, payload);

  int code = http.POST(payload);
  http.end();
  return code == 200 || code == 201;
}

#endif  // ARDUINO
#endif  // SMART_GARDEN_API_CLIENT_H
