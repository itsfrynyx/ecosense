#include <ESP8266WiFi.h>
#include <ESP8266HTTPClient.h>
#include <DHT.h>

const char* WIFI_SSID = "YOUR_WIFI_SSID";
const char* WIFI_PASSWORD = "YOUR_WIFI_PASSWORD";

// Replace this with your computer's local IPv4 address from ipconfig.
const char* API_URL = "http://YOUR_XAMPP_HOST/EcoSenseApp/api.php?action=reading";

constexpr uint8_t DHT_PIN = D4;
constexpr uint8_t RAIN_DO_PIN = D5;
constexpr uint8_t BUZZER_PIN = D6;
constexpr float HIGH_TEMPERATURE_C = 35.0f;
constexpr unsigned long TEMPERATURE_BEEP_MS = 200;
constexpr unsigned long SEND_INTERVAL_MS = 10000;

DHT dht(DHT_PIN, DHT22);
unsigned long lastSend = 0;
bool wasHot = false;

void setup() {
  Serial.begin(115200);
  pinMode(RAIN_DO_PIN, INPUT_PULLUP);
  digitalWrite(BUZZER_PIN, HIGH);
  pinMode(BUZZER_PIN, OUTPUT);
  dht.begin();
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  Serial.println("Connecting to Wi-Fi...");
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
}

void loop() {
  const unsigned long now = millis();
  if (now - lastSend < SEND_INTERVAL_MS) return;
  lastSend = now;

  const int digitalOutput = digitalRead(RAIN_DO_PIN);
  const bool rain = digitalOutput == LOW;
  Serial.print("Rain DO: ");
  Serial.print(digitalOutput);
  Serial.println(rain ? " (wet)" : " (dry)");

  const float temperature = dht.readTemperature();
  if (!isnan(temperature)) {
    const bool isHot = temperature > HIGH_TEMPERATURE_C;
    if (isHot && !wasHot) {
      digitalWrite(BUZZER_PIN, LOW);
      delay(TEMPERATURE_BEEP_MS);
      digitalWrite(BUZZER_PIN, HIGH);
    }
    wasHot = isHot;
  }

  const wl_status_t wifiStatus = WiFi.status();
  if (wifiStatus != WL_CONNECTED) {
    Serial.print("Wi-Fi offline. Status: ");
    Serial.println(static_cast<int>(wifiStatus));
    return;
  }

  const float humidity = dht.readHumidity();
  if (isnan(temperature) || isnan(humidity)) {
    Serial.println("DHT22 read failed; check its wiring.");
    return;
  }

  WiFiClient client;
  HTTPClient http;
  http.setTimeout(5000);
  if (!http.begin(client, API_URL)) {
    Serial.println("Could not start HTTP request.");
    return;
  }

  http.addHeader("Content-Type", "application/json");
  String payload = "{\"temp\":" + String(temperature, 1)
      + ",\"hum\":" + String(humidity, 1)
      + ",\"rain\":" + (rain ? "true" : "false")
      + ",\"raw\":" + String(digitalOutput) + "}";

  const int responseCode = http.POST(payload);
  Serial.print("Reading sent; HTTP ");
  Serial.println(responseCode);
  if (responseCode > 0) {
    Serial.println(http.getString());
  } else {
    Serial.println(http.errorToString(responseCode));
  }
  http.end();
}
