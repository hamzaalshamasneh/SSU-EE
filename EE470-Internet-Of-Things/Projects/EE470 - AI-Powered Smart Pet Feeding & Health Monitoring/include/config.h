#pragma once

#include <Arduino.h>
#include <Wire.h>
#include <ESP8266WiFi.h>
#include <ESP8266HTTPClient.h>
#include <WiFiClientSecureBearSSL.h>
#include <LittleFS.h>
#include <HX711.h>
#include <Adafruit_GFX.h>
#include <Adafruit_SSD1306.h>
#include <ArduinoJson.h>
#include <stddef.h>

extern "C" {
#include <osapi.h>
}

//settings
constexpr char WIFI_SSID[] = "";
constexpr char WIFI_PASSWORD[] = "";

constexpr char DEVICE_KEY[] =
    "";

constexpr char INSERT_URL[] =
    "https://hamzaalshamasneh.com/Chartjs/pet_insert.php";

constexpr char WARNING_URL[] =
    "https://hamzaalshamasneh.com/Chartjs/pet_warning.php";

constexpr bool TEST_MODE = false;
constexpr bool ENABLE_AI_LED = true;

//wiring
constexpr uint8_t HX_DT = D6, HX_SCK = D7;
constexpr uint8_t OLED_SDA = D2, OLED_SCL = D1;
constexpr uint8_t IR_PIN = D5, REFILL_PIN = D3;
constexpr uint8_t RED_PIN = D0, YELLOW_PIN = D8;

// Small changes are ignored so noise does not become an eating event.
constexpr float STABLE_SPAN_G = 1.5f;
constexpr float MIN_EATEN_G = 2.0f;

// The separate ON/OFF limits
constexpr float EMPTY_ON_G = 10.0f, EMPTY_OFF_G = 13.0f;
constexpr uint32_t ABSENCE_MS = 2000;

#include <stdint.h>
#include <math.h>

struct ReadingEvent {
  int32_t duration;
  int32_t milligrams;
  int8_t code;
};

// A visit only becomes an eating event if the food weight actually drops.
class Feeding {
public:
  enum Phase { DISARMED, IDLE, EATING, REFILL };

  Phase phase = DISARMED;
  bool present = false, available = false;
  bool noEating = false, timedOut = false;
  ReadingEvent event{};

  float baseline = 0;
  uint32_t startAt = 0, leftAt = 0, clearAt = 0, refillAt = 0;
  uint32_t absence;
  float minimum;

  Feeding(uint32_t absenceMs, float minimumGrams)
    : absence(absenceMs), minimum(minimumGrams) {}

  void reset(uint32_t now, bool detected) {
    phase = DISARMED;
    present = detected;
    clearAt = now;
    available = noEating = timedOut = false;
  }

  void presence(bool on, uint32_t at) {
    if (on == present) return;
    present = on;

    if (!on) {
      leftAt = clearAt = at;
      return;
    }

    if (phase == IDLE) {
      startAt = at;
      phase = EATING;
    }
  }

  void refill(uint32_t at) {
    if (available) return;
    phase = REFILL;
    refillAt = at;
  }

  void tick(uint32_t now, bool stable,
            uint32_t windowStart, float grams) {
    if (available) return;

    // After startup, wait for a clear sensor and a stable weight.
    if (phase == DISARMED) {
      if (!present && stable &&
          uint32_t(now-clearAt) >= absence) {
        baseline = grams;
        phase = IDLE;
      }

    } else if (phase == IDLE) {
      if (!present && stable) baseline = grams;

    } else if (phase == REFILL) {
      if (uint32_t(now-refillAt) > 30000) {
        timedOut = true;
        phase = DISARMED;
        clearAt = now;

      } else if (!present && stable &&
                 uint32_t(windowStart-refillAt) < 0x80000000UL) {
        event = {
          -1,
          int32_t(lroundf(fmaxf(0, grams)*1000)),
          -1
        };
        available = true;
      }

    } else if (phase == EATING) {
      if (uint32_t(now-startAt) > 86400000UL ||
          (!present && uint32_t(now-leftAt) > 15000)) {
        timedOut = true;
        phase = DISARMED;
        clearAt = now;

      } else if (!present &&
                 uint32_t(now-leftAt) >= absence &&
                 stable &&
                 uint32_t(windowStart-leftAt) < 0x80000000UL) {

        float eaten = baseline - grams;

        if (eaten >= minimum) {
          // The two-second waiting period is not added to the duration.
          uint32_t seconds =
              (uint32_t(leftAt-startAt)+500)/1000;

          if (seconds < 1) seconds = 1;

          event = {
            int32_t(seconds),
            int32_t(lroundf(eaten*1000)),
            1
          };
          available = true;

        } else {
          noEating = true;
          phase = IDLE;
          baseline = grams;
        }
      }
    }
  }

  void accepted(uint32_t now) {
    reset(now, present);
  }
};
