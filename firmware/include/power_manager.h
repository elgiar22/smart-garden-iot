#ifndef SMART_GARDEN_POWER_MANAGER_H
#define SMART_GARDEN_POWER_MANAGER_H

#include <stdint.h>
#include <stdio.h>
#include "config.h"
#include "smart_alerts.h"

#ifdef ARDUINO
#include <Arduino.h>
#include <WiFi.h>
#include <esp_sleep.h>
#include <esp_system.h>
#endif

// =============================================================================
// ADAPTIVE DEEP SLEEP & RTC STATE PERSISTENCE (ZERO FLASH WEAR PER CYCLE)
// =============================================================================

struct RtcPowerState {
  uint32_t magic;
  uint32_t bootNonce;              // Hardware random nonce per cold boot / power loss
  uint32_t readingSeq;             // Monotonic counter across deep-sleep cycles
  uint32_t lastSleptSec;           // Used for fallback alert cooldown when NTP unavailable
  uint16_t consecutiveOffline;     // Drives bounded backoff during prolonged outages
  uint16_t reserved;
  RemoteConfig cachedConfig;
  RtcAlertState alertState;
};

static constexpr uint32_t SG_POWER_RTC_MAGIC = 0x53475057UL;  // 'SGPW'

inline void initRtcPowerState(RtcPowerState& state, uint32_t hardwareRandomNonce) {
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

// Guarantees unique client_reading_id across deep sleep, power loss, and restarts.
inline void formatUniqueReadingId(
    char* out,
    size_t outSize,
    const char* deviceUid,
    uint32_t bootNonce,
    uint32_t readingSeq,
    uint16_t randomSalt) {
  snprintf(
      out,
      outSize,
      "%s-%08lx-%04x-%lu",
      deviceUid != nullptr ? deviceUid : "esp32",
      static_cast<unsigned long>(bootNonce),
      static_cast<unsigned int>(randomSalt),
      static_cast<unsigned long>(readingSeq));
}

// Prevents endless wake loops and excessive battery drain during prolonged outages.
inline uint32_t computeOfflineBackoffSleepSec(const RemoteConfig& cfg, uint16_t consecutiveOffline) {
  uint32_t base = cfg.sleepWarningSec;
  if (consecutiveOffline >= 4) {
    base = cfg.sleepNormalSec;
  } else if (consecutiveOffline >= 2) {
    uint32_t doubled = cfg.sleepWarningSec * 2;
    base = doubled < cfg.sleepNormalSec ? doubled : cfg.sleepNormalSec;
  }

  if (base < SG_MIN_SLEEP_SEC) base = SG_MIN_SLEEP_SEC;
  if (base > SG_MAX_SLEEP_SEC) base = SG_MAX_SLEEP_SEC;
  return base;
}

#ifdef ARDUINO
inline void enterAdaptiveDeepSleep(uint32_t sleepSec, int soilPowerPin, RtcPowerState& rtcState) {
  if (sleepSec < SG_MIN_SLEEP_SEC) sleepSec = SG_MIN_SLEEP_SEC;
  if (sleepSec > SG_MAX_SLEEP_SEC) sleepSec = SG_MAX_SLEEP_SEC;

  rtcState.lastSleptSec = sleepSec;

  // Ensure soil moisture probe power stays OFF to prevent electrolysis & drain
  digitalWrite(soilPowerPin, LOW);

  // Gracefully shut down Wi-Fi radio so pending packets flush cleanly
  WiFi.disconnect(true, false);
  WiFi.mode(WIFI_OFF);

  Serial.printf("[POWER] Entering adaptive deep sleep for %lu seconds...\n",
                static_cast<unsigned long>(sleepSec));
  Serial.flush();

  uint64_t sleepUs = static_cast<uint64_t>(sleepSec) * 1000000ULL;
  esp_sleep_enable_timer_wakeup(sleepUs);
  esp_deep_sleep_start();
}
#endif

#endif  // SMART_GARDEN_POWER_MANAGER_H
