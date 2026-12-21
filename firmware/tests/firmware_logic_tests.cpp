#include <assert.h>
#include <math.h>
#include <stdio.h>
#include <string.h>

#include "../include/config.h"
#include "../include/plant_health.h"
#include "../include/smart_alerts.h"
#include "../include/offline_buffer.h"
#include "../include/power_manager.h"

static void testConfigProfilesAndValidation() {
  RemoteConfig demo = makeDefaultConfig(true);
  assert(validateRemoteConfig(demo));
  assert(demo.sleepNormalSec == 60);
  assert(demo.sleepWarningSec == 30);
  assert(demo.sleepCriticalSec == 15);
  assert(demo.soilCalibrationVerified == false);

  RemoteConfig power = makeDefaultConfig(false);
  assert(validateRemoteConfig(power));
  assert(power.sleepNormalSec == 900);
  assert(power.sleepWarningSec == 300);
  assert(power.sleepCriticalSec == 120);

  RemoteConfig badSleep = demo;
  badSleep.sleepCriticalSec = 10;  // Below SG_MIN_SLEEP_SEC (15)
  assert(!validateRemoteConfig(badSleep));

  RemoteConfig badWeights = demo;
  badWeights.weightSoil = 60;  // Sum = 110 != 100
  assert(!validateRemoteConfig(badWeights));

  RemoteConfig badSoilCal = demo;
  badSoilCal.soilDryRaw = 2000;
  badSoilCal.soilWetRaw = 2000;
  assert(!validateRemoteConfig(badSoilCal));

  printf("[PASS] testConfigProfilesAndValidation\n");
}

static void testPlantHealthParityWithBackend() {
  RemoteConfig cfg = makeDefaultConfig(false);

  // Optimal: soil 2000 -> 60%, temp 24C, hum 55% => 100 healthy
  PlantHealthResult healthy = evaluatePlantHealth(true, 24.0f, true, 55.0f, true, 2000, cfg, 0);
  assert(healthy.soilPctValid);
  assert(fabsf(healthy.soilPct - 60.0f) < 0.01f);
  assert(healthy.scoreValid);
  assert(healthy.score == 100);
  assert(strcmp(healthy.status, "healthy") == 0);

  // Critical: soil 3000 -> 10%, temp 39C, hum 25% => < 45 critical
  PlantHealthResult crit = evaluatePlantHealth(true, 39.0f, true, 25.0f, true, 3000, cfg, 0);
  assert(crit.soilPctValid);
  assert(fabsf(crit.soilPct - 10.0f) < 0.01f);
  assert(crit.scoreValid);
  assert(crit.score < 45);
  assert(strcmp(crit.status, "critical") == 0);

  // Sensor faults: DHT NaN + soil ADC rail 4095 => unknown
  PlantHealthResult fault = evaluatePlantHealth(false, NAN, false, NAN, true, 4095, cfg, FAULT_DHT_READ_FAILED | FAULT_SOIL_ADC_FAULT);
  assert(!fault.soilPctValid);
  assert(!fault.scoreValid);
  assert(strcmp(fault.status, "unknown") == 0);

  printf("[PASS] testPlantHealthParityWithBackend\n");
}

static void testSmartAlertsCooldownAndEscalation() {
  RemoteConfig cfg = makeDefaultConfig(true);  // Demo cooldown = 120s
  RtcAlertState state{};
  initAlertStateIfNeeded(state);

  uint32_t t0 = 1766200000UL;

  // Warning dry soil (30%) -> should notify
  AlertEvaluation warnEv = evaluateAlerts(true, 24.0f, true, 55.0f, true, 2600, true, 30.0f, cfg, 0);
  assert(warnEv.severity == AlertSeverity::WARNING);
  assert(warnEv.recommendedSleepSec == 30);
  assert(shouldDispatchEdgeNotification(warnEv, state, cfg, t0));
  recordEdgeNotificationSent(warnEv, state, t0);

  // Repeat same warning 60s later (< 120s cooldown) -> suppressed
  assert(!shouldDispatchEdgeNotification(warnEv, state, cfg, t0 + 60));

  // Repeat after cooldown (130s later) -> allowed
  assert(shouldDispatchEdgeNotification(warnEv, state, cfg, t0 + 130));
  recordEdgeNotificationSent(warnEv, state, t0 + 130);

  // Escalation to CRITICAL (10% soil) 15s later -> bypasses cooldown!
  AlertEvaluation critEv = evaluateAlerts(true, 24.0f, true, 55.0f, true, 3000, true, 10.0f, cfg, 0);
  assert(critEv.severity == AlertSeverity::CRITICAL);
  assert(critEv.recommendedSleepSec == 15);
  assert(shouldDispatchEdgeNotification(critEv, state, cfg, t0 + 145));
  recordEdgeNotificationSent(critEv, state, t0 + 145);

  // Recovery clears mask so next warning notifies immediately
  AlertEvaluation normalEv = evaluateAlerts(true, 24.0f, true, 55.0f, true, 2000, true, 60.0f, cfg, 0);
  assert(normalEv.severity == AlertSeverity::NORMAL);
  assert(!shouldDispatchEdgeNotification(normalEv, state, cfg, t0 + 160));
  assert(shouldDispatchEdgeNotification(warnEv, state, cfg, t0 + 170));

  printf("[PASS] testSmartAlertsCooldownAndEscalation\n");
}

static void testOfflineBufferExplicitAckAndBoundedCap() {
  OfflineBufferStore store;
  assert(store.empty());

  BufferedReading r1{};
  snprintf(r1.clientReadingId, sizeof(r1.clientReadingId), "node-aaa-1");
  BufferedReading r2{};
  snprintf(r2.clientReadingId, sizeof(r2.clientReadingId), "node-aaa-2");
  BufferedReading r3{};
  snprintf(r3.clientReadingId, sizeof(r3.clientReadingId), "node-aaa-3");

  assert(store.push(r1));
  assert(!store.push(r1));  // Duplicate rejected
  assert(store.push(r2));
  assert(store.push(r3));
  assert(store.count() == 3);

  // Explicit partial ack: acknowledge ONLY r1 and r3, leaving r2 untouched!
  const char* acks[] = {"node-aaa-1", "node-aaa-3"};
  uint16_t removed = store.removeAcknowledged(acks, 2);
  assert(removed == 2);
  assert(store.count() == 1);

  BufferedReading remaining[2];
  assert(store.peekOldest(remaining, 2) == 1);
  assert(strcmp(remaining[0].clientReadingId, "node-aaa-2") == 0);

  // Bounded capacity test: pushing 150 records never exceeds 120 and drops oldest
  store.clear();
  for (int i = 0; i < 150; ++i) {
    BufferedReading rec{};
    snprintf(rec.clientReadingId, sizeof(rec.clientReadingId), "rec-%03d", i);
    store.push(rec);
  }
  assert(store.count() == SG_OFFLINE_BUFFER_CAPACITY);
  BufferedReading oldest{};
  store.peekOldest(&oldest, 1);
  assert(strcmp(oldest.clientReadingId, "rec-030") == 0);

  printf("[PASS] testOfflineBufferExplicitAckAndBoundedCap\n");
}

static void testUniqueIdsAndOfflineBackoff() {
  char idA[64], idB[64];
  formatUniqueReadingId(idA, sizeof(idA), "esp32-garden-01", 0x11223344UL, 1, 0x00A1);
  formatUniqueReadingId(idB, sizeof(idB), "esp32-garden-01", 0x99887766UL, 1, 0x00B2);
  assert(strcmp(idA, idB) != 0);

  RemoteConfig power = makeDefaultConfig(false);
  assert(computeOfflineBackoffSleepSec(power, 1) == 300);
  assert(computeOfflineBackoffSleepSec(power, 2) == 600);
  assert(computeOfflineBackoffSleepSec(power, 5) == 900);

  printf("[PASS] testUniqueIdsAndOfflineBackoff\n");
}

int main() {
  testConfigProfilesAndValidation();
  testPlantHealthParityWithBackend();
  testSmartAlertsCooldownAndEscalation();
  testOfflineBufferExplicitAckAndBoundedCap();
  testUniqueIdsAndOfflineBackoff();
  printf("ALL FIRMWARE LOGIC UNIT TESTS PASSED!\n");
  return 0;
}
