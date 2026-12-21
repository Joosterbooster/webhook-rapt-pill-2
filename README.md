# RAPT Pill webhook

PHP-endpoint dat telemetrie van een RAPT Pill Hydrometer (via een RAPT *Data Stream*, voorheen webhook) ontvangt, de `X-RAPT-Signature` controleert en elke meting als JSON-regel logt in `logs/telemetry.log`.

## Bestanden

| Bestand | Doel |
|---|---|
| `webhook.php` | Het endpoint |
| `brewfather.php` | Cron-script dat de laatste meting doorstuurt naar Brewfather |
| `config.example.php` | Voorbeeldconfiguratie voor het signing secret en Brewfather |
| `.htaccess` | Blokkeert directe toegang tot `config.php` (Apache) |
| `logs/.htaccess` | Blokkeert directe toegang tot de logs (Apache) |

## Installatie

1. Upload de bestanden naar je webserver (PHP 8.0 of hoger).
2. Zorg dat de webserver schrijfrechten heeft op de map `logs/`.
3. Stel het signing secret in, op één van deze manieren:
   - environment variable `RAPT_SIGNING_SECRET`, of
   - kopieer `config.example.php` naar `config.php` en vul `signing_secret` in.

   Zonder secret antwoordt het endpoint met `500`.
4. Gebruik je nginx in plaats van Apache? Blokkeer dan zelf de toegang tot `config.php` en `logs/`, bijvoorbeeld:

   ```nginx
   location ~ ^/(config\.php|config\.example\.php|logs/) { deny all; }
   ```

## RAPT instellen

1. Log in op [brew.rapt.io](https://brew.rapt.io/).
2. Ga via je profielfoto naar **Manage Account** → **My Integrations**.
3. Kies bij **RAPT Brew Data Stream** voor **+Create Stream** → **Custom**.
4. Vul als URL in: `https://<jouw-domein>/webhook.php`.
5. Gebruik hetzelfde signing secret als in stap 3 van de installatie.

## Verwachte payload

```json
{
  "event": "telemetry",
  "deviceId": "78-e3-6d-3c-a3-f4_HASH0E3AFD3A",
  "deviceType": "PillHydrometer",
  "name": "Yellow Pill",
  "timestamp": "2026-12-13T13:03:23.459Z",
  "data": {
    "temperature": 16.25,
    "gravity": 1.4716,
    "gravity_velocity": -2.401,
    "battery": 48.816,
    "rssi": -65
  }
}
```

Het endpoint controleert dat:

- `event` gelijk is aan `"telemetry"`;
- `deviceId`, `deviceType`, `name` en `timestamp` aanwezig en tekst zijn;
- `data.temperature`, `data.gravity`, `data.gravity_velocity`, `data.battery` en `data.rssi` aanwezig en numeriek zijn.

Andere velden worden niet opgeslagen.

## Signature

De header `X-RAPT-Signature` wordt gecontroleerd als **HMAC-SHA256 over de ruwe request body** met het signing secret. Geaccepteerd worden:

- hex (`a1b2...`)
- base64 (`obL...=`)
- beide met prefix `sha256=`

> RAPT documenteert het exacte signature-formaat niet. Krijgen echte RAPT-verzoeken een `401`, dan wijkt het formaat af en moet `isValidSignature()` in `webhook.php` worden aangepast.

## Responses

| Status | Betekenis |
|---|---|
| `200` | `{"status":"ok"}`: meting gelogd |
| `400` | Ongeldige JSON, onbekend event of ontbrekend/ongeldig veld |
| `401` | Ontbrekende of ongeldige signature |
| `405` | Geen `POST`-verzoek |
| `500` | Signing secret niet ingesteld of log niet schrijfbaar |

## Logformaat

`logs/telemetry.log` bevat één JSON-object per regel. Elke meting wordt ook als CSV-regel opgeslagen in `logs/telemetry.csv`, met een header en dezelfde velden. Bij elke nieuwe meting worden CSV-regels ouder dan zeven dagen verwijderd; zonder nieuwe metingen vindt die opruiming niet plaats. De JSON-log blijft ongewijzigd.

Voorbeeldregel uit `logs/telemetry.log`:

```json
{"received_at":"2026-12-18T14:41:11Z","timestamp":"2026-12-13T13:03:23.459Z","deviceId":"78-e3-6d-3c-a3-f4_HASH0E3AFD3A","deviceType":"PillHydrometer","name":"Yellow Pill","temperature":16.25,"gravity":1.4716,"gravity_velocity":-2.401,"battery":48.816,"rssi":-65}
```

`received_at` is het moment van ontvangst (UTC); `timestamp` is de tijd die RAPT meestuurt.

## Doorsturen naar Brewfather

`brewfather.php` leest de laatste regel uit `logs/telemetry.log`. Staat de combinatie `timestamp` + `deviceId` nog niet in `logs/brewfather_sent.csv`, dan wordt de meting als JSON gepost naar de Brewfather Custom Stream. De structuur blijft zoals ontvangen; alleen `temp` (kopie van `temperature`) wordt toegevoegd, omdat Brewfather alleen dat veld als temperatuur herkent. Na een succesvolle verzending (HTTP 2xx) wordt een regel toegevoegd aan `logs/brewfather_sent.csv`:

```csv
sent_at,timestamp,deviceId,name,http_status
2026-12-21T15:15:00Z,2026-12-21T15:03:23.459Z,78-e3-6d-3c-a3-f4_HASH0E3AFD3A,"Yellow Pill",200
```

Mislukt de verzending, dan wordt niets opgeslagen en probeert de volgende run het opnieuw.

### Instellen

1. Zet in Brewfather **Settings → Power-ups → Custom Stream** aan en kopieer de URL.
2. Vul `brewfather_stream_url` in `config.php` in (of environment variable `BREWFATHER_STREAM_URL`).
3. Optioneel: vul `cron_token` in (of `CRON_TOKEN`) als de cron-job het script via HTTP aanroept.
4. Vereist de PHP-extensie `curl`.

### Cron-job

Brewfather negeert metingen die vaker dan eens per 15 minuten per apparaatnaam binnenkomen. Draai de cron-job daarom niet vaker dan elke 15 minuten:

```cron
*/15 * * * * php /pad/naar/brewfather.php
```

of via HTTP:

```cron
*/15 * * * * curl -s "https://<jouw-domein>/brewfather.php?token=<cron_token>"
```

Antwoorden (JSON; via CLI is de exitcode `1` bij een fout):

| Status | Betekenis |
|---|---|
| `200` | `sent`, `already sent` of `no data` |
| `401` | Ongeldige `token` |
| `409` | Er draait al een andere run |
| `500` | Configuratie ontbreekt of logbestand niet lees-/schrijfbaar |
| `502` | Brewfather weigerde de meting |

## Lokaal testen

```powershell
$env:RAPT_SIGNING_SECRET = 'testsecret'
php -S 127.0.0.1:8099
```

In een tweede terminal (PowerShell):

```powershell
$body = '{"event":"telemetry","deviceId":"78-e3-6d-3c-a3-f4_HASH0E3AFD3A","deviceType":"PillHydrometer","name":"Yellow Pill","timestamp":"2026-12-13T13:03:23.459Z","data":{"temperature":16.25,"gravity":1.4716,"gravity_velocity":-2.401,"battery":48.816,"rssi":-65}}'
[IO.File]::WriteAllText("$PWD\body.json", $body)
$hmac = New-Object System.Security.Cryptography.HMACSHA256 (,[Text.Encoding]::UTF8.GetBytes('testsecret'))
$sig = -join ($hmac.ComputeHash([Text.Encoding]::UTF8.GetBytes($body)) | ForEach-Object { $_.ToString('x2') })
curl.exe -X POST -H "Content-Type: application/json" -H "X-RAPT-Signature: sha256=$sig" --data-binary "@body.json" http://127.0.0.1:8099/webhook.php
```

Verwacht antwoord: `{"status":"ok"}` en een nieuwe regel in `logs/telemetry.log`.
