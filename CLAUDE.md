# MuckiTeamsPlugin — Claude context

Flow Builder action that posts email template content to Microsoft Teams webhooks. Shopware 6.6 and
6.7 from one code base. No dependency on Checkout, `muckiware/core` or MuckiLogPlugin. User
documentation: `README.md`.

## Commands

Muckidrive (DDEV):

```shell
ddev exec "cd custom/static-plugins/MuckiTeamsPlugin && /var/www/html/vendor/bin/phpunit -c phpunit.unit.xml"
ddev exec "cd custom/static-plugins/MuckiTeamsPlugin && TEST_DATABASE_URL=mysql://root:root@db:3306/muckiteams_test /var/www/html/vendor/bin/phpunit -c phpunit.xml"
ddev exec "cd custom/static-plugins/MuckiTeamsPlugin && /var/www/html/vendor/bin/phpstan analyse -n --no-progress"
node --test 'tests/Administration/*.test.mjs'   # in the plugin directory, Node 24
```

**The integration test bootstrap drops the database in `TEST_DATABASE_URL`. Never use `db`.**

## Architecture

- `Channel/`: `ChannelStore` is the only writer of name and URL (validation, encryption);
  `DeliveryRecorder` writes the `last_delivery_*` columns with plain SQL (keeps `updated_at`, which the
  list shows as the last change by a user); `ChannelUsageFinder` backs the delete guard.
- `Flow/`: `SendTeamsMessageAction` asks `SensitiveEventGuard`, `TemplateRenderer` renders, only the
  finished text goes into `SendTeamsMessage`. The action never throws.
- `MessageQueue/SendTeamsMessageHandler`: delivers, records the result and schedules retries itself.
- `Delivery/`: `TeamsClient` returns a `DeliveryResult`; `Message/` cuts the text and builds the card.
- `Controller/TeamsChannelController`: save, test (records the result), status. `Subscriber/`: `TeamsAware`, delete guard.
- `Setup/FlowRolePrivileges`: stored role privileges (activate, update, uninstall).
- Administration: testable logic lives in `helper/` files; tests in `tests/Administration`.
- Services are declared in `src/Resources/config/services.xml`, no autowiring.

## Rules

- **Never use the `http_client` service**: it logs the full URL, which is a secret. Use
  `muwa_teams.http_client`, which is built without a logger.
- The webhook URL never appears in logs, exceptions, API responses, flow config or queue messages.
  Never keep an exception of the HTTP client.
- **A new trigger with a secret link must be added to `SensitiveEventGuard`** (or carry Shopware's
  `SensitiveMail` attribute).
- Tests and docs use `example.com`, never real URLs or personal data.

## Logging

Inject `Psr\Log\LoggerInterface` as `protected LoggerInterface $logger`, in `services.xml` with
`<argument type="service" id="Psr\Log\LoggerInterface"/>`. The context is always exactly
`PluginDefaults::DEFAULT_LOGGER_CONFIG` (`use MuckiTeamsPlugin\Core\Defaults as PluginDefaults;`):

```php
$this->logger->error('Teams message failed: ' . $details, PluginDefaults::DEFAULT_LOGGER_CONFIG);
```

- **All details belong in the message text.** MuckiLogPlugin only reads context index 0 and 1.
- `info` = accepted, `warning` = retry scheduled or trigger blocked, `error` = failed for good.
- Only `SendTeamsMessageHandler`, `SendTeamsMessageAction` and `TeamsChannelController` log. Other
  classes report through exceptions or `DeliveryResult`, so nothing is logged twice.

## Shopware 6.6 and 6.7

- No branches per version; every change has to work in both.
- Classes that are missing in some supported versions (`SensitiveMail`, `MailTemplateRenderContextEvent`)
  are referenced by name or guarded with `class_exists()`.
- DBAL 3 and 4: `Doctrine\DBAL\Exception` is an interface in 4, never instantiate it; cast results of
  `fetchOne()` before comparing.
- Administration: only `sw-*` components, never access `swFlow` / `swFlowState`, `$tc` instead of
  `$t`, no `help-text` prop in modals, `sw-single-select` instead of `sw-select-field`.
