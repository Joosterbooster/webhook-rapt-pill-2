# RAPT Pill webhook

PHP-endpoint dat telemetrie van een RAPT Pill Hydrometer (via een RAPT *Data Stream*, voorheen webhook) ontvangt, de `X-RAPT-Signature` controleert en elke meting als JSON-regel logt in `logs/telemetry.log`.

## Bestanden

| Bestand | Doel |
|---|---|
| `webhook.php` | Het endpoint |
| `config.example.php` | Voorbeeldconfiguratie voor het signing secret |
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
5. Stel de Brewfather Custom Stream-URL in met de environment variable `BREWFATHER_STREAM_URL` of met `brewfather_stream_url` in `config.php`. Gebruik de volledige URL die Brewfather voor je Custom Stream geeft. Laat de instelling leeg om alleen lokaal te loggen.

Na het succesvol opslaan van zowel de JSON- als CSV-log wordt de meting naar Brewfather gestuurd. Het endpoint zet `temperature` om naar `temp` (°C) en `gravity` naar `gravity` (SG), en stuurt daarnaast naam, gravity velocity, batterij en RSSI mee. Een verzending vindt alleen plaats als zowel de meettijd als de daadwerkelijke verzendtijd minstens 15 minuten na de vorige succesvolle verzending liggen. Metingen binnen die grens worden wel opgeslagen maar niet doorgestuurd; een volgende meting kan weer worden doorgestuurd zodra de grens is verstreken.

Responses bevatten `brewfather: "sent"`, `"interval_not_elapsed"` of `"not_configured"`. Bij een mislukte Brewfather-aanroep antwoordt het endpoint met `502`; de meting is dan al lokaal opgeslagen. De webserver moet schrijfrechten hebben op `logs/`, waar ook de laatste succesvolle Brewfather-verzending wordt bijgehouden.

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
| `200` | Meting gelogd; `brewfather` geeft `sent`, `interval_not_elapsed` of `not_configured` aan |
| `400` | Ongeldige JSON, onbekend event of ontbrekend/ongeldig veld |
| `401` | Ontbrekende of ongeldige signature |
| `405` | Geen `POST`-verzoek |
| `500` | Signing secret niet ingesteld of log-/Brewfather-status niet schrijfbaar |
| `502` | Meting lokaal opgeslagen, maar Brewfather-forwarding mislukt |

## Logformaat

`logs/telemetry.log` bevat één JSON-object per regel. Elke meting wordt ook als CSV-regel opgeslagen in `logs/telemetry.csv`, met een header en dezelfde velden. Bij elke nieuwe meting worden CSV-regels ouder dan zeven dagen verwijderd; zonder nieuwe metingen vindt die opruiming niet plaats. De JSON-log blijft ongewijzigd.

Voorbeeldregel uit `logs/telemetry.log`:

```json
{"received_at":"2026-12-18T14:41:11Z","timestamp":"2026-12-13T13:03:23.459Z","deviceId":"78-e3-6d-3c-a3-f4_HASH0E3AFD3A","deviceType":"PillHydrometer","name":"Yellow Pill","temperature":16.25,"gravity":1.4716,"gravity_velocity":-2.401,"battery":48.816,"rssi":-65}
```

`received_at` is het moment van ontvangst (UTC); `timestamp` is de tijd die RAPT meestuurt.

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
