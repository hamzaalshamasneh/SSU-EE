# EE470 — AI-Powered Smart Pet Feeding & Health Monitoring

An IoT pet-feeding monitor built using an ESP8266 NodeMCU, a modified digital scale, an HX711, an IR proximity sensor, and an OLED display.

The system measures feeding duration and food consumption, stores events through a PHP/MySQL server, and displays the results on a web dashboard. Google Gemini analyzes recent feeding activity through the PHP server.

## Project links

- [Web dashboard](https://hamzaalshamasneh.com/Chartjs/pet_dashboard.php)
- [EE470 semester webpage](https://hamzaalshamasneh.com/IoT.html)

## Main features

- Weight measurements in grams using an HX711.
- Saved tare and calibration settings.
- IR-based detection of visits to the food bowl.
- Feeding duration and food-consumption calculations.
- Button-triggered refill recording.
- OLED operation and diagnostic messages.
- Red LED indication when the bowl is empty.
- Duplicate protection using persistent event IDs.
- Web graphs and consumption statistics.
- Server-side Gemini analysis.
- Optional blinking yellow LED for AI warnings.

## How it works

1. The HX711 reads the scale’s load-cell bridge.
2. The IR sensor detects a pet approaching the bowl.
3. After the pet leaves and the weight settles, the ESP calculates the food consumed.
4. The ESP sends the event to PHP over HTTPS.
5. PHP adds the reception timestamp and stores the record in MySQL.
6. The dashboard displays graphs, statistics, and event records.
7. Pressing **Analyze** requests a Gemini analysis through PHP.

The ESP does not communicate directly with Gemini or MySQL.

A refill is recorded only after the refill pushbutton is pressed and released. Presence without measurable consumption does not create a database record.

## Hardware

- ESP8266 NodeMCU ESP-12E development board.
- Modified digital scale with its existing four-load-cell bridge.
- HX711 amplifier module.
- KY-032 digital IR proximity sensor.
- SSD1306 128×64 I²C OLED, address `0x3C`.
- Normally open momentary refill pushbutton.
- Physical ON/OFF switch.
- Red LED with a 220–330 Ω series resistor.
- Optional yellow LED with its own 220–330 Ω resistor.
- Breadboard, jumper wires, and secure scale-wire connections.
- Battery-powered regulated 5 V supply.

## Project files

The following layout keeps the firmware, server code, and documentation organized.

| File or directory | Purpose |
|---|---|
| `platformio.ini` | NodeMCU board settings and library dependencies. |
| `src/main.cpp` | Main ESP8266 program. |
| `include/config.h` | Libraries, settings, pin assignments, and feeding detector. |
| `server/public_html/Chartjs/pet_common.php` | Shared PHP functions and configuration loading. |
| `server/public_html/Chartjs/pet_insert.php` | Receives and stores device events. |
| `server/public_html/Chartjs/pet_data.php` | Provides records and statistics as JSON. |
| `server/public_html/Chartjs/pet_dashboard.php` | Webpage, graphs, and dashboard controls. |
| `server/public_html/Chartjs/pet_analyze.php` | Retrieves eating records and communicates with Gemini. |
| `server/public_html/Chartjs/pet_warning.php` | Provides the AI-warning state to the ESP. |
| `server/pet_private/config.example.php` | Server configuration template containing placeholders. |
| `database/schema.sql` | Complete database structure; add the setup SQL or a structure-only export. |


## Configuration and credentials

Public GitHub files contain placeholders. Real credentials belong in the private local project and the private Hostinger configuration.

| Location | Values |
|---|---|
| Public `include/config.h` | Placeholder Wi-Fi credentials and device key. |
| Local `include/config.h` used to upload the ESP | Real Wi-Fi credentials and device key. |
| Public `config.example.php` | Placeholder database credentials, device key, and Gemini key. |
| Hostinger `pet_private/config.php` | Real server credentials and API keys. |

The **device key** is a shared secret between the ESP and PHP. Both copies must match. The ESP includes it in the `X-Device-Key` request header.

The **Gemini API key** stays on the PHP server.

## Set up the PHP server

1. Create a MySQL database and database user.
2. Import the complete project schema.
3. Copy the files from `server/public_html/Chartjs/` into Hostinger’s `public_html/Chartjs/`.
4. Create `pet_private` beside `public_html`, outside the public web directory.
5. Copy the configuration example there and rename it to `config.php`.
6. Enter the real database credentials, device key, Gemini key, and Gemini model in that private configuration.
7. Publish/deploy the website files as required by the hosting file manager.
8. Open the dashboard and confirm that its data request succeeds.

Preserve the capitalization of `Chartjs` and the PHP filenames.

The repository’s `server` directory is only an organizational folder. It is not included in the website URL.

PHP requires MySQL access and the PDO MySQL, cURL, and JSON functionality used by the server files.

### Database structure

The required `FeedingEvents` fields include:

- `event_id`
- `timestamp`
- `duration_s`
- `ATE_g`
- `code`

## Serial Monitor commands

Type a command into Serial Monitor and press Enter.

| Command | Purpose |
|---|---|
| `status` | Print calibration state, food weight, stability, IR state, and queue count. |
| `tare` | Save the empty bowl as the zero reference. |
| `cal 500` | Calibrate using an actual 500 g reference; substitute the known mass. |
| `retry` | Resume uploads after correcting a server/configuration error. |
| `FORMAT` | Initialize storage when explicitly prompted during first setup. |

`status` only prints diagnostics. Normal monitoring runs automatically after calibration.

## Normal operation

### Refill

Add food, press and release the refill button, remove hands, and wait for stable weight.

The refill amount is the **new total food weight in the bowl**.

### Eating event

The IR sensor starts a visit. After the pet leaves, the program waits for:

- Two seconds without IR presence.
- A fresh 10-sample weight window with a spread no greater than 1.5 g.

It then calculates the weight decrease. The two-second inactivity wait is excluded from the reported eating duration.

Consumption below 2 g is ignored as a noise threshold. These settings are configurable in `config.h` and must be checked against the actual scale’s noise.

### Empty bowl

A stable food weight at or below 10 g turns on the red LED. It turns off at 13 g or above to prevent flickering around the threshold.

### OLED

The OLED automatically displays operations such as `REFILL`, `ATE 25.0 g`, and `NO FOOD`, together with weight, Wi-Fi state, and queue information.

`Q` is the number of records awaiting upload. Commands are entered through Serial Monitor, not the OLED.


## Dashboard and Gemini

Select **Live data** to see events from the default firmware configuration. Test-mode records are separate.

The dashboard displays:

- Food-consumption bar graph.
- Feeding-duration bar graph using the same time range.
- Today’s total consumption.
- Today’s consumption speed.
- Average daily consumption over seven calendar days, including days with zero consumption.
- Consumption speed over the selected period.
- Event records and Gemini results.

Consumption speed is total consumed grams divided by total feeding seconds. Refill events are excluded from eating graphs and consumption statistics.

After collecting previous eating records, press **Analyze**. PHP retrieves up to the latest 20 valid eating records and asks Gemini to compare the latest event with earlier measurements.

An AI-service failure should display an error while ordinary event recording and dashboard data continue working.

For the optional yellow LED, the ESP polls the server approximately every 30 seconds while idle. A valid unusual-feeding warning makes the LED blink. Normal results leave it off.
