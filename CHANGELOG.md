# Changelog

All notable changes to this project will be documented in this file.

### [0.1.0]
### Added
- Teams channels in the administration (Settings → Extensions): create, edit, delete and send a test
  message. The webhook URL is stored encrypted with a key derived from `APP_SECRET` and is never
  returned by the API. New table `muwa_teams_channel` (`Migration1798182000`).
- Flow Builder action "Send Teams message": sends the subject of an email template, optionally with the
  beginning of its plain text, as an adaptive card to a channel.
- Delivery through the message queue with retries after 1, 5, 15 and 60 minutes. The HTTP client
  refuses private networks and does not log the URL.
- Triggers with secret links are blocked; `contextToken` is not available to templates.
- Channels used in flows cannot be deleted.
- Privileges for Teams channels. Activation and update add read access to channels to all roles with
  `flow.viewer`.
- Last delivery per channel in the channel list: result, HTTP status, time of the last attempt and of
  the last success, from flow and test messages. New columns in `muwa_teams_channel`
  (`Migration1798200000`). A new webhook URL resets them.
- Shopware 6.6.10.14+ and 6.7.6+.
