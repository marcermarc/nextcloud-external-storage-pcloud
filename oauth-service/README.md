# Gemeinsames pCloud-OAuth für Nextcloud 35 · Version 0.6.0

Eine pCloud-Anwendung und ein Cloudflare Worker genügen für mehrere Nextcloud-Instanzen. Jede Instanz braucht nur die Worker-URL. Die Nextcloud muss den Worker und pCloud ausgehend erreichen können. Auch ein internes System hinter einem VPN kann sich koppeln, wenn dein Browser beide Seiten erreicht.

### Wer den Worker verwenden kann

Jede Instanz kann eine Kopplung anfordern. Wer deine Worker-URL kennt, kann das Kontingent nutzen. Die Kopplung schützt die Übergabe an die anfragende Sitzung. Sie schränkt den Dienst nicht auf deine eigenen Instanzen ein. Verwende nur vertrauenswürdige Nextcloud-Instanzen und Worker. Wer den Worker kontrolliert, kann neue Zugriffstoken während des Austauschs einsehen.

## Wechsel von 0.5.0

Aktualisiere App und Worker zusammen. Behalte den Namen des Workers, die beiden pCloud-Secrets, die Bindung `FLOWS` und die bei pCloud registrierte Worker-Redirect-URI bei. Bestehende Mounts bleiben erhalten. Beginne laufende 0.5.0-Anmeldungen neu. Sobald der aktualisierte Worker unter `/health` die Version 0.6.0 meldet und eine Kopplung erfolgreich war, kannst du das ungenutzte Secret `ALLOWED_CALLBACKS` unter **Settings → Variables and Secrets** löschen und die Änderung mit **Deploy** übernehmen. Ein Rückwechsel auf 0.5.0 benötigt wieder die alte Liste.

## 1. Nextcloud vorbereiten

Installiere die App 0.6.0 auf jeder Instanz im Verzeichnis `custom_apps/externalstoragepcloud`. Aktiviere `files_external` und `externalstoragepcloud`. Bei einem Upgrade sichere die bestehende Installation, ersetze den App-Ordner vollständig und führe den regulären Nextcloud-Upgrade-Prozess aus.

| Wo | Welche URL | Beispiel |
|---|---|---|
| pCloud Developer | Worker-URL mit /callback | `https://pcloud-oauth.team.workers.dev/callback` |
| Nextcloud-Einstellungen | Worker-URL ohne Pfad | `https://pcloud-oauth.team.workers.dev` |

## 2. Worker direkt mit GitHub verbinden

Cloudflare baut den Worker aus dem Verzeichnis `oauth-service` dieses Repositories und veröffentlicht ihn auf deiner Worker-Domain. Für diesen Weg genügen GitHub und das [Cloudflare-Dashboard](https://dash.cloudflare.com/). Auf dem Nextcloud-Server brauchst du weder Node.js noch Wrangler. Die Nextcloud-App installierst du separat.

### Repository vorbereiten

1. Verwende ein GitHub-Repository, für das du die Cloudflare-GitHub-App autorisieren darfst. Falls du einen Fork verwendest, wähle später diesen Fork aus. Prüfe, dass `main` bereits [wrangler.json](wrangler.json), [package.json](package.json), [package-lock.json](package-lock.json), `src/` und `test/` im Verzeichnis `oauth-service` enthält.
2. Prüfe den Namen in `wrangler.json`. Standard ist `pcloud-oauth`. Bei einem bestehenden Worker muss der Name exakt übereinstimmen. Ändere ihn bei Bedarf vor dem Push im Repository. So behält dein bisheriger Worker seine Adresse.
3. Schütze den Produktionsbranch vor ungeprüften Änderungen. Wer Code auf diesem Branch veröffentlichen kann, beeinflusst die Verarbeitung neuer pCloud-Zugangsdaten. Beschränke die GitHub-App bei der Autorisierung auf das benötigte Repository.

### Verbindung im Dashboard anlegen

- **Neuer Worker** – Öffne **Workers & Pages → Create application → GitHub**. Autorisiere GitHub und wähle das Repository. Wähle die Bereitstellung als Worker. Trage die folgenden Werte vor **Save and Deploy** ein.
- **Bestehender Worker** – Öffne **Workers & Pages → dein Worker → Settings → Builds → Connect**. Verbinde das Repository und übernimm dieselben Einstellungen. Wenn noch kein Build startet, löst der nächste passende Push auf `main` die Bereitstellung aus.

Die [Git-Anbindung](https://developers.cloudflare.com/workers/ci-cd/builds/) und die [Build-Einstellungen](https://developers.cloudflare.com/workers/ci-cd/builds/configuration/) speichert Cloudflare. Die Worker-Konfiguration einschließlich der Bindungen liegt in `wrangler.json`.

| Feld in Cloudflare | Wert für dieses Repository |
|---|---|
| Worker name | `pcloud-oauth` oder der angepasste Name aus `wrangler.json` |
| Production branch | `main` |
| Root directory | `/oauth-service/` |
| Build command | `npm test` |
| Deploy command | `npm run deploy` |
| API token | Von Cloudflare generieren lassen oder den vorhandenen Build-Token weiterverwenden |
| Build variables and secrets | Leer lassen |
| Enable Preview Builds | Deaktivieren |

Das [Stammverzeichnis](https://developers.cloudflare.com/workers/ci-cd/builds/advanced-setups/) enthält die npm-Dateien und die Wrangler-Konfiguration. Falls du nur den entpackten Worker in ein eigenes Repository übernimmst, wähle das Verzeichnis, in dem `wrangler.json` liegt. Die Datei `.node-version` legt Node.js 24 für das [Build-Image](https://developers.cloudflare.com/workers/ci-cd/builds/build-image/) fest. Der Build benötigt die Entwicklungsabhängigkeiten einschließlich Miniflare und Wrangler. Die Tests verwenden simulierte Antworten und laufen vor der Veröffentlichung.

Prüfe nach dem Verbinden unter **Settings → Build** die folgenden Einstellungen.

- Unter **Branch control** lässt du [Preview-Builds](https://developers.cloudflare.com/workers/ci-cd/builds/build-branches/) für andere Branches deaktiviert. Die Einstellung `preview_urls` in der Wrangler-Datei steuert diese Builds nicht.
- Unter **Build watch paths** ersetze den allgemeinen Include-Pfad `*` durch `oauth-service/*`. Exclude bleibt leer. Die [Pfadfilter](https://developers.cloudflare.com/workers/ci-cd/builds/build-watch-paths/) gelten relativ zum Repository. Reine Änderungen an der PHP-App lösen damit normalerweise kein Worker-Deployment aus.
- Unter **Deployments → View build history** prüfst du Commit, Tests und Deployment. Kopiere die aktive HTTPS-Adresse. GitHub Actions prüft App und Worker unabhängig davon. Cloudflare wartet bei einem Push auf `main` nicht auf die GitHub-Tests. Nutze bei Bedarf erforderliche Statusprüfungen vor dem Merge.

Wrangler richtet das SQLite-Durable-Object `FLOWS` und die Rate-Limits `LIMITER` und `POLL_LIMITER` ein. Du brauchst keine zusätzliche D1-Datenbank und keinen KV-Namespace. Falls die Namespace-IDs 5010 oder 6010 schon zu einem anderen Dienst im Konto gehören, wähle vor dem Deployment freie numerische IDs in `wrangler.json`.

## 3. Laufzeit-Secrets in Cloudflare hinterlegen

Öffne nach dem ersten Deployment **Workers & Pages → dein Worker → Settings → Variables and Secrets → Add**. Wähle den Typ **Secret**. Trage die beiden Werte deiner pCloud-Anwendung jeweils getrennt ein und bestätige mit **Deploy**. Bei einer Aktualisierung kannst du vorhandene Werte behalten. [Cloudflare-Anleitung für Secrets](https://developers.cloudflare.com/workers/configuration/secrets/)

| Name | Wert |
|---|---|
| `PCLOUD_CLIENT_ID` | Client-ID der pCloud-Anwendung |
| `PCLOUD_CLIENT_SECRET` | Zugehöriges Client-Secret |

Beide Werte gehören ausschließlich in die Laufzeit-Secrets des Workers. **Build variables and secrets** gelten nur während des Builds. GitHub-Secrets, eine Callback-Liste und ein eigener Cloudflare-Deploy-Workflow in GitHub sind für diese Verbindung überflüssig. Speichere keine Zugangsdaten im Repository oder in Build-Logs.

Prüfe anschließend den Worker mit deiner eigenen URL.

```powershell
Invoke-RestMethod 'https://pcloud-oauth.team.workers.dev/health'
```

Du kannst dieselbe Adresse auch im Browser aufrufen. Solange eines der beiden Secrets fehlt, liefert der Worker HTTP 503. Erwartet werden `status = ready` und `version = 0.6.0`. Das bestätigt die lokale Konfiguration des Workers. Ob pCloud Client-ID, Secret und Redirect-URI akzeptiert, zeigt erst die Anmeldung.

## 4. pCloud und Nextcloud verbinden

1. Öffne [pCloud My Apps](https://docs.pcloud.com/my_apps/) und wähle dieselbe Anwendung wie in Schritt 3.
2. Hinterlege als Redirect-URI die Worker-Adresse mit genau `/callback`. Bestehende direkte Redirect-URIs kannst du für die bisherige Anmeldung erhalten.
3. Trage auf jeder Nextcloud unter **Administration → Externer Speicher → pCloud-Verbindungen → OAuth-Worker-URL** die Worker-Adresse ohne Pfad ein. Klicke **Worker-URL speichern**.
4. Klicke **pCloud-Konto verbinden** und kopiere den achtstelligen Code. Klicke im selben Browser **Kopplung in neuem Tab öffnen**. Vergleiche die dort angezeigte Adresse mit deiner Nextcloud. Gib ausschließlich den selbst angeforderten Code ein. Lehne Anfragen mit zugeschickten Codes ab.
5. Prüfe vor der Freigabe, ob du bei pCloud mit dem gewünschten Konto angemeldet bist. Bestätige die Kopplung und erteile bei pCloud die Freigabe. Kehre zum Nextcloud-Tab zurück. Die Anmeldung einschließlich Abholung muss innerhalb von fünf Minuten abgeschlossen sein.
6. Wähle das geprüfte Konto in der Liste der externen Speicher, gib die Ordner-ID und die berechtigten Benutzer oder Gruppen an und prüfe den Mount. Teste zuerst einen separaten Ordner. Der Wert 0 wählt das gesamte Konto.

## Betrieb und Fehlerbehebung

- **Neue Instanz** – Speichere dort dieselbe Worker-URL und starte eine Kopplung. Cloudflare und pCloud bleiben unverändert.
- **Verbindung entfernen** – Trenne die lokale Verbindung und widerrufe bei Bedarf die Freigabe bei pCloud. Einzelne Instanzen lassen sich in diesem Modus nicht zentral sperren.
- **Direktes OAuth** – Leere die Worker-URL und speichere. Vorhandene lokale Client-Zugangsdaten bleiben erhalten. Bestehende Mounts verwenden ihre gespeicherten Token unabhängig vom Worker.
- **HTTP 503 bei /health** – Kontrolliere beide Secrets. Bei einem Versionsfehler prüfe, ob die konfigurierte URL tatsächlich auf den aktualisierten Worker zeigt.
- **HTTP 403 oder ungültiger Vorgang** – Starte neu und verwende den Link in Nextcloud. Er sendet die Herkunft der Nextcloud über den `Referer`-Header, einschließlich Protokoll und ggf. Port. Der Worker lehnt fehlende oder abweichende Angaben ab. Prüfe bei einem Reverse Proxy die von Nextcloud erzeugte Adresse. Cookies sowie die Übermittlung der Herkunft für diesen Link müssen zugelassen sein. Das Kopieren der URL in einen neuen Browser funktioniert nicht.
- **HTTP 429** – Warte mindestens eine Minute. Je IP und Cloudflare-Standort gelten pro Minute ungefähr 120 Anfragen für `/poll` und 30 pro anderem Kopplungsendpunkt.
- **Keine Aktualisierung** – Kehre in den Nextcloud-Tab zurück und prüfe, ob JavaScript aktiviert ist. Bei Ablauf starte erneut.
- **Fehler beim Tokenaustausch** – Prüfe die pCloud-Zugangsdaten und die registrierte Worker-Redirect-URI. Veröffentliche keine vollständigen Callback-URLs, Codes oder Tokens aus Protokollen.

## Datenfluss und Grenzen

1. Nextcloud erzeugt einen zufälligen Prüfwert mit 256 Bit. Nur sein SHA-256-Hash und die Herkunft der Instanz gehen beim Start an den Worker. Verwende HTTPS für Nextcloud. Der Worker ruft keine übermittelte Instanzadresse auf.
2. Der Worker erstellt einen zufälligen Vorgang und einen Kopplungscode. Der Browser erhält den Code von Nextcloud. Die Kopplungsseite prüft die Herkunft und setzt ein kurzlebiges, sicheres Browser-Cookie. Nach fünf falschen Eingaben ist der Vorgang gesperrt. Die angezeigte Herkunft und der Browser-Header sind kein Nachweis der Vertrauenswürdigkeit einer Instanz. Beachte die [Hinweise zu Phishing bei der Gerätekopplung](https://www.rfc-editor.org/rfc/rfc8628.html#section-5.4).
3. Nach der ausdrücklichen Bestätigung leitet der Worker zur [pCloud-Autorisierung](https://docs.pcloud.com/methods/oauth_2.0/authorize.html) weiter. Nur der Worker empfängt den OAuth-Callback. Er prüft Cookie und OAuth-State und hinterlegt den Autorisierungscode mit AES-GCM verschlüsselt im SQLite-Durable-Object. Der Schlüssel wird per HKDF aus dem Client-Secret und der Vorgangs-ID abgeleitet. Die Gültigkeit endet fünf Minuten nach dem Start. Ein Alarm entfernt zurückgelassene Einträge.
4. Der sichtbare Nextcloud-Tab fragt alle fünf Sekunden und bei der Rückkehr den Status beim eigenen Server ab. Nur dieser sendet den Prüfwert per HTTPS an den Worker. Der Worker verbraucht eine bestätigte Kopplung einmalig vor dem Austausch bei pCloud. Er gibt das Zugriffstoken an den Server zurück und speichert es nicht. Bei einer Unterbrechung während der Abholung muss die Kopplung neu gestartet werden.
5. Nextcloud prüft die Kontodaten bei pCloud und speichert die Verbindung. Dateiübertragungen und Kontoprüfungen laufen direkt zwischen Nextcloud und pCloud.

Die Free-Kontingente für [Workers](https://developers.cloudflare.com/workers/platform/limits/) und [SQLite-Durable-Objects](https://developers.cloudflare.com/durable-objects/platform/pricing/) gelten getrennt. Auch Statusabfragen und abgebrochene Kopplungen kosten Anfragen. Bei Überschreitung können Neuanmeldungen fehlschlagen. Für produktiven Betrieb empfiehlt Cloudflare eine [eigene Domain](https://developers.cloudflare.com/workers/configuration/routing/workers-dev/).

## Updates und Wiederherstellung

Nach einem passenden Push auf `main` vergleiche unter **Deployments** den aktiven Commit mit GitHub und prüfe erneut `/health`. Bei Fehlern öffne die Build-Logs und prüfe zuerst Stammverzeichnis, Worker-Namen und die Installation der npm-Abhängigkeiten. Ein fehlgeschlagener Test verhindert den anschließenden Deploy-Befehl. Um eine fehlerhafte Änderung zurückzunehmen, stelle den letzten funktionierenden Stand mit einem Revert im Repository wieder her. Berücksichtige beim Wechsel zwischen 0.5.0 und 0.6.0 auch die App-Version und die jeweiligen Secrets.

## Alternative für ein manuelles Deployment mit Wrangler

Ohne GitHub-Verbindung kannst du den Worker mit Node.js 24 lokal veröffentlichen. Öffne PowerShell im entpackten Verzeichnis `oauth-service`. Prüfe vor dem Deployment das Cloudflare-Konto und den Worker-Namen.

```powershell
npm ci
npm test
npm run check
npx wrangler login
npm run deploy
```

Hinterlege die Secrets wie in Schritt 3 oder nutze die folgenden Befehle. Gib die Werte erst an der jeweiligen Eingabeaufforderung ein.

```powershell
npx wrangler secret put PCLOUD_CLIENT_ID
npx wrangler secret put PCLOUD_CLIENT_SECRET
```

Prüfe anschließend `/health` und führe Schritt 4 aus. Bei einer aktiven Git-Verbindung kann der nächste automatische Build eine manuell veröffentlichte Codeänderung überschreiben.
