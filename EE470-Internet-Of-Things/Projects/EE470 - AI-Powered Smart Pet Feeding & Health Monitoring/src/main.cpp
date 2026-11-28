#include "config.h"

// Create the HX711, OLED, feeding detector, and TLS session objects.
HX711 scale;
Adafruit_SSD1306 display(128, 64, &Wire, -1);
Feeding feeding(ABSENCE_MS, MIN_EATEN_G);
BearSSL::Session tlsSession;

// Keep up to 32 completed events until the server confirms receipt.
// Use the latest 10 HX711 samples to calculate a stable weight.
constexpr uint8_t QUEUE_SIZE = 32, WINDOW = 10;

// Identify the saved-data format when loading settings from flash.
constexpr uint32_t MAGIC = 0x50455403;

// Store duration in seconds and food in milligrams.
// Convert milligrams back to grams when sending the JSON record.
struct Event {
  uint32_t sequence;
  int32_t duration, milligrams;
  int8_t code;
  uint8_t isTest, padding[2];
};

// Save calibration, the event ID counter, and pending records together.
struct SavedState {
  uint32_t magic, generation, nonce, nextSequence;

  // Raw HX711 reading for the empty bowl.
  int32_t zero;

  // Calibration factor in raw counts per gram; either sign is valid.
  float factor;

  uint8_t tared, calibrated, count, padding;
  Event queue[QUEUE_SIZE];
  uint32_t checksum;
} saved{};

// Track storage/display initialization and conditions that stop recording.
bool fsOK = false, ready = false, fault = false, oledOK = false;
bool stable = false, empty = false, warning = false, serverError = false;

// Circular buffer containing the most recent weight samples and times.
long readings[WINDOW]{};
uint32_t readingTimes[WINDOW]{};
uint8_t readingCount = 0, position = 0;

// Current food weight excludes the empty bowl after tare/calibration.
float food = 0;
uint32_t lastReading = 0, windowStart = 0, warningUntil = 0;

// Timers control Wi-Fi reconnection, uploads, and warning requests.
uint32_t lastWiFi = 0, nextSend = 0, nextPoll = 0, retryDelay = 3000;

// Store the last completed operation and incoming serial command.
String lastOperation = "READY", command;

// Store IR transitions and their times, including during HTTPS requests.
struct Edge {
  uint32_t at;
  bool detected;
};

// Volatile variables are shared between interrupt handlers and loop().
volatile Edge edges[32];
volatile uint8_t edgeIn = 0, edgeOut = 0;
volatile bool overflow = false, refillPressed = false, buttonDown = false;
volatile uint32_t buttonAt = 0, buttonReleased = 0;

bool rawPresence = false, present = false;
uint32_t rawSince = 0, lastPresenceChange = 0;

// Run on both IR edges. LOW means an object is detected.
void IRAM_ATTR presenceInterrupt() {
  // Wrap the write position around the 32-entry transition buffer.
  uint8_t next = (edgeIn + 1) & 31;

  // Report a full buffer instead of overwriting unread transitions.
  if (next == edgeOut) {
    overflow = true;
    return;
  }

  edges[edgeIn].at = millis();
  edges[edgeIn].detected = digitalRead(IR_PIN) == LOW;
  edgeIn = next;
}

// Accept one refill request when a valid button press is released.
void IRAM_ATTR buttonInterrupt() {
  uint32_t now = millis();

  if (digitalRead(REFILL_PIN) == LOW) {
    buttonAt = now;
    buttonDown = true;

  } else if (buttonDown) {
    buttonDown = false;

    // Ignore very short presses and rapid repeated releases from bouncing.
    if (uint32_t(now-buttonAt) >= 50 &&
        uint32_t(now-buttonReleased) >= 250) {
      refillPressed = true;
      buttonReleased = now;
    }
  }
}

// Calculate a checksum to detect incomplete or damaged saved data.
uint32_t calculateChecksum(const SavedState &s) {
  const uint8_t *bytes = reinterpret_cast<const uint8_t *>(&s);
  uint32_t result = 2166136261UL;

  // Include every saved byte except the checksum field itself.
  for (size_t i=0; i<offsetof(SavedState, checksum); ++i) {
    result = (result ^ bytes[i])*16777619UL;
  }

  return result;
}

// Read one saved copy and verify its size, checksum, and calibration fields.
bool loadState(const char *path, SavedState &s) {
  File file = LittleFS.open(path, "r");
  if (!file || file.size() != sizeof(s)) return false;

  bool ok =
      file.read(reinterpret_cast<uint8_t *>(&s), sizeof(s))
          == sizeof(s);

  return ok &&
    s.magic == MAGIC &&
    s.count <= QUEUE_SIZE &&
    s.checksum == calculateChecksum(s) &&
    isfinite(s.factor) &&
    (!s.calibrated || (s.tared && fabsf(s.factor) > 0.001f));
}

// Alternate between two files to retain the previous valid state during writes.
bool saveState() {
  if (!fsOK) return false;

  // A higher generation identifies a more recently saved copy.
  ++saved.generation;
  saved.checksum = calculateChecksum(saved);

  const char *path =
      saved.generation & 1 ? "/state1.bin" : "/state0.bin";

  File file = LittleFS.open(path, "w");

  bool ok = file &&
      file.write(
        reinterpret_cast<const uint8_t *>(&saved),
        sizeof(saved)
      ) == sizeof(saved);

  if (file) {
    file.flush();
    file.close();
  }

  // Read back the file before treating the save as successful.
  SavedState check{};

  if (ok && loadState(path, check) &&
      check.generation == saved.generation) {
    return true;
  }

  // Stop new recording if settings or queued records cannot be saved.
  fault = true;
  ready = false;
  Serial.println("Storage error: recording stopped.");
  return false;
}

// Restore calibration and queued events without automatically erasing flash.
void startStorage() {
  LittleFSConfig options;

  // Formatting must be requested explicitly through the Serial Monitor.
  options.setAutoFormat(false);
  LittleFS.setConfig(options);
  fsOK = LittleFS.begin();

  if (!fsOK) {
    Serial.println(
      "First setup only: enter FORMAT to initialize storage."
    );
    return;
  }

  SavedState a{}, b{};
  bool va = loadState("/state0.bin", a);
  bool vb = loadState("/state1.bin", b);

  // Select the newest valid copy, or use the remaining good copy.
  if (va || vb) {
    saved =
        va && (!vb || int32_t(a.generation-b.generation) > 0)
            ? a : b;
    ready = true;

  } else if (LittleFS.exists("/state0.bin") ||
             LittleFS.exists("/state1.bin")) {
    // Retain damaged files for recovery instead of erasing them.
    fault = true;
    Serial.println("Saved state damaged. Do not format it.");

  } else {
    saved.magic = MAGIC;

    // This value stays saved across restarts and forms part of each event ID.
    saved.nonce = os_random();
    saved.nextSequence = 1;
    ready = saveState();
  }
}

// These samples are only collected after a tare or calibration command.
uint8_t calibrationLeft = 0;
bool taring = false;
float knownMass = 0;
int64_t calibrationSum = 0;
long calibrationMin = 0, calibrationMax = 0;

// Treat readings older than 400 ms as unavailable.
bool scaleConnected() {
  return readingCount &&
         uint32_t(millis()-lastReading) < 400;
}

// Average 30 raw samples to calculate the tare offset or calibration factor.
void finishCalibration() {
  double average = double(calibrationSum)/30;
  double difference = average-saved.zero;

  if (taring) {
    // The empty bowl becomes the zero reference; its weight is excluded.
    saved.zero = lround(average);
    saved.tared = 1;

  } else {
    // Reject very small changes or excessive movement during calibration.
    if (fabs(difference) < 100 ||
        calibrationMax-calibrationMin > fabs(difference)*0.02) {
      Serial.println(
        "Calibration unstable. Keep the scale still and try again."
      );
      return;
    }

    // Convert raw ADC counts into grams using the known reference mass.
    saved.factor = difference/knownMass;
    saved.calibrated = 1;
  }

  if (saveState()) {
    Serial.println(
      taring
        ? "Tare saved. Add the known mass, then enter cal <grams>."
        : "Calibration saved. Remove the known mass."
    );
  }

  // Discard old samples and wait for a fresh baseline after calibration.
  readingCount = position = 0;
  stable = false;
  feeding.reset(millis(), present);
}

// Read one ready HX711 sample without waiting for another conversion.
void read_weight() {
  if (!scale.is_ready()) {
    if (!scaleConnected()) stable = false;
    return;
  }

  long value = scale.read();

  // Values near the signed 24-bit limits indicate ADC saturation.
  if (labs(value) >= 8380000L) {
    readingCount = 0;
    stable = false;
    return;
  }

  lastReading = millis();

  // Collect calibration samples separately when a command requests them.
  if (calibrationLeft) {
    if (calibrationLeft == 30) {
      calibrationMin = calibrationMax = value;
    }

    calibrationMin = min(calibrationMin, value);
    calibrationMax = max(calibrationMax, value);
    calibrationSum += value;

    if (--calibrationLeft == 0) finishCalibration();
  }

  // Replace the oldest entry in the rolling sample window.
  readings[position] = value;
  readingTimes[position] = lastReading;
  position = (position+1)%WINDOW;

  if (readingCount < WINDOW) ++readingCount;
  stable = false;

  // Wait for calibration and a complete sample window before using grams.
  if (!saved.calibrated || readingCount != WINDOW) return;

  int64_t sum = 0;
  long low = readings[0], high = readings[0];

  for (uint8_t i=0; i<WINDOW; ++i) {
    sum += readings[i];
    low = min(low,readings[i]);
    high = max(high,readings[i]);
  }

  // Subtract the bowl offset, then convert the averaged reading to grams.
  food = (double(sum)/WINDOW-saved.zero)/saved.factor;

  // When full, the next write position contains the oldest sample.
  windowStart = readingTimes[position];

  // Accept the weight only when sample variation and measured range are valid.
  stable =
      (double(high)-low)/fabsf(saved.factor) <= STABLE_SPAN_G &&
      food >= -STABLE_SPAN_G &&
      food <= 15000;
}

// Require 60 ms at the new IR level to filter short signal glitches.
void confirmPresence(uint32_t now) {
  if (rawPresence != present &&
      uint32_t(now-rawSince) >= 60) {
    present = rawPresence;
    lastPresenceChange = rawSince;
    feeding.presence(present, rawSince);
  }
}

// Process stored transitions in order and update the debounced IR state.
void read_presence() {
  // Lost transitions make visit timing unreliable, so discard that visit.
  if (overflow) {
    noInterrupts();
    edgeOut = edgeIn;
    overflow = false;
    interrupts();

    rawPresence = present = digitalRead(IR_PIN) == LOW;
    rawSince = lastPresenceChange = millis();
    feeding.reset(millis(), present);

    Serial.println("Too much IR noise. Adjust the sensor.");
  }

  while (true) {
    noInterrupts();

    if (edgeOut == edgeIn) {
      interrupts();
      break;
    }

    // Copy one transition while the interrupt cannot change the buffer indexes.
    uint32_t at = edges[edgeOut].at;
    bool detected = edges[edgeOut].detected;

    edgeOut = (edgeOut+1)&31;
    interrupts();

    confirmPresence(at);
    rawPresence = detected;
    rawSince = at;
  }

  // Confirm the latest signal even if no additional edge has occurred.
  confirmPresence(millis());
}

// A weight increase alone does not create a refill; the button is required.
void handle_refill() {
  noInterrupts();

  // Consume the request once so holding the button cannot repeat it.
  bool pressed = refillPressed;
  refillPressed = false;
  interrupts();

  if (pressed && ready && !fault &&
      saved.calibrated && !calibrationLeft) {
    feeding.refill(millis());
  }
}

// Complete visits/refills and save valid records before attempting an upload.
void detect_session() {
  if (!ready || fault ||
      !saved.calibrated || calibrationLeft) return;

  // The detector waits for a stable weight after the pet leaves.
  feeding.tick(
    millis(), stable && scaleConnected(), windowStart, food
  );

  // Presence without a measurable weight decrease produces no database record.
  if (feeding.noEating) {
    feeding.noEating = false;
    lastOperation = "NO EATING";
    Serial.println("No consumption: no record sent.");
  }

  if (feeding.timedOut) {
    feeding.timedOut = false;
    lastOperation = "SENSOR TIMEOUT";
  }

  // Retain a completed event if the persistent queue has no free slot yet.
  if (!feeding.available || saved.count == QUEUE_SIZE) return;

  ReadingEvent e = feeding.event;

  // Check the server limits before adding an event to the queue.
  if (e.milligrams < 0 || e.milligrams > 15000000 ||
      (e.code == 1 && (e.duration < 1 || e.duration > 86400))) {
    fault = true;
    return;
  }

  if (!saved.count) nextSend = millis();

  // Assign a unique sequence number and keep the same data for any retries.
  Event &q = saved.queue[saved.count++];
  q = {};
  q.sequence = saved.nextSequence++;
  q.duration = e.duration;
  q.milligrams = e.milligrams;
  q.code = e.code;
  q.isTest = TEST_MODE;

  if (!saveState()) return;

  lastOperation =
      e.code == -1
        ? "REFILL"
        : "ATE " + String(e.milligrams/1000.0f,1) + " g";

  // Clear the previous AI warning when a new feeding event is completed.
  if (e.code == 1) warning = false;

  Serial.printf(
    "Saved <%ld, %.3f, %d>\n",
    long(e.duration), e.milligrams/1000.0, e.code
  );

  // The event is saved locally; wait for clear/stable conditions to re-arm.
  feeding.accepted(millis());
}

// Update the empty-bowl LED and expire any old AI warning.
void check_warning() {
  // Update the empty state only from stable readings with the IR clear.
  if (stable && scaleConnected() && !present) {
    if (food <= EMPTY_ON_G) empty = true;

    // The separate reset threshold prevents LED flickering near the limit.
    else if (food >= EMPTY_OFF_G) empty = false;
  }

  if (warning && int32_t(millis()-warningUntil) >= 0) {
    warning = false;
  }

  digitalWrite(
    RED_PIN,
    saved.calibrated && scaleConnected() && empty ? HIGH : LOW
  );

  // Use a 500 ms blink pattern for the optional yellow warning LED.
  digitalWrite(
    YELLOW_PIN,
    ENABLE_AI_LED && warning && ((millis()/500)&1) ? HIGH : LOW
  );
}

// Refresh the OLED at most four times per second.
void update_oled() {
  static uint32_t lastDraw = 0;
  if (!oledOK || uint32_t(millis()-lastDraw) < 250) return;

  lastDraw = millis();
  String title = lastOperation;

  // Show setup/errors first, then refill, empty-bowl, or active-visit status.
  if (!ready || fault) title = "STORAGE / STATE ERROR";
  else if (!scaleConnected()) title = "CHECK HX711";
  else if (calibrationLeft) title = "CALIBRATING...";
  else if (!saved.calibrated) title = "CALIBRATE VIA SERIAL";
  else if (saved.count == QUEUE_SIZE) title = "QUEUE FULL: FIX WIFI";
  else if (feeding.phase == Feeding::REFILL) title = "REFILL: SETTLING";
  else if (empty) title = "NO FOOD";
  else if (feeding.phase == Feeding::EATING) title = "PET NEAR BOWL";

  display.clearDisplay();
  display.setCursor(0,0);
  display.println("SMART PET FEEDER");
  display.setCursor(0,16);
  display.println(title);

  display.setCursor(0,32);

  if (saved.calibrated && scaleConnected()) {
    display.print("Food: ");
    display.print(max(0.0f,food),1);
    display.println(" g");
  }

  display.setCursor(0,46);
  display.print(
    WiFi.status() == WL_CONNECTED ? "WiFi OK  Q:" : "Offline  Q:"
  );

  // Q is the number of records still waiting for server confirmation.
  display.println(saved.count);

  display.setCursor(0,56);
  display.print(
    serverError ? "SERVER ERROR: SERIAL" : warning ? "AI: UNUSUAL" : ""
  );
  display.display();
}

// Retry a lost Wi-Fi connection every 15 seconds without a blocking wait loop.
void check_wifi() {
  if (WiFi.status() == WL_CONNECTED ||
      uint32_t(millis()-lastWiFi) < 15000) return;

  lastWiFi = millis();
  WiFi.disconnect();
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
}

// Start network requests only when the IR is clear and no unfinished
// visit or refill measurement remains.
bool quiet() {
  return !present &&
    !rawPresence &&
    digitalRead(IR_PIN) == HIGH &&
    uint32_t(millis()-lastPresenceChange) >= 2500 &&
    !calibrationLeft &&
    feeding.phase != Feeding::REFILL &&
    (feeding.phase != Feeding::EATING || feeding.available);
}

// Send a feeding record with POST or read the AI warning with GET.
int request(bool post, const String &body, const String &id,
            String &response, bool test=false) {
  BearSSL::WiFiClientSecure client;

  // HTTPS stays encrypted, but server certificate checks are disabled.
  client.setInsecure();

  // Reuse TLS session information when the server supports it.
  client.setSession(&tlsSession);
  client.setTimeout(5000);

  HTTPClient http;
  http.setTimeout(5000);
  http.setReuse(false);
  http.useHTTP10(true);

  if (!http.begin(client, post ? INSERT_URL : WARNING_URL)) {
    return -100;
  }

  // Authenticate the ESP using the device key stored in the PHP configuration.
  http.addHeader("X-Device-Key", DEVICE_KEY);

  // Test mode is sent as a header; feeding measurements remain three fields.
  if (test) http.addHeader("X-Test-Mode", "1");

  if (post) {
    http.addHeader("Content-Type", "application/json");
    http.addHeader("X-Event-ID", id);
  }

  int status = post ? http.POST(body) : http.GET();

  if (status > 0) response = http.getString();

  http.end();
  return status;
}

// Upload the oldest saved record and remove it only after a valid acknowledgment.
void send_record() {
  if (!saved.count || serverError ||
      int32_t(millis()-nextSend) < 0) return;

  Event &e = saved.queue[0];
  char id[80], body[100];

  // Reuse the event ID so the server can recognize a retransmitted record.
  snprintf(
    id, sizeof(id), "pet-%06lx-%08lx-%lu",
    (unsigned long)ESP.getChipId(),
    (unsigned long)saved.nonce,
    (unsigned long)e.sequence
  );

  // Send only duration, food amount, and activity code. The server adds time.
  snprintf(
    body, sizeof(body),
    "{\"duration_s\":%ld,\"ATE_g\":%.3f,\"code\":%d}",
    long(e.duration), e.milligrams/1000.0, e.code
  );

  String response;
  int status = request(true,body,id,response,e.isTest);
  StaticJsonDocument<1024> json;

  if ((status == 200 || status == 201) &&
      !deserializeJson(json,response) &&
      json["ok"] == true) {

    // Remove the acknowledged record and move the remaining records forward.
    for (uint8_t i=1; i<saved.count; ++i) {
      saved.queue[i-1] = saved.queue[i];
    }

    --saved.count;
    if (!saveState()) return;

    Serial.printf(
      "Server accepted %s; queued=%u\n",id,saved.count
    );

    retryDelay = 3000;
    nextSend = millis()+1000;

    if (!saved.count) nextPoll = millis();

  } else {
    Serial.printf(
      "Upload HTTP %d: %.160s\n",status,response.c_str()
    );

    // Pause uploads for client/configuration errors that need correction.
    // Timeouts and rate-limit responses remain eligible for automatic retries.
    serverError =
        status >= 400 && status < 500 &&
        status != 408 && status != 429;

    if (serverError) {
      Serial.println(
        "Record kept. Fix server/config, then enter retry."
      );
    }

    // Increase the retry delay for temporary failures, up to one minute.
    nextSend = millis()+retryDelay;
    retryDelay = retryDelay < 30000 ? retryDelay*2 : 60000;
  }
}

// Read the PHP warning result; Gemini requests are handled by the server.
void poll_warning() {
  if (!ENABLE_AI_LED || TEST_MODE || saved.count ||
      int32_t(millis()-nextPoll) < 0) return;

  // Check at most once every 30 seconds while the system is idle.
  nextPoll = millis()+30000;

  String response;
  int status = request(false,"","",response);
  StaticJsonDocument<512> json;

  if (status == 200 &&
      !deserializeJson(json,response) &&
      json["ok"] == true) {

    uint32_t seconds = json["valid_for_s"] | 0UL;
    warning = json["warning"] == true && seconds > 0;

    // Retain a warning for at most 60 seconds without a successful refresh.
    warningUntil =
        millis()+(seconds < 60 ? seconds : 60)*1000;
  }
}

// Handle calibration, status, and retry commands from the Serial Monitor.
void serial_commands() {
  while (Serial.available()) {
    char c = Serial.read();

    // Ignore carriage returns and process a command when Enter is pressed.
    if (c == '\r') continue;

    if (c != '\n') {
      if (command.length() < 80) command += c;
      continue;
    }

    command.trim();

    // Storage is formatted only after an explicit setup command.
    if (command == "FORMAT" && !fsOK && !fault) {
      if (LittleFS.format()) ESP.restart();
      else Serial.println("Format failed.");

    } else if (command == "retry") {
      // Resume uploads after correcting a server or device-key problem.
      serverError = false;
      nextSend = millis();
      retryDelay = 3000;

    } else if (command == "status") {
      // Print the current calibration, weight, IR, and queue information.
      Serial.printf(
        "cal=%u food=%.2f stable=%d IR=%d queued=%u\n",
        saved.calibrated,food,stable,present,saved.count
      );

    } else if (command == "tare" ||
               command.startsWith("cal ")) {

      // Allow calibration only outside visits/refills with a clear IR sensor.
      if (!ready || fault || !scaleConnected() ||
          present || calibrationLeft ||
          feeding.phase == Feeding::EATING ||
          feeding.phase == Feeding::REFILL) {

        Serial.println(
          "Check HX711/storage and keep the IR clear first."
        );

      } else {
        taring = command == "tare";
        knownMass = command.substring(4).toFloat();

        // A known mass must be finite and within the supported weight range.
        if (!taring &&
            (!saved.tared || !isfinite(knownMass) ||
             knownMass < 20 || knownMass > 15000)) {

          Serial.println(
            "Tare first, then use cal <grams>, from 20 to 15000."
          );

        } else {
          // Begin collecting samples over subsequent loop iterations.
          calibrationSum = 0;
          calibrationLeft = 30;
          feeding.reset(millis(),present);

          Serial.println(
            "Keep still: collecting 30 readings."
          );
        }
      }

    } else {
      Serial.println(
        "Commands: tare | cal 500 | status | retry | "
        "FORMAT (first setup)"
      );
    }

    command = "";
  }
}

// Initialize hardware, restore saved state, and start the Wi-Fi connection.
void setup() {
  Serial.begin(115200);
  command.reserve(80);

  // Both the IR output and the refill button are active LOW.
  pinMode(IR_PIN,INPUT_PULLUP);
  pinMode(REFILL_PIN,INPUT_PULLUP);
  pinMode(RED_PIN,OUTPUT);
  pinMode(YELLOW_PIN,OUTPUT);

  digitalWrite(RED_PIN,LOW);
  digitalWrite(YELLOW_PIN,LOW);

  // Use the current sensor level so startup does not create a false visit.
  rawPresence = present = digitalRead(IR_PIN) == LOW;
  rawSince = lastPresenceChange = millis();
  feeding.reset(millis(),present);

  // Capture both detection/removal edges and button press/release edges.
  attachInterrupt(
    digitalPinToInterrupt(IR_PIN),presenceInterrupt,CHANGE
  );

  attachInterrupt(
    digitalPinToInterrupt(REFILL_PIN),buttonInterrupt,CHANGE
  );

  // Start the 128x64 I2C OLED at address 0x3C.
  Wire.begin(OLED_SDA,OLED_SCL);
  oledOK = display.begin(SSD1306_SWITCHCAPVCC,0x3C);

  if (oledOK) {
    display.setTextSize(1);
    display.setTextColor(SSD1306_WHITE);
  } else {
    Serial.println("Check OLED wiring/address 0x3C.");
  }

  scale.begin(HX_DT,HX_SCK);
  startStorage();

  // Avoid rewriting Wi-Fi settings to flash during connection attempts.
  // Calibration and queued events are stored separately in LittleFS.
  WiFi.persistent(false);
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID,WIFI_PASSWORD);
  lastWiFi = millis();

  Serial.println(
    "Ready. Calibration is saved; "
    "there is no automatic startup tare."
  );
}

// Repeatedly sample inputs, process events, update outputs, and service networking.
void loop() {
  read_presence();
  read_weight();
  serial_commands();
  handle_refill();
  detect_session();
  check_warning();
  update_oled();
  check_wifi();

  // Prioritize queued records before requesting another AI warning update.
  if (ready && !fault && quiet() &&
      WiFi.status() == WL_CONNECTED) {
    if (saved.count) send_record();
    else poll_warning();
  }

  // Allow background Wi-Fi work and watchdog servicing.
  yield();
}
