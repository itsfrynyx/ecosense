<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function readJsonBody(): array
{
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) {
        respond(400, ['error' => 'A valid JSON request body is required.']);
    }
    return $body;
}

function validNumber($value, float $min, float $max): bool
{
    return is_numeric($value) && is_finite((float)$value)
        && (float)$value >= $min && (float)$value <= $max;
}

function detectAlerts(?array $previous, array $reading, float $temperatureHigh, float $humidityHigh): array
{
    $hot = (float)$reading['temp'] > $temperatureHigh;
    $humid = (float)$reading['hum'] > $humidityHigh;
    $rain = (bool)$reading['rain'];
    $alerts = [];

    if ($rain && (!$previous || !(bool)$previous['rain'])) {
        $alerts[] = ['rain', 'Rain detected', 'The rain sensor is wet. Cover seedbeds and pause spraying.'];
    } elseif (!$rain && $previous && (bool)$previous['rain']) {
        $alerts[] = ['ok', 'Rain stopped', 'The rain sensor is dry again.'];
    }
    if ($hot && (!$previous || (float)$previous['temp'] <= $temperatureHigh)) {
        $alerts[] = ['bad', 'High temperature', (float)$reading['temp'] . ' °C is above your ' . $temperatureHigh . ' °C limit. Provide shade.'];
    } elseif (!$hot && $previous && (float)$previous['temp'] > $temperatureHigh) {
        $alerts[] = ['ok', 'Temperature back to normal', 'Temperature is within your ' . $temperatureHigh . ' °C limit.'];
    }
    if ($humid && (!$previous || (float)$previous['hum'] <= $humidityHigh)) {
        $alerts[] = ['rain', 'High humidity', round((float)$reading['hum']) . '% is above your ' . $humidityHigh . '% limit. Watch for fungal disease.'];
    } elseif (!$humid && $previous && (float)$previous['hum'] > $humidityHigh) {
        $alerts[] = ['ok', 'Humidity back to normal', 'Humidity is within your ' . $humidityHigh . '% limit.'];
    }

    return $alerts;
}

try {
    $pdo = new PDO(
        'mysql:host=127.0.0.1;dbname=ecosense_db;charset=utf8mb4',
        'root',
        '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = $_GET['action'] ?? '';

    if ($method === 'GET' && $action === 'bootstrap') {
        $readings = $pdo->query(
            'SELECT temperature, humidity, rain, raw_value, UNIX_TIMESTAMP(recorded_at) * 1000 AS recorded_ms
             FROM readings ORDER BY id DESC LIMIT 400'
        )->fetchAll();
        $readings = array_reverse(array_map(static function (array $row): array {
            return [
                't' => (int)$row['recorded_ms'],
                'temp' => (float)$row['temperature'],
                'hum' => (float)$row['humidity'],
                'rain' => (bool)$row['rain'],
                'raw' => (int)$row['raw_value'],
            ];
        }, $readings));

        $settings = $pdo->query(
            'SELECT temperature_high, humidity_high, led_enabled FROM settings WHERE id = 1'
        )->fetch();
        $pdo->beginTransaction();
        $backfill = $pdo->prepare(
            'INSERT IGNORE INTO app_migrations (migration_key) VALUES (:migration_key)'
        );
        $backfill->execute([':migration_key' => 'alert_history_backfill_v1']);
        if ($backfill->rowCount() === 1
            && (int)$pdo->query('SELECT COUNT(*) FROM alerts')->fetchColumn() === 0) {
            $historicalReadings = $pdo->query(
                'SELECT temperature, humidity, rain,
                        UNIX_TIMESTAMP(recorded_at) * 1000 AS recorded_ms
                 FROM readings ORDER BY id'
            )->fetchAll();
            if ($historicalReadings) {
                $temperatureHigh = $settings ? (float)$settings['temperature_high'] : 35;
                $humidityHigh = $settings ? (float)$settings['humidity_high'] : 90;
                $previous = null;
                $insertHistoricalAlert = $pdo->prepare(
                    'INSERT INTO alerts (kind, title, message, occurred_at)
                     VALUES (:kind, :title, :message, FROM_UNIXTIME(:occurred_ms / 1000))'
                );
                foreach ($historicalReadings as $row) {
                    $reading = [
                        'temp' => (float)$row['temperature'],
                        'hum' => (float)$row['humidity'],
                        'rain' => (bool)$row['rain'],
                    ];
                    foreach (detectAlerts($previous, $reading, $temperatureHigh, $humidityHigh) as $alert) {
                        $insertHistoricalAlert->execute([
                            ':kind' => $alert[0],
                            ':title' => $alert[1],
                            ':message' => $alert[2],
                            ':occurred_ms' => (int)$row['recorded_ms'],
                        ]);
                    }
                    $previous = $reading;
                }
            }
        }
        $pdo->commit();
        $alerts = $pdo->query(
            'SELECT kind, title, message, UNIX_TIMESTAMP(occurred_at) * 1000 AS occurred_ms
             FROM alerts ORDER BY id DESC LIMIT 500'
        )->fetchAll();

        respond(200, [
            'readings' => $readings,
            'alerts' => array_map(static function (array $row): array {
                return [
                    'kind' => $row['kind'],
                    'title' => $row['title'],
                    'text' => $row['message'],
                    't' => (int)$row['occurred_ms'],
                ];
            }, $alerts),
            'settings' => $settings ? [
                'tHigh' => (float)$settings['temperature_high'],
                'hHigh' => (float)$settings['humidity_high'],
                'led' => (bool)$settings['led_enabled'],
            ] : ['tHigh' => 35, 'hHigh' => 90, 'led' => true],
        ]);
    }

    if ($method === 'GET' && $action === 'history') {
        $page = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
        $filter = $_GET['filter'] ?? 'all';
        if ($page === false || $page === null || $page < 1 || $page > 214748364
            || !in_array($filter, ['all', 'rain', 'alerts'], true)) {
            respond(400, ['error' => 'Invalid history page or filter.']);
        }

        $settings = $pdo->query(
            'SELECT temperature_high, humidity_high FROM settings WHERE id = 1'
        )->fetch();
        $temperatureHigh = $settings ? (float)$settings['temperature_high'] : 35;
        $humidityHigh = $settings ? (float)$settings['humidity_high'] : 90;
        $where = '';
        $parameters = [];
        if ($filter === 'rain') {
            $where = ' WHERE rain = 1';
        } elseif ($filter === 'alerts') {
            $where = ' WHERE temperature > :temperature_high OR humidity > :humidity_high';
            $parameters = [
                ':temperature_high' => $temperatureHigh,
                ':humidity_high' => $humidityHigh,
            ];
        }

        $count = $pdo->prepare('SELECT COUNT(*) FROM readings' . $where);
        $count->execute($parameters);
        $total = (int)$count->fetchColumn();
        $offset = ($page - 1) * 10;
        $query = $pdo->prepare(
            'SELECT temperature, humidity, rain, raw_value,
                    UNIX_TIMESTAMP(recorded_at) * 1000 AS recorded_ms
             FROM readings' . $where . ' ORDER BY id DESC LIMIT 10 OFFSET ' . $offset
        );
        $query->execute($parameters);
        $pageReadings = array_map(static function (array $row): array {
            return [
                't' => (int)$row['recorded_ms'],
                'temp' => (float)$row['temperature'],
                'hum' => (float)$row['humidity'],
                'rain' => (bool)$row['rain'],
                'raw' => (int)$row['raw_value'],
            ];
        }, $query->fetchAll());

        respond(200, ['readings' => $pageReadings, 'total' => $total, 'page' => $page]);
    }

    if ($method === 'POST') {
        $body = readJsonBody();

        if ($action === 'reading') {
            $entries = isset($body['readings']) ? $body['readings'] : [$body];
            if (!is_array($entries) || count($entries) < 1 || count($entries) > 400) {
                respond(400, ['error' => 'Submit between 1 and 400 readings.']);
            }

            $insert = $pdo->prepare(
                'INSERT INTO readings (temperature, humidity, rain, raw_value, recorded_at)
                 VALUES (:temperature, :humidity, :rain, :raw_value,
                         COALESCE(FROM_UNIXTIME(:recorded_ms / 1000), CURRENT_TIMESTAMP(3)))'
            );
            $insertAlert = $pdo->prepare(
                'INSERT INTO alerts (kind, title, message, occurred_at)
                 VALUES (:kind, :title, :message,
                         COALESCE(FROM_UNIXTIME(:occurred_ms / 1000), CURRENT_TIMESTAMP(3)))'
            );
            $thresholds = $pdo->query(
                'SELECT temperature_high, humidity_high FROM settings WHERE id = 1'
            )->fetch();
            $temperatureHigh = $thresholds ? (float)$thresholds['temperature_high'] : 35;
            $humidityHigh = $thresholds ? (float)$thresholds['humidity_high'] : 90;
            $previous = $pdo->query(
                'SELECT temperature, humidity, rain FROM readings ORDER BY id DESC LIMIT 1'
            )->fetch();
            if ($previous) {
                $previous = [
                    'temp' => (float)$previous['temperature'],
                    'hum' => (float)$previous['humidity'],
                    'rain' => (bool)$previous['rain'],
                ];
            }
            $pdo->beginTransaction();
            foreach ($entries as $entry) {
                if (!is_array($entry)
                    || !validNumber($entry['temp'] ?? null, -40, 80)
                    || !validNumber($entry['hum'] ?? null, 0, 100)
                    || !validNumber($entry['raw'] ?? null, 0, 1023)
                    || (isset($entry['t']) && !validNumber($entry['t'], 0, 4102444800000))
                    || !is_bool($entry['rain'] ?? null)) {
                    $pdo->rollBack();
                    respond(400, ['error' => 'Reading values are outside the accepted ranges.']);
                }
                $insert->execute([
                    ':temperature' => $entry['temp'],
                    ':humidity' => $entry['hum'],
                    ':rain' => $entry['rain'] ? 1 : 0,
                    ':raw_value' => (int)$entry['raw'],
                    ':recorded_ms' => $entry['t'] ?? null,
                ]);

                $reading = [
                    'temp' => $entry['temp'],
                    'hum' => $entry['hum'],
                    'rain' => $entry['rain'],
                ];
                foreach (detectAlerts($previous, $reading, $temperatureHigh, $humidityHigh) as $alert) {
                    $insertAlert->execute([
                        ':kind' => $alert[0],
                        ':title' => $alert[1],
                        ':message' => $alert[2],
                        ':occurred_ms' => $entry['t'] ?? null,
                    ]);
                }
                $previous = [
                    'temp' => $entry['temp'],
                    'hum' => $entry['hum'],
                    'rain' => $entry['rain'],
                ];
            }
            $pdo->commit();
            respond(201, ['saved' => count($entries)]);
        }

        if ($action === 'settings') {
            if (!validNumber($body['tHigh'] ?? null, 20, 50)
                || !validNumber($body['hHigh'] ?? null, 50, 100)
                || !is_bool($body['led'] ?? null)) {
                respond(400, ['error' => 'Settings are outside the accepted ranges.']);
            }
            $save = $pdo->prepare(
                'INSERT INTO settings (id, temperature_high, humidity_high, led_enabled)
                 VALUES (1, :temperature_high, :humidity_high, :led_enabled)
                 ON DUPLICATE KEY UPDATE
                   temperature_high = VALUES(temperature_high),
                   humidity_high = VALUES(humidity_high),
                   led_enabled = VALUES(led_enabled)'
            );
            $save->execute([
                ':temperature_high' => $body['tHigh'],
                ':humidity_high' => $body['hHigh'],
                ':led_enabled' => $body['led'] ? 1 : 0,
            ]);
            respond(200, ['saved' => true]);
        }
    }

    respond(404, ['error' => 'Unknown API action.']);
} catch (PDOException $error) {
    error_log('EcoSense database error: ' . $error->getMessage());
    respond(503, ['error' => 'Cannot connect to the EcoSense database. Check that XAMPP MySQL is running and ecosense_db has been imported.']);
} catch (Throwable $error) {
    error_log('EcoSense API error: ' . $error->getMessage());
    respond(500, ['error' => 'The EcoSense API could not complete the request.']);
}
