# Smart Garden IoT

Smart Garden pairs ESP32 sensor firmware with a Laravel dashboard. A device retrieves its configuration, reports readings and can buffer measurements during an outage. The dashboard presents device status, historical readings and alerts.

## Architecture

- The [Arduino sketch](firmware/standalone/Smart_Garden/Smart_Garden.ino) implements the device loop. The reusable C++ headers also support host-side tests for sleep schedules, acknowledgements and alert behavior.
- The Laravel 13 API authenticates devices with bearer tokens. It accepts heartbeats, diagnostics, individual readings and batches. Client reading IDs support deduplication.
- The Blade dashboard uses Tailwind CSS and Chart.js. Device management and configuration use authenticated web sessions.
- The plant health score combines environmental readings. Soil calibration is provisional until checked against the physical sensor.

## Local dashboard

Use PHP 8.4 or later with SQLite support, Composer, Node.js and npm. Use a fresh local development database. Keep production settings separate.

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
```

The example uses local SQLite. No reverse proxy is trusted by default. When using a reverse proxy, configure only its actual address in `TRUSTED_PROXIES`. Leave `DB_DATABASE` unset to use the default `database/database.sqlite` file. Enter admin credentials at the interactive prompt.

```bash
php artisan migrate
php artisan garden:create-admin
npm ci
npm run build
php artisan serve --host=127.0.0.1 --port=8000
```

Sign in at `http://127.0.0.1:8000/login` and open the devices page. A fresh database has no device telemetry. To explore sample readings without a board, use `php artisan db:seed --class=SyntheticDemoSeeder` only in a fresh local demo database. It creates synthetic devices and prints a generated demo password when no override is configured.

## Configure the ESP32

The sketch has a deliberate compile guard. Each board needs its own verified pin assignments and credentials. Keep the tracked template unchanged.

1. Copy the entire `firmware/standalone/Smart_Garden` directory into the ignored `firmware/local/` directory. Open the copied sketch in the Arduino IDE.
2. Install the Espressif ESP32 board package, Adafruit DHT sensor library and Unified Sensor, ArduinoJson 7 and ReadyMail. The sketch lists the optional InfluxDB dependency.
3. Confirm the DHT, soil power, soil ADC and potentiometer ADC connections against your actual wiring. Set the four GPIO definitions, check the sampling logic and only then set `PINS_VERIFIED_FROM_ORIGINAL_SKETCH` to `1`.
4. Configure the local copy with Wi-Fi details, a reachable HTTPS API, a device UID and token, the server root CA and any notification settings. Keep strict TLS enabled. Calibrate the sensors on the actual board.

For the [device API](backend/routes/api.php), the board fetches `GET /api/v1/device/config` before sending readings to `POST /api/v1/telemetry` or `POST /api/v1/telemetry/batch`. Schedule `garden:check-offline` through Laravel's scheduler for periodic device checks.

## Checks

From the repository root on Linux with a C++17 compiler and the backend development dependencies installed, run the following checks.

```bash
g++ -std=c++17 -Wall -Wextra firmware/tests/firmware_logic_tests.cpp -o /tmp/garden-logic
/tmp/garden-logic
cd backend
vendor/bin/phpunit tests/Unit/PlantHealthCalculatorTest.php
```

Five host-side firmware checks and three PHP tests with 14 assertions passed during the portfolio review. These covered sensor scoring, configuration, alert behavior, buffering and retry logic. Hardware operation, field calibration and database integration were outside that run.

## Credits

The **Smart Garden university team** developed the original ESP32 sensor and notification integrations. The standalone sketch retains those integrations and the optional InfluxDB path, disabled by default. It credits the firmware library authors in its header. The backend uses the Laravel application skeleton. See the [Laravel copyright and license notice](THIRD_PARTY_NOTICES.md).
