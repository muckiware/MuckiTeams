# MuckiTeams: Teams-Alarm als Workflow-Aktion – Umsetzungsplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Neue Flow-Builder-Aktion „Teams-Nachricht senden“, die auf Basis eines E-Mail-Templates einen kurzen Alarm in einen zentral gepflegten Teams-Kanal schickt.

**Architecture:** Die Flow-Aktion rendert Betreff und optional den Textanfang sofort und legt das Ergebnis in die Message Queue. Ein Handler lädt die verschlüsselte Webhook-URL, sendet eine Adaptive Card und plant Wiederholungen selbst. Kanäle sind eine eigene Entity, deren Felder nur über eigene API-Routen geschrieben werden.

**Tech Stack:** Shopware 6.6/6.7 (DAL, Flow Builder, Messenger), Symfony HttpClient, sodium, Administration (Vue 3, Twig-Templates), PHPUnit 11, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-25-teams-flow-action-design.md` (freigegeben)

## Global Constraints

- Alle Pfade relativ zu `custom/static-plugins/MuckiTeamsPlugin/`, wenn nicht anders angegeben. Vorlage für Muster: `../MuckiFacilityPlugin/` („MFP“).
- `shopware/core ~6.6.10.14 || ~6.7.6`, PHP `~8.3.0 || ~8.4.0 || ~8.5.0`. Ein Code-Stand, keine Branches je Version.
- Keine Abhängigkeit zu Checkout oder `muckiware/core`. Core- und `muckiware/master`-Dateien nie ändern.
- **Keine Git-Aktionen:** keine Commits, Branches, Pushes, kein `git init`. Der Nutzer steuert Git.
- Code, Kommentare, README, CHANGELOG auf Englisch. Dateikopf wie MFP mit `@package MuckiTeams`, `Copyright (c) 2026 by Muckiware`. `declare(strict_types=1)`, `final` und `readonly` wo möglich.
- Services in `src/Resources/config/services.xml`, kein Autowiring.
- **Logging [Nutzervorgabe]:** `use Psr\Log\LoggerInterface;`, im Konstruktor `protected LoggerInterface $logger`, in `services.xml` `<argument type="service" id="Psr\Log\LoggerInterface"/>`. Jeder Aufruf hat als Kontext genau `PluginDefaults::DEFAULT_LOGGER_CONFIG`:

  ```php
  $this->logger->error('Teams message failed: ' . $details, PluginDefaults::DEFAULT_LOGGER_CONFIG);
  ```

  - `use MuckiTeamsPlugin\Core\Defaults as PluginDefaults;`. Mit MuckiLogPlugin entsteht daraus `var/log/teams.muwa.log`, ohne es das normale Shopware-Log. Keine Abhängigkeit zu MuckiLogPlugin.
  - Alle Details stehen im Meldungstext. MuckiLogPlugin wertet nur Index 0 und 1 des Kontexts aus, weitere Felder gingen verloren.
  - Stufen: `info` = angenommen, `warning` = neuer Versuch geplant oder Trigger gesperrt, `error` = endgültig gescheitert.
  - Logger bekommen `SendTeamsMessageHandler`, `SendTeamsMessageAction` und `TeamsChannelController`. Die übrigen Klassen melden Fehler per Exception oder `DeliveryResult`, damit nichts doppelt geloggt wird.
- Webhook-URL nie in Logs, Exceptions, API-Antworten, Workflow-Config oder Queue-Nachrichten.
- Den Container-Service `http_client` **nicht** verwenden: Er loggt die vollständige URL. Der Client wird im Plugin ohne Logger erzeugt.
- Admin: nur `sw-*`-Komponenten, nie auf `swFlow`/`swFlowState` zugreifen, `$tc` statt `$t`, keine `help-text`-Prop in Modals, kein `sw-select-field` (stattdessen `sw-single-select`).
- Tests nur per `ddev exec` (PHP) bzw. `node --test` (Admin-Helfer).
  - Unit: `ddev exec "cd custom/static-plugins/MuckiTeamsPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml"`
  - Integration: `ddev exec "cd custom/static-plugins/MuckiTeamsPlugin && TEST_DATABASE_URL=mysql://root:root@db:3306/muckiteams_test /var/www/html/vendor/bin/phpunit -c phpunit.xml"`
  - **Achtung:** Der Test-Bootstrap löscht die angegebene Datenbank. Nie `db` eintragen.

Abweichung von der Spec: Statt Jest prüft `node --test` die Admin-Logik in reinen Helfer-Dateien, weil das Plugin sonst eine eigene Jest-Umgebung je Shopware-Version bräuchte.

## Review Focus

1. Das Template nutzt eine Variable, die der Trigger nicht liefert: Die Aktion loggt den Fehler, folgende Aktionen laufen weiter (Task 7).
2. Die Webhook-URL wird mit Leerzeichen oder Zeilenumbruch eingefügt: Sie wird bereinigt gespeichert (Task 2).
3. Ein Umlaut oder Emoji liegt genau an der Kürzungsgrenze: kein kaputtes Zeichen (Task 3).
4. Der Kanal ist beim Senden nicht mehr vorhanden, während die Nachricht wartet: Fehler-Log, keine Wiederholung (Task 5).
5. Ein im Workflow gewähltes Template wurde gelöscht: Die Aktion loggt es, das Modal verlangt eine neue Auswahl (Tasks 7 und 10).

## Dateien

| Datei unter `src/` | Aufgabe |
|---|---|
| `MuckiTeamsPlugin.php` | Plugin-Klasse, Rechte, Deinstallation |
| `Core/Defaults.php` | `DEFAULT_LOGGER_CONFIG` |
| `Core/Content/TeamsChannel/TeamsChannel{Definition,Entity,Collection}.php` | Entity |
| `Migration/Migration1798182000CreateTeamsChannel.php` | Tabelle |
| `Channel/WebhookUrlCipher.php`, `Channel/WebhookUrlValidator.php`, `Channel/ChannelStore.php` | Kanaldaten schützen, prüfen, speichern |
| `Channel/ChannelUsageFinder.php`, `Subscriber/ChannelDeleteGuardSubscriber.php` | Löschsperre |
| `Message/MessageText.php`, `Message/MessageTextBuilder.php`, `Message/AdaptiveCardBuilder.php` | Text und Karte |
| `Delivery/TeamsClient.php`, `Delivery/DeliveryResult.php`, `Delivery/DeliveryStatus.php`, `Delivery/TeamsHttpClientFactory.php` | HTTP-Versand |
| `MessageQueue/SendTeamsMessage.php`, `MessageQueue/SendTeamsMessageHandler.php` | Queue, Wiederholung |
| `Flow/TeamsAware.php`, `Flow/SensitiveEventGuard.php`, `Subscriber/TeamsAwareSubscriber.php` | Erlaubte Trigger |
| `Flow/TemplateRenderer.php`, `Flow/SendTeamsMessageAction.php` | Flow-Aktion |
| `Controller/TeamsChannelController.php` | API-Routen |
| `Exception/InvalidChannelException.php`, `Exception/WebhookUrlUnreadableException.php` | Fehler |
| `Resources/app/administration/src/…` | Admin (Tasks 9 und 10) |

---

### Task 1: Plugin-Gerüst und Kanal-Entity

**Files:**
- Create: `composer.json`, `.gitignore`, `phpstan.neon`, `phpunit.xml`, `phpunit.unit.xml`, `bin/static-analyze-autoloader.php`, `tests/TestBootstrap.php`, `tests/UnitTestBootstrap.php`, `LICENSE`
- Create: `src/MuckiTeamsPlugin.php`, `src/Core/Defaults.php`, die drei Entity-Klassen, die Migration, `src/Resources/config/{services,routes}.xml`
- Test: `tests/Unit/Core/TeamsChannelDefinitionTest.php`

**Interfaces:**
- Produces: `MuckiTeamsPlugin\Core\Defaults::DEFAULT_LOGGER_CONFIG = ['muwa', 'teams']`; `TeamsChannelDefinition::ENTITY_NAME = 'muwa_teams_channel'`; `TeamsChannelEntity::getName(): string`, `getWebhookUrl(): string` (verschlüsselter Wert); Repository-Service `muwa_teams_channel.repository`.

- [ ] **Step 1: Gerüst anlegen.** Dateien nach MFP. `composer.json`: Name `muckiware/teams-plugin`, Version `v0.1.0`, Lizenz MIT, Plugin-Klasse `MuckiTeamsPlugin\MuckiTeamsPlugin`, Label „Mucki Teams“ in de-DE und en-GB, PSR-4 `MuckiTeamsPlugin\\` → `src/`, dev `MuckiTeamsPlugin\\tests\\` → `tests/`, `ext-sodium`, `symfony/http-client` ohne eigene Version über `shopware/core`. `phpunit.unit.xml` nutzt `<directory>tests/Unit</directory>`, `phpunit.xml` nutzt `<directory>tests</directory>`.

- [ ] **Step 2: Fehlschlagenden Test schreiben.** Felder wie in MFP `S3ConnectionDefinitionTest` per Reflection lesen.

```php
public function testNameAndUrlAreOnlyWritableInSystemScope(): void
{
    foreach (['name', 'webhookUrl'] as $property) {
        $flag = $this->getField($property)->getFlag(WriteProtected::class);
        self::assertInstanceOf(WriteProtected::class, $flag);
        self::assertTrue($flag->isAllowed(Context::SYSTEM_SCOPE));
        self::assertFalse($flag->isAllowed(Context::CRUD_API_SCOPE));
        self::assertTrue($this->getField($property)->is(Required::class));
    }
}

public function testUrlIsNotReadableThroughTheApi(): void
{
    self::assertFalse($this->getField('webhookUrl')->is(ApiAware::class));
    self::assertTrue($this->getField('name')->is(ApiAware::class));
}
```

- [ ] **Step 3: Test ausführen.** Unit-Befehl. Expected: FAIL, Klasse `TeamsChannelDefinition` fehlt.

- [ ] **Step 4: Entity und Migration implementieren.** Tabelle `muwa_teams_channel`: `id BINARY(16)` PK, `name VARCHAR(255) NOT NULL` mit Unique-Key `uniq.muwa_teams_channel.name`, `webhook_url TEXT NOT NULL`, `created_at`, `updated_at`; `CREATE TABLE IF NOT EXISTS`. Feld `webhookUrl` ist ein `LongTextField` mit `removeFlag(ApiAware::class)`.

- [ ] **Step 5: Tests und phpstan ausführen.** Unit-Befehl: PASS. `ddev exec "cd custom/static-plugins/MuckiTeamsPlugin && /var/www/html/vendor/bin/phpstan analyse -n --no-progress"`: keine Fehler.

- [ ] **Step 6: Im Projekt installieren.** `ddev composer require "muckiware/teams-plugin:^0.1" --no-scripts`, dann `ddev exec bin/console plugin:refresh` und `ddev exec bin/console plugin:install --activate MuckiTeamsPlugin`. Expected: Plugin aktiv, Tabelle vorhanden. Das ändert `composer.json` und `composer.lock` im Root, im Abschlussbericht nennen.

### Task 2: Kanaldaten schützen, prüfen, speichern

**Files:**
- Create: `src/Channel/{WebhookUrlCipher,WebhookUrlValidator,ChannelStore}.php`, `src/Exception/{InvalidChannelException,WebhookUrlUnreadableException}.php`
- Test: `tests/Unit/Channel/{WebhookUrlCipherTest,WebhookUrlValidatorTest,ChannelStoreTest}.php`

**Interfaces:**
- Produces:
  - `WebhookUrlCipher::__construct(string $appSecret)`, `encrypt(string $url): string`, `decrypt(string $stored): string` (wirft `WebhookUrlUnreadableException`)
  - `WebhookUrlValidator::normalize(string $url): string` (wirft `InvalidChannelException`)
  - `ChannelStore::save(?string $id, string $name, ?string $webhookUrl, Context $context): string`
  - `ChannelStore::get(string $id, Context $context): ?TeamsChannelEntity`
  - `ChannelStore::getWebhookUrl(TeamsChannelEntity $channel): string` (wirft `WebhookUrlUnreadableException`)
  - `ChannelStore::getStatuses(Context $context): array<string, 'ok'|'unreadable'>`
  - `InvalidChannelException::__construct(string $errorCode)` mit `public readonly string $errorCode`; Codes: `NAME_REQUIRED`, `NAME_TAKEN`, `URL_REQUIRED`, `URL_INVALID`, `CHANNEL_NOT_FOUND`

- [ ] **Step 1: Fehlschlagende Tests schreiben.**

```php
// WebhookUrlCipherTest
public function testRoundTripAndPrefix(): void
{
    $cipher = new WebhookUrlCipher('secret-a');
    $stored = $cipher->encrypt('https://example.com/hook?sig=abc');
    self::assertStringStartsWith('v1:', $stored);
    self::assertStringNotContainsString('sig=abc', $stored);
    self::assertSame('https://example.com/hook?sig=abc', $cipher->decrypt($stored));
}

public function testChangedSecretIsReportedWithoutLeakingTheValue(): void
{
    $stored = (new WebhookUrlCipher('secret-a'))->encrypt('https://example.com/hook');
    $this->expectException(WebhookUrlUnreadableException::class);
    (new WebhookUrlCipher('secret-b'))->decrypt($stored);
}

// WebhookUrlValidatorTest
public function testTrimsPastedUrl(): void
{
    self::assertSame('https://example.com/hook?sig=a%2Fb', (new WebhookUrlValidator())->normalize("  https://example.com/hook?sig=a%2Fb\n"));
}

#[DataProvider('invalidUrls')]
public function testRejects(string $url): void
{
    $this->expectExceptionObject(new InvalidChannelException('URL_INVALID'));
    (new WebhookUrlValidator())->normalize($url);
}

public static function invalidUrls(): array
{
    return [
        ['http://example.com/hook'], ['https://user:pw@example.com/hook'], ['https://localhost/hook'],
        ['https://foo.local/hook'], ['https://foo.internal/hook'], ['https://127.0.0.1/hook'],
        ['https://10.0.0.5/hook'], ['https://[::1]/hook'], ['https://169.254.169.254/x'], ['not a url'],
    ];
}
```

`ChannelStoreTest` mit gemocktem `EntityRepository`; je Fall ein Test:
  - neuer Kanal ohne URL → `URL_REQUIRED`
  - Name aus Leerzeichen → `NAME_REQUIRED`
  - vorhandener Kanal mit `webhookUrl` `null` oder `''` → das Payload enthält keinen Schlüssel `webhookUrl`
  - Name von anderem Kanal belegt → `NAME_TAKEN`; eigener Name bleibt erlaubt
  - unbekannte ID → `CHANNEL_NOT_FOUND`
  - geschrieben wird in `Context::SYSTEM_SCOPE`, gespeicherter Wert beginnt mit `v1:`

- [ ] **Step 2: Tests ausführen.** Expected: FAIL, Klassen fehlen.

- [ ] **Step 3: Implementieren.** Cipher nach MFP `Services/Crypto/SecretCipher.php`, Schlüssel per `sodium_crypto_generichash('MuckiTeamsPlugin:webhook-url:v1' . $appSecret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)`, Service-Argument `%env(APP_SECRET)%`. Exception-Texte enthalten nie URL oder Chiffrat. Private IP-Literale per `filter_var` mit `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` erkennen.

- [ ] **Step 4: Tests ausführen.** Expected: PASS.

### Task 3: Nachrichtentext und Karte

**Files:**
- Create: `src/Message/{MessageText,MessageTextBuilder,AdaptiveCardBuilder}.php`
- Test: `tests/Unit/Message/{MessageTextBuilderTest,AdaptiveCardBuilderTest}.php`

**Interfaces:**
- Produces:
  - `MessageText` readonly: `public string $title`, `public string $text`
  - `MessageTextBuilder::build(string $title, string $text, string $locale): MessageText`; Konstanten `MAX_TITLE = 200`, `MAX_TEXT = 500`, `MAX_LINES = 20`
  - `AdaptiveCardBuilder::build(MessageText $message): array<string, mixed>` (vollständiges Webhook-Payload)

- [ ] **Step 1: Fehlschlagende Tests schreiben.**

```php
public function testShortTextIsUnchanged(): void
{
    $message = $this->builder->build("Backup failed:\n srv ", "a\r\n\r\n\r\n\r\nb\n", 'en-GB');
    self::assertSame('Backup failed: srv', $message->title);
    self::assertSame("a\n\nb", $message->text);
}

public function testCutsAtWordBoundaryWithLocalizedMarker(): void
{
    $text = str_repeat('wort ', 120);
    self::assertStringEndsWith("wort\n[gekürzt]", $this->builder->build('t', $text, 'de-DE')->text);
    self::assertStringEndsWith("wort\n[truncated]", $this->builder->build('t', $text, 'en-GB')->text);
}

public function testCutNeverBreaksCharacters(): void
{
    $text = $this->builder->build('t', str_repeat('ü', 499) . '👨‍👩‍👧' . 'x', 'de-DE')->text;
    self::assertTrue(mb_check_encoding($text, 'UTF-8'));
    self::assertSame(str_repeat('ü', 499) . '👨‍👩‍👧' . "\n[gekürzt]", $text);
}

public function testLongTitleIsCutTo200(): void
{
    self::assertSame(200, mb_strlen($this->builder->build(str_repeat('x', 300), '', 'de-DE')->title));
}

public function testManyLinesAreLimited(): void
{
    $text = $this->builder->build('t', implode("\n", range(1, 60)), 'en-GB')->text;
    self::assertCount(21, explode("\n", $text));
}
```

`AdaptiveCardBuilderTest`: `type` = `message`, `attachments[0].contentType` = `application/vnd.microsoft.card.adaptive`, `contentUrl` = `null`, `content.version` = `1.2`. Erster Block enthält den Titel mit `weight` = `Bolder`. Die Eingabe `**x** [a](https://b)` steht unverändert in einem `TextRun`. Kein Block hat `type` = `TextBlock`. Leerer Text ergibt genau einen Block. Das JSON (`JSON_UNESCAPED_UNICODE`) eines maximal langen Emoji-Texts mit 20 Zeilen ist kleiner als 28 000 Bytes.

- [ ] **Step 2: Tests ausführen.** Expected: FAIL, Klassen fehlen.

- [ ] **Step 3: Implementieren.** Gezählt und gekürzt wird in Graphemen (`grapheme_*`, `intl` ist Shopware-Pflicht). Wortgrenze: letztes Leerzeichen in den letzten 40 Zeichen, sonst harter Schnitt. Der Titel endet beim Kürzen mit „…“ innerhalb der 200 Zeichen. Karte: je Zeile ein `RichTextBlock` mit einem `TextRun`, weil `TextRun` kein Markdown auswertet. `spacing` ist `None`, nach einer Leerzeile `Medium`.

- [ ] **Step 4: Tests ausführen.** Expected: PASS.

### Task 4: HTTP-Versand

**Files:**
- Create: `src/Delivery/{TeamsClient,DeliveryResult,DeliveryStatus,TeamsHttpClientFactory}.php`
- Test: `tests/Unit/Delivery/TeamsClientTest.php`

**Interfaces:**
- Consumes: `AdaptiveCardBuilder::build()`
- Produces:
  - `enum DeliveryStatus: string { Accepted, Retry, Failed }`
  - `DeliveryResult` readonly: `DeliveryStatus $status`, `?int $httpStatus`, `string $reason` (feste Codes `ok`, `throttled`, `http_error`, `network_error`)
  - `TeamsClient::__construct(HttpClientInterface $client, AdaptiveCardBuilder $cards)`, `send(string $webhookUrl, MessageText $message): DeliveryResult` (wirft nie)
  - `TeamsHttpClientFactory::create(): HttpClientInterface`

- [ ] **Step 1: Fehlschlagenden Test schreiben** (mit `MockHttpClient`).

```php
#[DataProvider('responses')]
public function testMapsResponse(int $code, string $body, DeliveryStatus $status, string $reason): void
{
    $client = new TeamsClient(new MockHttpClient(new MockResponse($body, ['http_code' => $code])), new AdaptiveCardBuilder());
    $result = $client->send('https://example.com/hook?sig=abc', new MessageText('t', ''));
    self::assertSame([$status, $code, $reason], [$result->status, $result->httpStatus, $result->reason]);
}

public static function responses(): array
{
    return [
        [200, '1', DeliveryStatus::Accepted, 'ok'],
        [202, '', DeliveryStatus::Accepted, 'ok'],
        [200, 'Webhook message delivery failed with error: Microsoft Teams endpoint returned HTTP error 429', DeliveryStatus::Retry, 'throttled'],
        [429, '', DeliveryStatus::Retry, 'throttled'],
        [408, '', DeliveryStatus::Retry, 'http_error'],
        [503, '', DeliveryStatus::Retry, 'http_error'],
        [302, '', DeliveryStatus::Failed, 'http_error'],
        [400, '', DeliveryStatus::Failed, 'http_error'],
        [404, '', DeliveryStatus::Failed, 'http_error'],
    ];
}
```

Zusätzlich: Ein Transportfehler (`new MockResponse('', ['error' => 'x https://example.com/hook?sig=abc'])`) ergibt `Retry`, `null`, `network_error`, und `sig=abc` steht nicht in `serialize($result)`. Die Anfrage-Optionen enthalten `max_redirects` 0, `timeout` 10, `max_duration` 10.

- [ ] **Step 2: Test ausführen.** Expected: FAIL.

- [ ] **Step 3: Implementieren.** Den Body selbst mit `JSON_UNESCAPED_UNICODE` kodieren und `Content-Type: application/json` setzen, sonst sprengen Emojis das 28-KB-Limit. Factory: `new NoPrivateNetworkHttpClient(HttpClient::create())`, ohne Logger. `TeamsClient` bekommt diesen Client über einen eigenen Service `muwa_teams.http_client`.

- [ ] **Step 4: Test ausführen.** Expected: PASS.

### Task 5: Queue und Wiederholung

**Files:**
- Create: `src/MessageQueue/{SendTeamsMessage,SendTeamsMessageHandler}.php`
- Test: `tests/Unit/MessageQueue/{SendTeamsMessageTest,SendTeamsMessageHandlerTest}.php`

**Interfaces:**
- Consumes: `ChannelStore::get()`, `ChannelStore::getWebhookUrl()`, `TeamsClient::send()`
- Produces:
  - `SendTeamsMessage implements AsyncMessageInterface`, readonly: `string $channelId`, `string $title`, `string $text`, `string $eventName`, `int $attempt = 1`
  - `SendTeamsMessageHandler::__construct(ChannelStore $channels, TeamsClient $client, MessageBusInterface $bus, protected LoggerInterface $logger)`, `__invoke(SendTeamsMessage $message): void`; `RETRY_DELAYS_SECONDS = [60, 300, 900, 3600]`

- [ ] **Step 1: Fehlschlagende Tests schreiben.** Je Fall ein Test:
  - `Accepted`: kein Dispatch, ein `info`-Log.
  - `Retry` bei Versuch 1, 2, 3, 4: neue Nachricht mit `attempt + 1` und `DelayStamp` 60000, 300000, 900000, 3600000 ms, dazu ein `warning`-Log.
  - `Retry` bei Versuch 5: kein Dispatch, ein `error`-Log.
  - `Failed`: kein Dispatch, ein `error`-Log.
  - Kanal fehlt: kein HTTP-Aufruf, ein `error`-Log, Meldung enthält `channel_missing` und die Kanal-ID.
  - `WebhookUrlUnreadableException`: ein `error`-Log, Meldung enthält `url_unreadable`.
  - Jede Meldung endet auf `channel "Ops", event "backup.failed", HTTP 404, attempt 1, reason http_error` (ohne Status `HTTP -`), der Kontext ist genau `['muwa', 'teams']`. Weder Titel, Text noch URL kommen in Meldung oder Kontext vor.
  - `SendTeamsMessageTest`: Die Nachricht übersteht Serialisieren und Deserialisieren mit Symfonys `Serializer` (`ObjectNormalizer`, `JsonEncoder`) unverändert.

- [ ] **Step 2: Tests ausführen.** Expected: FAIL.

- [ ] **Step 3: Implementieren.** Dispatch über `messenger.default_bus`, Tag `messenger.message_handler`. Der Handler fängt Versandfehler selbst, damit Messenger nicht zusätzlich wiederholt.

- [ ] **Step 4: Tests ausführen.** Expected: PASS.

### Task 6: Erlaubte Trigger

**Files:**
- Create: `src/Flow/{TeamsAware,SensitiveEventGuard}.php`, `src/Subscriber/TeamsAwareSubscriber.php`
- Test: `tests/Unit/Flow/SensitiveEventGuardTest.php`, `tests/Unit/Subscriber/TeamsAwareSubscriberTest.php`

**Interfaces:**
- Produces:
  - `interface TeamsAware` (leer; der Kurzname ergibt im Core `teamsAware`)
  - `SensitiveEventGuard::isSensitiveClass(string $class): bool`, `isSensitiveName(string $eventName): bool`, `isSensitiveFlow(StorableFlow $flow): bool`
  - `TeamsAwareSubscriber::onCollect(BusinessEventCollectorEvent $event): void`

- [ ] **Step 1: Fehlschlagende Tests schreiben.**

```php
#[DataProvider('blockedNames')]
public function testBlockedNames(string $name): void
{
    self::assertTrue((new SensitiveEventGuard())->isSensitiveName($name));
}

public static function blockedNames(): array
{
    return [
        ['user.recovery.request'], ['customer.recovery.request'],
        ['checkout.customer.double_opt_in_registration'], ['checkout.customer.double_opt_in_guest_order'],
        ['newsletter.register'],
    ];
}
```

Weitere Fälle: `isSensitiveFlow` ist wahr bei Flow-Daten `sensitive` = `true` und bei gesperrtem Namen, sonst falsch. `isSensitiveClass` erkennt das Attribut auch an der Elternklasse (Test überspringen, wenn `SensitiveMail` nicht existiert).
Subscriber mit handgebauten `BusinessEventDefinition`s: `mailAware` erhält `teamsAware`; ohne `mailAware` nicht; gesperrter Name nicht. `getSubscribedEvents()` registriert `BusinessEventCollectorEvent::NAME` mit Priorität `-1000`, damit Trigger anderer Plugins schon in der Liste sind.

- [ ] **Step 2: Tests ausführen.** Expected: FAIL.

- [ ] **Step 3: Implementieren.** Das Attribut als String `'Shopware\Core\Framework\Event\SensitiveMail'` prüfen, weil die Klasse in 6.6.10.14 fehlt. `StorableFlow::getData('sensitive')` nutzen.

- [ ] **Step 4: Tests ausführen.** Expected: PASS.

### Task 7: Flow-Aktion

**Files:**
- Create: `src/Flow/{TemplateRenderer,SendTeamsMessageAction}.php`
- Test: `tests/Unit/Flow/{TemplateRendererTest,SendTeamsMessageActionTest}.php`

**Interfaces:**
- Consumes: `MessageTextBuilder::build()`, `SensitiveEventGuard::isSensitiveFlow()`, `SendTeamsMessage`
- Produces:
  - `TemplateRenderer::render(MailTemplateEntity $template, StorableFlow $flow, bool $withText): MessageText`
  - `SendTeamsMessageAction extends FlowAction implements DelayableAction`; `getName()` = `action.teams.send`; `requirements()` = `[TeamsAware::class]`
  - Config-Schlüssel `teamsChannelId`, `mailTemplateId`, `messageContent` (`subject` | `subject_and_text`)

- [ ] **Step 1: Fehlschlagende Tests schreiben.** Für die Aktion je Fall ein Test:
  - `messageContent` fehlt, ist `subject` oder unbekannt: `render` mit `withText` = `false`; bei `subject_and_text` mit `true`.
  - Erfolgsfall: genau eine `SendTeamsMessage` mit Kanal-ID, Titel, Text, Eventname, `attempt` 1.
  - Sensibler Flow: kein Rendern, kein Dispatch, ein `warning`, Meldung nennt nur den Eventnamen.
  - Kanal-ID oder Template-ID fehlt, Template gelöscht, Titel nach dem Rendern leer: kein Dispatch, ein `error`-Log.
  - Renderer wirft `AdapterException::renderingTemplateFailed('Variable "x" does not exist')`: `handleFlow` wirft nicht, ein `error`-Log mit der Meldung.
  - Dispatch wirft: `handleFlow` wirft nicht, das `error`-Log nennt nur die Exception-Klasse.
  - Jeder Log-Aufruf der Aktion hat als Kontext genau `['muwa', 'teams']`, die Meldung nennt den Eventnamen.

  Für den Renderer: `contentPlain` wird bei `withText` = `false` nicht gerendert. HTML-Escaping ist aus (`Müller & Co` bleibt gleich). Die Daten enthalten `eventName`, die Flow-Daten, `salesChannel` und `salesChannelId` (beide `null` ohne Sales Channel).

- [ ] **Step 2: Tests ausführen.** Expected: FAIL.

- [ ] **Step 3: Implementieren.** Service-Tag `<tag name="flow.action" priority="450" key="action.teams.send"/>`. Template mit `getTranslation('subject')` und `getTranslation('contentPlain')` laden. Sales Channel über `MailAware::SALES_CHANNEL_ID` laden, falls gesetzt. `MailTemplateRenderContextEvent` nur auslösen, wenn `class_exists` wahr ist, und danach `getTemplateData()` verwenden. Locale über `LanguageLocaleCodeProvider::getLocaleForLanguageId($context->getLanguageId())`.

- [ ] **Step 4: Tests ausführen.** Expected: PASS.

- [ ] **Step 5: Registrierung prüfen.** `ddev exec bin/console debug:container --tag=flow.action`. Expected: `SendTeamsMessageAction` mit Key `action.teams.send`.

### Task 8: API, Löschsperre, Rechte

**Files:**
- Create: `src/Controller/TeamsChannelController.php`, `src/Channel/ChannelUsageFinder.php`, `src/Subscriber/ChannelDeleteGuardSubscriber.php`
- Modify: `src/MuckiTeamsPlugin.php`
- Test: `tests/Unit/Controller/TeamsChannelControllerTest.php`, `tests/Integration/TeamsChannelApiTest.php`

**Interfaces:**
- Consumes: `ChannelStore`, `TeamsClient`
- Produces:
  - `POST /api/_action/muwa/teams-channel/save` `{id?, name, webhookUrl?}` → `{success: true, id}`; ACL `muwa_teams_channel:update`, für neue Kanäle zusätzlich `:create`
  - `POST /api/_action/muwa/teams-channel/test` `{id}` → HTTP 200 `{success: bool, reason: string, httpStatus: int|null}`; ACL `muwa_teams_channel:update`
  - `GET /api/_action/muwa/teams-channel/status` → `{statuses: {<id>: 'ok'|'unreadable'}}`; ACL `muwa_teams_channel:read`
  - Eingabefehler: HTTP 400 `{errors: [{code: 'MUWA_TEAMS_' . $errorCode}]}`
  - `ChannelUsageFinder::findFlowNames(string $channelId): list<string>`
  - `MuckiTeamsPlugin::enrichPrivileges()` = `['flow.viewer' => ['muwa_teams_channel:read']]`

- [ ] **Step 1: Fehlschlagende Unit-Tests schreiben** nach MFP `S3ConnectionControllerTest`: ACL-Attribute der drei Routen; Speichern ohne `:create` bei neuem Kanal → 403; jeder Fehlercode → 400; Test-Route mit `Failed` oder `Retry` → 200 und `success` = `false`, dazu ein `error`-Log mit Kanalname, Status und `reason` im Kontext `['muwa', 'teams']`; keine Antwort enthält die URL.

- [ ] **Step 2: Fehlschlagende Integrationstests schreiben.**
  - Kanal über die Route speichern, danach `GET /api/muwa-teams-channel` und `POST /api/search/muwa-teams-channel`: Die Antwort enthält den Namen, aber weder `webhookUrl` noch `v1:` noch die URL.
  - `PATCH /api/muwa-teams-channel/{id}` mit `webhookUrl` → 403 oder 400, Wert unverändert.
  - `DELETE /api/muwa-teams-channel/{id}` eines in einem **inaktiven** Workflow genutzten Kanals → 400 mit Code `MUWA_TEAMS_CHANNEL_IN_USE` und Workflow-Name; ohne Nutzung → 204.

- [ ] **Step 3: Beide Testläufe ausführen.** Expected: FAIL.

- [ ] **Step 4: Implementieren.** Die Löschsperre hört auf `PreWriteValidationEvent`, liest `getDeletedPrimaryKeys('muwa_teams_channel')` und ergänzt eine `WriteConstraintViolationException`. Damit greift sie auf jedem Weg. Suche per SQL auf `flow_sequence.config` (`$.teamsChannelId`) mit `action_name = 'action.teams.send'`. Der Test-Versand nutzt Titel „MuckiTeams“ und einen festen Text je Locale: „Testnachricht: Der Kanal ist richtig verbunden.“ / „Test message: The channel is connected correctly.“

- [ ] **Step 5: Beide Testläufe ausführen.** Expected: PASS.

### Task 9: Admin-Seite für Kanäle

**Files (unter `src/Resources/app/administration/src/`):**
- Create: `main.js`, `module/muwa-teams-channel/index.js`, `…/acl/index.js`, `…/service/muwa-teams-channel.api.service.js`, `…/page/muwa-teams-channel-list/{index.js,muwa-teams-channel-list.html.twig}`, `…/component/muwa-teams-channel-modal/{index.js,muwa-teams-channel-modal.html.twig}`, `…/snippet/{de-DE,en-GB}.json`, `…/helper/channel-form.js`
- Test: `tests/Administration/channel-form.test.mjs`, `tests/Unit/Administration/SnippetTest.php`

**Interfaces:**
- Consumes: Routen aus Task 8
- Produces: Route `muwa.teams.channel.index`; Rechte-Schlüssel `muwa_teams_channel` mit `viewer`, `editor`, `creator`, `deleter`; `channel-form.js` exportiert `buildSavePayload(form)` und `validateForm(form)`

- [ ] **Step 1: Fehlschlagende Tests schreiben.**

```js
import test from 'node:test';
import assert from 'node:assert/strict';
import { buildSavePayload, validateForm } from '../../src/Resources/app/administration/src/module/muwa-teams-channel/helper/channel-form.js';

test('empty url of an existing channel is not sent', () => {
    assert.deepEqual(buildSavePayload({ id: 'a', name: ' Ops ', webhookUrl: '' }), { id: 'a', name: 'Ops' });
});
test('new channel needs name and url', () => {
    assert.deepEqual(validateForm({ id: null, name: '', webhookUrl: '' }), ['name', 'webhookUrl']);
});
test('existing channel needs only a name', () => {
    assert.deepEqual(validateForm({ id: 'a', name: 'Ops', webhookUrl: '' }), []);
});
```

`SnippetTest`: de-DE und en-GB haben dieselben Schlüssel, kein Wert ist leer.

- [ ] **Step 2: Tests ausführen.** `node --test custom/static-plugins/MuckiTeamsPlugin/tests/Administration/` (Projekt-Root) und Unit-Befehl. Expected: FAIL.

- [ ] **Step 3: Implementieren.** Einstellungs-Eintrag in Gruppe `plugins`, Icon `regular-comments`, Recht `muwa_teams_channel.viewer`, nach MFP `muwa-dump-reports`. Liste mit `sw-data-grid`: Name, Status („hinterlegt“ oder „URL neu eintragen“), geändert am. Kontextmenü: Bearbeiten, Testnachricht senden, Löschen. URL-Feld ist `sw-password-field` und beim Öffnen immer leer, bei vorhandenem Kanal mit Platzhalter „hinterlegt“. Jeder Fehlercode aus Tasks 2 und 8 und jeder `reason` aus Task 4 plus `url_unreadable` hat einen verständlichen Text.

- [ ] **Step 4: Tests ausführen, Admin bauen.** Beide Testbefehle: PASS. `bin/build-administration.sh`: ohne Fehler.

- [ ] **Step 5: Im eingebauten Browser prüfen** (`https://muckidirve.ddev.site/admin`, Anmeldung durch den Nutzer). Anlegen, Bearbeiten ohne URL, doppelter Name, ungültige URL, Löschen. Konsole ohne Fehler.

### Task 10: Aktion im Flow Builder

**Files (unter `src/Resources/app/administration/src/`):**
- Create: `module/sw-flow/index.js`, `…/component/sw-flow-teams-send-modal/{index.js,sw-flow-teams-send-modal.html.twig}`, `…/extension/sw-flow-sequence-action/index.js`, `…/helper/teams-action.js`, `…/snippet/{de-DE,en-GB}.json`
- Modify: `main.js`
- Test: `tests/Administration/teams-action.test.mjs`

**Interfaces:**
- Consumes: Route `muwa.teams.channel.index`, Config-Schlüssel aus Task 7
- Produces: `teams-action.js` exportiert `ACTION_NAME`, `readConfig(config)`, `validateConfig(config)`, `describe(config, names, translate)`

- [ ] **Step 1: Fehlschlagende Tests schreiben.**

```js
test('new action defaults to subject only', () => {
    assert.deepEqual(readConfig(undefined), { teamsChannelId: null, mailTemplateId: null, messageContent: 'subject' });
});
test('unknown content falls back to subject', () => {
    assert.equal(readConfig({ messageContent: 'foo' }).messageContent, 'subject');
});
test('channel and template are required', () => {
    assert.deepEqual(validateConfig(readConfig({})), ['teamsChannelId', 'mailTemplateId']);
});
test('description escapes names and marks missing ones', () => {
    const t = (key) => key;
    const html = describe({ teamsChannelId: 'a', mailTemplateId: 'b', messageContent: 'subject' }, { channels: { a: '<b>Ops</b>' }, templates: {} }, t);
    assert.ok(html.includes('&lt;b&gt;Ops&lt;/b&gt;'));
    assert.ok(html.includes('muwa-teams-flow.description.missing'));
});
```

- [ ] **Step 2: Tests ausführen.** Expected: FAIL.

- [ ] **Step 3: Implementieren.**
  - `flowBuilderService`: `addActionNames({ TEAMS_SEND: 'action.teams.send' })`, `addIcons({ teamsSend: 'regular-comments' })`, `addLabels({ teamsSend: 'muwa-teams-flow.actionLabel' })`, `addActionGroupMapping({ 'action.teams.send': 'general' })`. Labels: „Teams-Nachricht senden“ / „Send Teams message“.
  - Modal: Props `sequence`, Events `modal-close` und `process-finish` wie `sw-flow-mail-send-modal`. Kanal und Template per `sw-entity-single-select`, Umfang per `sw-single-select`. Template-Criteria mit Association `mailTemplateType`. Beim Öffnen gelöschte IDs erkennen und als leeres Pflichtfeld zeigen.
  - Hinweis bei `subject_and_text`: „Der Textanfang kann personenbezogene Daten oder Links enthalten. Alle Mitglieder des Kanals können sie lesen.“ / „The beginning of the text may contain personal data or links. All channel members can read them.“
  - Ohne Kanäle: Hinweis mit Link auf `muwa.teams.channel.index`.
  - `Component.override('sw-flow-sequence-action', …)`: lädt Kanal- und Template-Namen der eigenen Aktionen per `repositoryFactory` bei `created` und bei Änderung von `sequence`. `getActionDescriptions(sequence)` nutzt für `action.teams.send` `describe()`, sonst `$super`.

- [ ] **Step 4: Tests ausführen, Admin bauen.** Expected: PASS, Build ohne Fehler.

- [ ] **Step 5: Im Browser prüfen.** Aktion bei „Backup fehlgeschlagen“ wählbar, bei „user.recovery.request“ nicht. Anlegen, speichern, neu laden, bearbeiten: Kanal, Template und Umfang bleiben und stehen auf der Karte. „E-Mail senden“ zeigt seine Beschreibung unverändert.

### Task 11: Deinstallation und Gesamtablauf

**Files:**
- Modify: `src/MuckiTeamsPlugin.php`
- Test: `tests/Integration/{UninstallTest,FlowToQueueTest}.php`

**Interfaces:**
- Consumes: alle vorherigen Tasks
- Produces: `MuckiTeamsPlugin::uninstall()`

- [ ] **Step 1: Fehlschlagende Tests schreiben.**
  - `FlowToQueueTest`: Ein Test-Event (`FlowEventAware`, `MailAware`, `ScalarValuesAware`, Wert `serverName`) löst einen in der DB angelegten Workflow aus. In der Queue liegt eine `SendTeamsMessage` mit gerendertem Titel. Eine zweite Aktion nach einer fehlerhaften Teams-Aktion wird trotzdem ausgeführt. `user.recovery.request` mit per SQL angelegter Teams-Aktion erzeugt keine Nachricht.
  - `UninstallTest`: Mit `keepUserData` bleiben Tabelle, Aktion und Rechte. Ohne sind Tabelle, `action.teams.send`-Sequenzen und alle `muwa_teams_channel`-Einträge in `acl_role.privileges` weg. Der Workflow und fremde Rechte bleiben.

- [ ] **Step 2: Integrationstests ausführen.** Expected: `UninstallTest` FAIL.

- [ ] **Step 3: `uninstall()` implementieren.** Reihenfolge: Sequenzen löschen, Rollen bereinigen, Tabelle löschen, `EntityIndexerRegistry::sendIndexingMessage(['flow.indexer'])`.

- [ ] **Step 4: Alle Tests und phpstan ausführen.** Expected: PASS, keine Fehler.

### Task 12: Dokumentation, CI, Abnahme in 6.6 und 6.7

**Files:**
- Create: `README.md`, `CHANGELOG.md`, `CLAUDE.md`, `.github/workflows/main.yml`

- [ ] **Step 1: README schreiben.** Webhook im Teams-Kanal über Workflows anlegen (Mitbesitzer eintragen), Kanal anlegen, Aktion nutzen, Umfang und Datenschutz-Hinweis, Queue-Worker nötig, Wiederholungen nach 1, 5, 15 und 60 Minuten, Verhalten bei neuem `APP_SECRET`, gesperrte Trigger, Grenzen (Annahme ist keine Zustellung, seltene Doppelsendung).

- [ ] **Step 2: CI anlegen.** Nach MFP `main.yml` mit PHP 8.4 und 8.5, MySQL 8.0 und 8.4, Shopware `v6.6.10.25` und `v6.7.14.1`. Zusätzlich ein Job `node --test tests/Administration/` mit Node 24.

- [ ] **Step 3: CHANGELOG `v0.1.0` und CLAUDE.md schreiben.** CLAUDE.md nennt Testbefehle, die Regel gegen `http_client`, das Logging-Muster, die 6.6/6.7-Regeln und die Pflicht, `SensitiveEventGuard` bei neuen Link-Triggern zu pflegen.

- [ ] **Step 4: 6.6-Shop bereitstellen.** Den Nutzer fragen, ob es einen gibt. Sonst nach seinem Ja einen eigenen DDEV-Shop mit `v6.6.10.25` außerhalb dieses Repos anlegen.

- [ ] **Step 5: Abnahme.** Der Nutzer trägt die Webhook-URL eines echten Test-Kanals selbst im Admin ein. In 6.6 (normaler Shop), 6.7 (normaler Shop) und Muckidrive jeweils: Testnachricht, Aktion mit beiden Umfängen, speichern, neu öffnen, auslösen, Queue abarbeiten.

- [ ] **Step 6: Darstellung prüfen.** Teams auf Desktop und Handy: Umlaute, Zeilenumbrüche, langer Text, Markdown-Zeichen als reiner Text. Stellt Teams `RichTextBlock` nicht sauber dar, in Task 3 auf `TextBlock` mit maskierten Markdown-Zeichen wechseln und die Tests anpassen.

- [ ] **Step 7: Logs prüfen.** Eine falsche URL im Kanal hinterlegen, auslösen, danach in `var/log` nach dem Host und dem Token der URL suchen. Expected: keine Treffer, ein Fehlereintrag mit Kanalname. In Muckidrive steht er in `var/log/teams.muwa.log`.
