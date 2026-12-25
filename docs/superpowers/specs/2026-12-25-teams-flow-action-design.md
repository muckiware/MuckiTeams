# Konzept: MuckiTeams – Teams-Alarm als Workflow-Aktion

Design-Dokument, 25.12.2026. Neues Plugin `MuckiTeamsPlugin` (Anzeigename „Mucki Teams“).
Status: freigegeben am 25.12.2026.

Markierung: **[N]** = vom Nutzer entschieden oder gesagt, **[V]** = eigener Vorschlag, bitte prüfen.

## Absicht

Mails gehen im Postfach unter. Teams soll kurz alarmieren **[N]**. Das Plugin ersetzt den Mailversand nicht, sondern
ist für manche Workflows eine Alternative **[N]**. Grundlage der Nachricht sind die vorhandenen E-Mail-Templates **[N]**.

## Ziele

- Neue Aktion „Teams-Nachricht senden“ im Flow Builder, mit Auswahl von Kanal und E-Mail-Template **[N]**.
- Zentrale Kanalliste im Admin mit Name, Webhook-URL und Test-Button **[N]**.
- Kurze Nachricht, Umfang pro Workflow wählbar: „Nur Betreff“ oder „Betreff und Textanfang“ **[N]**.
- Ein Teams-Ausfall stört weder den Workflow noch den auslösenden Vorgang, z. B. ein Backup **[V]**.

## Nicht-Ziele

- Keine Änderung an „E-Mail senden“. Beide Aktionen dürfen im selben Workflow stehen.
- Keine Anhänge, Buttons, Erwähnungen (@) oder Antworten aus Teams.
- Kein eigener Template-Typ und kein eigener Editor. Wer einen kürzeren Text will, legt ein weiteres E-Mail-Template an.
- Keine mitgelieferten Workflows, kein Versandprotokoll im Admin, kein Bot und keine Microsoft-Graph-Anbindung.

## Anti-Ziele

- Geheime Links (Passwort-Reset, Anmeldebestätigungen) dürfen nie in einem Kanal landen.
- Die Webhook-URL darf nie in Logs, API-Antworten, Workflow-Konfigurationen oder Queue-Nachrichten stehen.

## Ansätze

1. **A: Eigene Aktion mit zentraler Kanalliste (gewählt [N])**: URL an einer Stelle gepflegt und geschützt. Kostet eine
   Tabelle und eine Admin-Seite.
2. **B: Eigene Aktion, URL direkt im Workflow**: kleiner, aber URL mehrfach gepflegt und für alle mit Workflow-Zugriff
   lesbar.
3. **C: E-Mail-Adresse des Teams-Kanals**: ohne Plugin, zeigt aber die ganze Mail statt eines kurzen Alarms.

## Rahmenbedingungen

- Plattform: Shopware 6.6 und 6.7 gleichermaßen **[N]**, ein Code-Stand ohne getrennte Branches. Constraint wie
  MuckiFacility: `shopware/core ~6.6.10.14 || ~6.7.6`, PHP 8.3–8.5 **[V]**.
- Läuft in normalen Shopware-Shops und auf Muckidrive. Dort ist das Checkout-Bundle nicht geladen, das Plugin darf es
  nicht voraussetzen. Keine Abhängigkeit zu `muckiware/core`.
- Teams: Die alten Connectors sind seit Mai 2026 abgeschaltet. Verwendet wird ein Workflows-Webhook je Kanal
  ([Microsoft](https://learn.microsoft.com/en-us/microsoftteams/platform/webhooks-and-connectors/how-to/add-incoming-webhook)).
- Maximal 28 KB je Nachricht, HTML wird nicht dargestellt, einfaches Markdown schon.
- Mehr als 4 Anfragen pro Sekunde werden gedrosselt.
- Der Teams-Workflow gehört einer Person. Verlässt sie die Firma ohne Mitbesitzer, kann er verwaisen. Gehört ins README.
- Der Hintergrundversand braucht einen laufenden Queue-Worker. Gehört ins README.

## Design

### Bezeichner [V]

| | |
|---|---|
| Plugin-Klasse / Namespace | `MuckiTeamsPlugin\MuckiTeamsPlugin` |
| Verzeichnis | `custom/static-plugins/MuckiTeamsPlugin` |
| Composer-Paket | `muckiware/teams-plugin`, Start `v0.1.0`, MIT |
| Entity / Tabelle | `muwa_teams_channel` |
| Aktion | `action.teams.send` |
| Admin-Modal | `sw-flow-teams-send-modal` (Name ergibt sich aus der Aktion) |

### Shopware 6.6 und 6.7

Es gelten die Regeln aus der CLAUDE.md von MuckiFacilityPlugin (Abschnitt „Shopware 6.6 und 6.7 parallel“). Geprüft
gegen den Core `v6.6.10.14` und die hier installierte `v6.7.17.1`:

| Bereich | 6.6 | 6.7 | Folge |
|---|---|---|---|
| Erweiterungspunkte `flowBuilderService` | vorhanden | gleich | ein Code-Stand |
| Trigger-Merkmale über `BusinessEventCollectorEvent` | vorhanden | gleich | ein Code-Stand |
| Store des Flow Builders im Admin | Vuex | Pinia | nicht direkt darauf zugreifen |
| Admin-Komponenten | `sw-*` | `sw-*` leiten auf `mt-*` um | `sw-*` nutzen, Ausnahme `sw-select-field` beachten |
| `#[SensitiveMail]` und Flow-Wert `sensitive` | fehlen in v6.6.10.14 | vorhanden | Sperrliste ist in 6.6 der einzige Schutz |
| `MailTemplateRenderContextEvent` | fehlt in v6.6.10.14 | vorhanden | nur auslösen, wenn die Klasse existiert |

### Kanäle

Entity mit `id`, `name` (Pflicht, eindeutig), `webhookUrl` (Pflicht, verschlüsselt), Zeitstempeln.

- Admin-Seite unter Einstellungen → Erweiterungen: Liste, Anlegen, Bearbeiten, Löschen, „Testnachricht senden“.
- **URL nur schreibbar:** Nach dem Speichern zeigt der Admin nur „hinterlegt“. Beim Bearbeiten bleibt ein leeres Feld ohne
  Wirkung, ein neuer Wert ersetzt den alten. Das Feld ist über die Admin-API weder lesbar noch direkt schreibbar. Es
  wird über eigene API-Routen des Plugins gesetzt.
- **Verschlüsselung:** sodium secretbox nach dem Muster von `SecretCipher` im MuckiFacilityPlugin, eigener Code. Schlüssel
  aus `APP_SECRET` abgeleitet, damit keine weitere Umgebungsvariable nötig ist **[V]**. Das weicht bewusst von
  `SecretCipher` ab: Eine verlorene Webhook-URL lässt sich neu eintragen, ein verlorenes Backup-Passwort nicht. Ändert sich `APP_SECRET`, muss die URL neu
  eingetragen werden. Der Admin zeigt dann „URL neu eintragen“.
- **Prüfung der URL:** nur `https`, keine Zugangsdaten in der URL, keine privaten oder lokalen Adressen, keine
  Weiterleitungen. Keine feste Liste von Microsoft-Hosts, weil Microsoft sie nicht verbindlich dokumentiert.
- **Test:** sendet sofort und zeigt das Ergebnis. Geht nur für gespeicherte Kanäle.
- **Löschen:** wird abgelehnt, solange ein Workflow den Kanal nutzt. Die Meldung nennt die Workflows, auch inaktive.
- **Rechte:** eigene ACL-Rollen Ansehen, Bearbeiten, Anlegen, Löschen. Test braucht „Bearbeiten“. Die Rollen „Flow Builder
  ansehen/bearbeiten“ bekommen Leserecht auf die Kanäle, damit die Auswahl funktioniert.

### Workflow-Aktion

- Konfiguration in `flow_sequence.config`: `teamsChannelId`, `mailTemplateId` (beide Pflicht) und `messageContent` mit
  `subject` (Voreinstellung) oder `subject_and_text`. Fehlende oder unbekannte Werte gelten als `subject`.
- Modal mit drei Auswahlfeldern: Kanal, Template, Umfang. Die Template-Auswahl entspricht der von „E-Mail senden“, ohne „Neues Template anlegen“.
- Die Aktionskarte im Workflow zeigt Kanal, Template und Umfang. Registrierung über den `flowBuilderService` (Namen, Icon,
  Label, Gruppe „Allgemein“, Beschreibung). Der Flow Builder lädt Template-Namen nur für „E-Mail senden“, das Plugin
  muss Kanal- und Template-Namen also selbst laden. Dateien des Cores und von `muckiware/master` werden nicht geändert.
- Gibt es keinen Kanal, verweist das Modal auf die Kanalseite.

### Welche Trigger die Aktion anbieten

Alle Trigger, die auch „E-Mail senden“ anbieten, außer den sensiblen.

- Die Aktion verlangt ein eigenes Merkmal `TeamsAware`. Ein Subscriber auf `BusinessEventCollectorEvent` ergänzt
  `teamsAware` bei jedem Trigger mit `MailAware`, der nicht sensibel ist. `MailAware` selbst darf nicht in den
  Anforderungen stehen, weil der Admin nur eine der Anforderungen erfüllt sehen will.
- Sensibel ist ein Event, wenn seine Klasse oder eine Elternklasse `#[SensitiveMail]` trägt oder sein Name in einer festen
  Sperrliste steht: `user.recovery.request`, `customer.recovery.request`, `checkout.customer.double_opt_in_registration`,
  `checkout.customer.double_opt_in_guest_order`, `newsletter.register`. Die Liste schützt auch Core-Versionen ohne das
  Attribut und Events mit persönlichem Link, die es nicht tragen.
- Bestell-, Kunden- und Kontaktformular-Trigger bleiben erlaubt **[V]**. Mit „Betreff und Textanfang“ können dabei
  personenbezogene Daten oder ein Bestell-Link im Kanal stehen. Das Modal zeigt bei dieser Auswahl einen Hinweis, das
  README erklärt es.
- Zweite Sperre zur Laufzeit: Ist `sensitive` gesetzt oder der Name gesperrt, sendet die Aktion nicht und loggt eine
  Warnung ohne Inhalt. Das greift auch bei importierten oder per API angelegten Workflows.

### Nachricht erzeugen

Läuft direkt in der Aktion, damit die Event-Daten vollständig sind.

1. Template in der Sprache des Flow-Kontexts laden, wie „E-Mail senden“.
2. Betreff und, nur bei `subject_and_text`, `contentPlain` mit `StringTemplateRenderer` rendern, ohne HTML-Escaping. Daten: `eventName`, Flow-Daten,
   `salesChannel`/`salesChannelId` (oder `null`). `MailTemplateRenderContextEvent` wird ausgelöst, falls im Core vorhanden,
   damit Erweiterungen dieselben Variablen liefern. Kopf- und Fußzeilen der Mail werden nicht übernommen.
3. Titel auf 200, Text auf 500 Zeichen kürzen (Unicode-sicher, möglichst an der Wortgrenze). Gekürzter Text endet mit
   „[gekürzt]“ bzw. „[truncated]“ nach Sprache.
4. Mehr als eine Leerzeile in Folge zusammenfassen. Leerer Text ist erlaubt. Bei leerem Titel wird nicht gesendet und
   geloggt.

Darstellung: Adaptive Card 1.2, Titel fett, darunter der Text mit erhaltenen Zeilenumbrüchen. Titel und Text werden nach
dem Rendern und Kürzen vollständig als reiner Text maskiert, auch Markdown aus dem Template **[V]**. So kann ein
Repository-Name weder Formatierung noch Links einschleusen.

Mit dem vorhandenen Backup-Template, „Nur Betreff“:

```
Backup fehlgeschlagen: Kundenserver 1
```

„Betreff und Textanfang“ (Anrede und Einleitung gehören zum Template und werden nicht entfernt):

```
Backup fehlgeschlagen: Kundenserver 1

Hallo,

das Backup des Repositories „Kundenserver 1“ ist fehlgeschlagen.

Repository: Kundenserver 1
Status: fehlgeschlagen
…
[gekürzt]
```

### Zustellung

- Die Aktion legt eine asynchrone Nachricht in die Queue: Kanal-ID, Titel, Text, Eventname, Versuchszähler. Die URL wird
  erst beim Senden geladen. Eine geänderte URL gilt damit auch für wartende Nachrichten.
- Timeout 10 Sekunden. Jeder 2xx-Status gilt als angenommen. Enthält der Body den Hinweis
  `Microsoft Teams endpoint returned HTTP error 429`, gilt das als Drosselung.
- Netzwerkfehler, 408, 429, 5xx und Drosselung: neuer Versuch nach 1, 5, 15 und 60 Minuten, danach Fehler-Log. Das Plugin
  plant das selbst per verzögerter Nachricht, weil die Standard-Wiederholung nach etwa 7 Sekunden aufgibt.
- Andere 4xx, fehlender Kanal oder nicht entschlüsselbare URL: kein neuer Versuch, sofort Fehler-Log.
- Log-Inhalt: Kanalname, Eventname, Statuscode, Versuch. Keine URL, kein Nachrichtentext und keine rohe
  HTTP-Client-Meldung, weil sie die URL enthalten kann.
- Log-Weg **[N]**: `Psr\Log\LoggerInterface` mit dem Kontext `PluginDefaults::DEFAULT_LOGGER_CONFIG` (`['muwa', 'teams']`),
  wie in den anderen Mucki-Plugins. Alle Angaben stehen im Meldungstext, weil MuckiLogPlugin weitere Kontextfelder
  verwirft. Angenommene Nachrichten werden als `info` geloggt, geplante Wiederholungen als `warning`.
- Alle Fehler in der Aktion werden gefangen und geloggt. Folgende Aktionen im Workflow laufen weiter.

Bekannte Grenzen: Teams bestätigt nur die Annahme. Scheitert der Teams-Workflow danach, ist das nur in Power Automate
sichtbar. Nach einem Timeout kann eine Nachricht selten doppelt erscheinen.

### Deinstallation

- Mit `keepUserData`: nichts löschen.
- Ohne: Tabelle, Aktionen `action.teams.send` in Workflows und eigene ACL-Einträge entfernen, danach den Flow-Index
  erneuern. Workflows selbst bleiben bestehen, auch wenn sie leer sind.
- Bei deaktiviertem Plugin überspringt der Flow Builder die unbekannte Aktion.

## Tests

- Unit: beide Umfänge samt Voreinstellung, Kürzen, Maskieren, Kartenaufbau, URL-Prüfung, Verschlüsselung, sensible Trigger (beide Sperren), Statuscode →
  Wiederholen/Abbrechen, Zeitplan der Versuche, keine URL in Logs.
- Integration: Aktion mit einem MuckiFacility-ähnlichen Test-Event bis zur Queue; URL über die Admin-API nicht lesbar;
  Löschsperre; Deinstallation mit und ohne `keepUserData`.
- Admin (Jest): Pflichtfelder im Modal, Beschreibung der Aktionskarte.
- PHP-Tests laufen in der CI gegen 6.6 und 6.7, Matrix wie bei MuckiFacility.
- Admin manuell in 6.6 (normaler Shop), 6.7 (normaler Shop) und auf Muckidrive: Kanal anlegen, testen, Aktion anlegen,
  speichern, erneut öffnen, auslösen. Dafür wird ein 6.6-Shop gebraucht.
- Manuell vor Release: echter Teams-Kanal, Desktop und Handy, Umlaute, lange Texte, Zeilenumbrüche. Den Webhook stellt der
  Nutzer bereit.

## Lieferumfang

Plugin mit Admin-Texten in de-DE und en-GB, README mit Anleitung zum Anlegen des Webhooks, CHANGELOG, CLAUDE.md, phpstan-
und phpunit-Konfiguration nach dem Muster von MuckiFacilityPlugin. Code und Kommentare auf Englisch. Keine Git-Aktionen
durch Claude, Repository und Commits steuert der Nutzer.

## Dem Builder überlassen

- Klassenschnitt, Routen, genaue Admin-Texte, Icon.
- Aufbau der Textblöcke in der Karte, solange Zeilenumbrüche in Teams sichtbar bleiben.
- Technik zum Verbergen des URL-Felds, solange der API-Test besteht.
