# MuckiTeamsPlugin

Sends notifications from the Shopware Flow Builder to Microsoft Teams channels.

- Manage Teams channels in the administration; the webhook URL is stored encrypted.
- New flow action "Send Teams message" for triggers that can send an email.
- The message is built from an existing email template: the subject, optionally with the beginning of the plain text.
- Delivery through the message queue, with retries.

## Requirements

- Shopware 6.6.10.14 or greater (6.6) or 6.7.6 or greater (6.7)
- PHP 8.3, 8.4 or 8.5 with the `sodium` extension
- A running message queue worker
- Microsoft Teams with the Workflows app
- No Checkout bundle and no other plugin is required

## Installation

Put the plugin into `custom/plugins/MuckiTeamsPlugin` and run in the Shopware root:

```shell
bin/console plugin:refresh
bin/console plugin:install --activate MuckiTeamsPlugin
bin/build-administration.sh
bin/console cache:clear
```

The administration build is required: the built files (`src/Resources/public`) are not part of the
repository. Without the build the channel module and the flow action do not appear. After an update
run `bin/console plugin:update MuckiTeamsPlugin` and build the administration again.

## Queue worker

The flow only queues the message. Without a worker **nothing is sent**.

```shell
bin/console messenger:consume async
```

Run it permanently (for example with Supervisor or systemd). The Shopware admin worker only works
while somebody is logged in to the administration and is not enough for reliable notifications.

## Set up a Teams channel

### 1. Create the webhook in Teams

Microsoft describes the steps in
[Create incoming webhooks with Workflows for Microsoft Teams](https://support.microsoft.com/en-us/teams/apps-service/create-incoming-webhooks-with-workflows-for-microsoft-teams).
In short:

1. Open **Workflows** in Teams.
2. Choose a webhook template for channels. The plugin sends without any sign-in, so take the template
   that does not restrict who may send (**Send webhook alerts to a channel** at the time of writing).
3. Choose the team and the channel and **Save** the workflow.
4. Copy the webhook URL from the details page of the workflow.

A workflow belongs to the person who created it. Add at least one co-owner, so that it can still be
managed when this person leaves the company (see
[Share a cloud flow](https://learn.microsoft.com/en-us/power-automate/create-team-flows)).

Treat the webhook URL like a password: everyone who knows it can post into the channel.

### 2. Create the channel in Shopware

Open **Settings → Extensions → Teams channels**, choose **Add channel**, enter a name and the webhook
URL (something like `https://example.com/your-webhook-url`). Then choose **Send test message** and
check that the message appears in Teams.

The URL must use https, must not contain credentials, must not point to a local, private or reserved address
and may be at most 2048 characters long. It is never shown again. Leave the field empty when editing
to keep the stored URL.

A channel that is used in a flow (active or not) cannot be deleted.

## Use the flow action

In a flow, add the action **Send Teams message** and choose:

| Field          | Meaning                                                          |
|:---------------|:-----------------------------------------------------------------|
| Teams channel  | The target channel                                               |
| Email template | Subject and plain text are rendered with the data of the trigger |
| Content        | "Subject only" (default) or "Subject and beginning of the text"  |

The message contains no HTML and no attachments. Markdown and links are shown as plain text. The
subject is cut after 200 characters, the text after 500 characters or 20 lines. A template with an
empty subject is not sent.

A failure of this action does not stop the other actions of the flow.

## Roles and privileges

The role editor has the permission group **Teams channels** (view, edit, create, delete).

- Viewing is needed to select a channel in the Flow Builder. Editing is needed to change a channel and
  to send a test message.
- **Activating and updating the plugin adds read access to channels to all roles that have
  `flow.viewer`.** Such roles see the channel names, never the webhook URL.

## Privacy and security

Everything in a message can be read by all members of the channel and is stored by Microsoft. Check
your privacy obligations before you use it.

- Triggers for orders, customers and contact forms carry **personal data**. The subject can contain it
  as well as the text.
- Templates may contain **personal links**, for example built with `order.deepLinkCode`, the customer
  hash or the newsletter hash. Whoever can read the channel can open them.
- The queue holds the rendered subject and text until the message is processed.
- `contextToken` is never available to a template, whatever the trigger is.

### Blocked triggers

Secret links must not reach a channel. The action is not offered for these triggers and, if they reach
it anyway, nothing is rendered or queued:

- `user.recovery.request`
- `customer.recovery.request`
- `checkout.customer.double_opt_in_registration`
- `checkout.customer.double_opt_in_guest_order`
- `newsletter.register`
- events marked with the `SensitiveMail` attribute of Shopware

Flows which Shopware marks as sensitive are not queued either.

**Triggers of other plugins or apps that carry secret links are only recognized through the
`SensitiveMail` attribute or this fixed list.** Check such triggers yourself before you use the action.

### Webhook URL and network

The URL is encrypted with a key derived from `APP_SECRET`. It is not part of API responses, logs or
queue messages. **If `APP_SECRET` changes, the stored URLs cannot be read anymore**: the channel list
shows "Enter URL again", and you have to enter each URL again. Messages for such a channel fail
without retry.

The plugin refuses connections to private and reserved networks and does not follow redirects.
**If the server uses an HTTP proxy, the proxy resolves the host names and must block private addresses
itself.**

## Delivery and retries

On a network error, a timeout, HTTP 408, 429 or 5xx, or a throttling answer of Teams, the message is
sent again after 1, 5, 15 and 60 minutes (five attempts in total). Other errors are final. The delays
need a queue transport that supports them.
A test message is sent once and never retried.

Limits:

- "Accepted" means that the webhook accepted the request. It does not prove that the message appears
  in the channel.
- In rare cases a message arrives twice, for example when Teams received it but the answer timed out.

## Last delivery in the channel list

The channel list shows the result of the last delivery attempt of each channel, from a flow or a test
message, with the time of that attempt and of the last success. Nothing is sent for this: there is no
periodic check, because Teams can only be checked by posting a visible message.

| Shown                      | Meaning                                                                    |
|:---------------------------|:---------------------------------------------------------------------------|
| none yet                   | no message was sent since the channel was created or its URL was changed  |
| accepted                   | the webhook accepted the message                                           |
| throttled / disrupted      | the attempt failed and will be retried                                     |
| Workflow not found         | HTTP 404: the workflow, or the channel with it, was deleted in Teams       |
| Access denied              | HTTP 401 or 403                                                            |
| URL unreadable             | the stored URL cannot be decrypted, enter it again                         |
| Teams unreachable          | network error after the last retry                                         |
| rejected                   | any other final error, with its HTTP status                                |

If a channel shows "accepted" but the message is missing, the workflow accepted it and failed later.
Open the run history of the workflow in Teams (**Workflows**): it shows whether posting to the channel
failed, for example because the channel was deleted. Saving a new webhook URL resets the status.

## Logging

With [MuckiLogPlugin](https://github.com/muckiware/MuckiLogPlugin) the entries are written to
`var/log/teams.muwa.log`, without it to the normal Shopware log. Your log level decides which entries
are kept.

| Level     | Logged when                                                                 |
|:----------|:----------------------------------------------------------------------------|
| `info`    | a flow message was accepted                                                 |
| `warning` | a retry is scheduled, a trigger is blocked, or the last delivery was not stored |
| `error`   | a message or test message failed for good, or a flow message was not queued |

Depending on the case an entry names the channel name or ID, the event name, HTTP status, attempt and
reason, the email template ID or the class of an error. For a missing template variable it names the
variable.

**Never logged:** the webhook URL and the title or text of a message.

## Uninstall

**Process the queued Teams messages before you deactivate or uninstall the plugin.** They are not
removed.

| Uninstall                  | Effect                                                                                                    |
|:---------------------------|:----------------------------------------------------------------------------------------------------------|
| with `--keep-user-data`    | Channels, privileges and flow actions are kept                                                            |
| without `--keep-user-data` | The channel table, all Teams actions in flows and all channel privileges are removed. Flows and roles stay |

```shell
bin/console plugin:uninstall MuckiTeamsPlugin
```

After an uninstall that removes the data, a queue worker has to run so that Shopware rebuilds the
flows.

## Development

PHPUnit and PHPStan have to be installed in the shop root first:

```shell
composer req --dev phpunit/phpunit:^11.5 phpstan/phpstan
```

Unit tests, in an installation that contains the plugin:

```shell
cd custom/plugins/MuckiTeamsPlugin
../../../vendor/bin/phpunit -c phpunit.unit.xml
```

Integration tests **drop the database given in `TEST_DATABASE_URL`**. Its name must end in `_test`:

```shell
TEST_DATABASE_URL=mysql://user:password@host:3306/muckiteams_test ../../../vendor/bin/phpunit -c phpunit.xml
```

Static analysis and administration tests (Node 24):

```shell
../../../vendor/bin/phpstan analyse -n --no-progress
node --test 'tests/Administration/*.test.mjs'
```

## License

MIT, see [LICENSE](LICENSE).
