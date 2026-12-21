#ifndef SMART_GARDEN_OFFLINE_BUFFER_H
#define SMART_GARDEN_OFFLINE_BUFFER_H

#include <stddef.h>
#include <stdint.h>
#include <string.h>
#include "config.h"

#ifdef ARDUINO
#include <LittleFS.h>
#endif

// =============================================================================
// FLASH-WEAR-AWARE OFFLINE TELEMETRY RING BUFFER
// - Bounded to SG_OFFLINE_BUFFER_CAPACITY (120) fixed-size records (~14 KB max)
// - ZERO flash writes during normal online operation
// - Removes records ONLY after explicit server acknowledgment (acknowledged_ids)
// =============================================================================

struct BufferedReading {
  char     clientReadingId[64];
  uint32_t recordedAtEpoch;    // 0 means missing/unreliable (serialized as JSON null)
  uint8_t  hasTemp;
  uint8_t  hasHumidity;
  uint8_t  hasSoilRaw;
  uint8_t  hasPotRaw;
  uint8_t  hasHealthScore;
  uint8_t  healthScore;
  uint8_t  alertLevel;         // AlertSeverity cast to uint8_t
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

static constexpr uint32_t SG_BUFFER_FILE_MAGIC = 0x53474246UL;  // 'SGBF'
static constexpr uint16_t SG_BUFFER_FILE_VERSION = 1;
static constexpr const char* SG_BUFFER_FILE_PATH = "/sg_offline_buf.bin";
static constexpr const char* SG_CONFIG_FILE_PATH = "/sg_remote_cfg.bin";

class OfflineBufferStore {
 public:
  OfflineBufferStore() : count_(0), dirty_(false) {}

  uint16_t count() const { return count_; }
  bool empty() const { return count_ == 0; }
  bool isDirty() const { return dirty_; }
  void clearDirty() { dirty_ = false; }

  void clear() {
    count_ = 0;
    dirty_ = true;
  }

  // Appends a reading; if already present (by clientReadingId), ignores duplicate.
  // If buffer is at capacity, drops the oldest entry to enforce strict storage cap.
  bool push(const BufferedReading& item) {
    if (item.clientReadingId[0] == '\0') {
      return false;
    }

    for (uint16_t i = 0; i < count_; ++i) {
      if (strncmp(items_[i].clientReadingId, item.clientReadingId, sizeof(item.clientReadingId)) == 0) {
        return false;  // Prevent duplicate buffered entries
      }
    }

    if (count_ >= SG_OFFLINE_BUFFER_CAPACITY) {
      // Shift left by 1 (overwrite oldest) to enforce bounded flash usage
      memmove(&items_[0], &items_[1], sizeof(BufferedReading) * (SG_OFFLINE_BUFFER_CAPACITY - 1));
      count_ = SG_OFFLINE_BUFFER_CAPACITY - 1;
    }

    items_[count_++] = item;
    dirty_ = true;
    return true;
  }

  // Returns up to maxCount oldest records in chronological FIFO order.
  uint16_t peekOldest(BufferedReading* out, uint16_t maxCount) const {
    uint16_t n = count_ < maxCount ? count_ : maxCount;
    for (uint16_t i = 0; i < n; ++i) {
      out[i] = items_[i];
    }
    return n;
  }

  // Removes ONLY records whose clientReadingId explicitly appears in ackIds.
  uint16_t removeAcknowledged(const char* const* ackIds, size_t ackCount) {
    if (ackCount == 0 || count_ == 0) {
      return 0;
    }

    uint16_t writeIdx = 0;
    uint16_t removed = 0;

    for (uint16_t readIdx = 0; readIdx < count_; ++readIdx) {
      bool acknowledged = false;
      for (size_t a = 0; a < ackCount; ++a) {
        if (ackIds[a] != nullptr &&
            strncmp(items_[readIdx].clientReadingId, ackIds[a], sizeof(items_[readIdx].clientReadingId)) == 0) {
          acknowledged = true;
          break;
        }
      }

      if (acknowledged) {
        removed++;
      } else {
        if (writeIdx != readIdx) {
          items_[writeIdx] = items_[readIdx];
        }
        writeIdx++;
      }
    }

    if (removed > 0) {
      count_ = writeIdx;
      dirty_ = true;
    }
    return removed;
  }

  const BufferedReading* rawItems() const { return items_; }

#ifdef ARDUINO
  bool loadFromLittleFS() {
    count_ = 0;
    dirty_ = false;

    if (!LittleFS.exists(SG_BUFFER_FILE_PATH)) {
      return true;  // Empty buffer is normal (zero flash wear when online)
    }

    File f = LittleFS.open(SG_BUFFER_FILE_PATH, FILE_READ);
    if (!f) {
      return false;
    }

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

  // Writes to LittleFS ONLY when dirty_ == true (zero flash writes when unchanged!)
  bool saveToLittleFSIfDirty() {
    if (!dirty_) {
      return true;
    }

    if (count_ == 0) {
      if (LittleFS.exists(SG_BUFFER_FILE_PATH)) {
        LittleFS.remove(SG_BUFFER_FILE_PATH);
      }
      dirty_ = false;
      return true;
    }

    File f = LittleFS.open(SG_BUFFER_FILE_PATH, FILE_WRITE);
    if (!f) {
      return false;
    }

    OfflineBufferHeader hdr{};
    hdr.magic = SG_BUFFER_FILE_MAGIC;
    hdr.version = SG_BUFFER_FILE_VERSION;
    hdr.count = count_;

    bool ok = (f.write(reinterpret_cast<const uint8_t*>(&hdr), sizeof(hdr)) == sizeof(hdr));
    if (ok) {
      size_t bytes = sizeof(BufferedReading) * count_;
      ok = (f.write(reinterpret_cast<const uint8_t*>(items_), bytes) == bytes);
    }

    f.flush();
    f.close();
    if (ok) {
      dirty_ = false;
    }
    return ok;
  }
#endif

 private:
  BufferedReading items_[SG_OFFLINE_BUFFER_CAPACITY];
  uint16_t count_;
  bool dirty_;
};

#ifdef ARDUINO
inline bool loadConfigFromLittleFS(RemoteConfig& outCfg) {
  if (!LittleFS.exists(SG_CONFIG_FILE_PATH)) {
    return false;
  }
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

// Persists remote config ONLY when config_version changes (minimizes flash wear).
inline bool saveConfigToLittleFS(const RemoteConfig& cfg) {
  if (!validateRemoteConfig(cfg)) {
    return false;
  }
  File f = LittleFS.open(SG_CONFIG_FILE_PATH, FILE_WRITE);
  if (!f) return false;

  bool ok = (f.write(reinterpret_cast<const uint8_t*>(&cfg), sizeof(cfg)) == sizeof(cfg));
  f.flush();
  f.close();
  return ok;
}
#endif

#endif  // SMART_GARDEN_OFFLINE_BUFFER_H
