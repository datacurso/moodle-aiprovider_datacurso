# Datacurso AI Provider for Moodle Workplace 4.5

The **Datacurso AI Provider** is the core engine that connects Moodle with the **Datacurso AI services** — unlocking a full ecosystem of smart, AI-powered plugins designed to revolutionize online learning.

This provider serves as the central bridge that powers every Datacurso AI extension, enabling a new generation of intelligent features for teachers, students, and administrators.

In addition, the **Datacurso AI Provider** includes built-in capabilities to display **detailed AI credit usage reports** directly within Moodle.  
Administrators can easily monitor and manage AI service consumption through visual dashboards showing:

- **Number of credits consumed per month**
- **Available credits**
- **Total credits consumed**
- **Credit distribution by service**
- **Daily credit usage trends**

## The Datacurso AI Plugin Suite

Transform Moodle into a **smarter, faster, and more engaging learning platform** with the **Datacurso AI Plugin Suite** — a collection of next-generation tools that bring artificial intelligence directly into your LMS.  
All plugins in this suite are powered by the **Datacurso AI Provider**.

### Explore the Suite

- **[Ranking Activities AI](https://moodle.org/plugins/local_datacurso_ratings)**
  Empower students to rate course activities while AI analyzes feedback and provides deep insights to educators.

- **[Forum AI](https://moodle.org/plugins/local_forum_ai)**  
  Introduce an AI assistant into your forums that contributes to discussions and keeps engagement alive.

- **[Assign AI](https://moodle.org/plugins/local_assign_ai)**  
  Let AI review student submissions, suggest feedback, and support teachers in the grading process.

- **[Share Certificate AI](https://moodle.org/plugins/local_socialcert)**  
  Celebrate achievements automatically! AI generates personalized social media posts when students earn certificates.

- **[Student Life Story AI](https://moodle.org/plugins/report_lifestory)**  
  Gain a complete view of student performance with AI-generated summaries across all enrolled courses.

- **[Course Creation AI](https://moodle.org/plugins/local_coursegen)**  
  Build full Moodle courses in minutes — complete with lessons, activities, and resources — guided by AI.

## Powering Moodle’s Built-In AI Features

Beyond the Datacurso suite, the **AI Provider** also enables Moodle’s **native AI features**, enhancing creativity and productivity across your entire platform:

- **Generate Text** – Create meaningful content from any prompt.  
- **Generate Image** – Produce original images from text descriptions.  
- **Summarize Text** – Quickly generate concise summaries from course content.

## Pre-requisites

1. Tener minimo la version 4.5 de moodle
2. Adquirir un paquete de creditos de AI desde el [shop de DataCurso](https://shop.datacurso.com/index.php?m=tokens_manager) y crear una llave de licencia tal como se indica en la seccion [Obtener llaves de licencia](#obtener-llaves-de-licencia)

## Installing via uploaded ZIP file

1. Log in to your Moodle site as an admin and go to `Site administration > Plugins > Install plugins`.
2. Upload the ZIP file with the plugin code. You should only be prompted to add
   extra details if your plugin type is not automatically detected.
3. Check the plugin validation report and finish the installation.

## Installing manually

The plugin can be also installed by putting the contents of this directory to

```
{your/moodle/dirroot}/ai/provider/datacurso
```

Afterwards, log in to your Moodle site as an admin and go to `Site administration > Notifications` to complete the installation.

Alternatively, you can run

```bash
php admin/cli/upgrade.php
```

to complete the installation from the command line.

## Testing locally (cURL settings)

If you plan to test from a local environment, adjust Moodle’s cURL security settings so the provider and its dependent plugins can make HTTP requests:

1. In the site administration search box, type "curl" and open the page that shows cURL/HTTP security settings.
2. In the first field `cURL blocked hosts list`, remove any registered IP addresses or host entries.
3. In the second field `cURL allowed ports list`, add the port where your local Moodle is running (for example: `8000`).

These Moodle security settings directly affect the Datacurso AI Provider and, therefore, the functionality of any plugins that depend on it.

![cURL settings](./_docs/images/aiprovider_datacurso_curl_settings.png)

## Development settings

For development or staging only, a separate page points the DataCurso AI services client (`ai_services_api`) to another
server, such as a local one, without changing the code. Leave both fields empty in production.

The page is deliberately not linked from the site administration, the navigation or any menu, so customers do not find
it by accident. Open it by typing its URL, `/ai/provider/datacurso/admin/devsettings.php` (for example
`https://your-site/ai/provider/datacurso/admin/devsettings.php`). Only site administrators can use it; managers or other
roles with `moodle/site:config` are refused. Below each field the page shows the URL currently in use for that region
(the development URL, or the production URL when the field is empty). Every change is recorded in the config changes
report (config log).

| Setting | Config name | Used for |
| --- | --- | --- |
| Services URL (development) | `aiprovider_datacurso/devservicesurl` | Sites whose licence belongs to the standard region |
| Services URL, Europe (development) | `aiprovider_datacurso/devservicesurleu` | Sites whose licence belongs to the European region |
| Token manager URL (development) | `aiprovider_datacurso/tokenmanagerurl` | Where the limits of the site are registered (see "Registration of the limits with the services"); empty means the services URL of the region |

Each field accepts an absolute `http://` or `https://` URL, or nothing (an empty field removes the setting). The client picks its base URL in this order:

1. The URL passed to the `ai_services_api` constructor, when a caller passes one.
2. The development URL of the site's region, when it is set.
3. The production URL of the site's region.

The European region never falls back to the standard development URL: a site with a European licence keeps using the
European production URL until "Services URL, Europe (development)" is set, so its data does not leave the European
deployment by accident. Set both fields when a single local server answers for both regions.

The transport rules still apply to the development URL: a plain `http://` URL is refused before any connection unless
`$CFG->aiprovider_datacurso_allow_insecure_transport = true;` is in `config.php` (see "Transport security"). The
settings can also be set from the command line, for example:

```bash
php admin/cli/cfg.php --component=aiprovider_datacurso --name=devservicesurl --set=http://localhost:8002
php admin/cli/cfg.php --component=aiprovider_datacurso --name=devservicesurleu --set=http://localhost:8002
```

## Getting license keys

1. Sign in or create an account on the [shop DataCurso](https://shop.datacurso.com)
2. Go to the **Manage AI Credits** section
   
   ![Manage IA Credits](./_docs/images/aiprovider_datacurso_manage_ia_credits.png)

3. Click on the **BUY MORE CREDITS** button
   
   ![Buy IA Credits](./_docs/images/aiprovider_datacurso_buy_ia_credits.png)
   
4. Select the package of credits you want to acquire
   
   ![Select IA Credits](./_docs/images/aiprovider_datacurso_select_ia_credits.png)

5. Once the credits are acquired, the new balance will be displayed
   
   ![New IA Credits](./_docs/images/aiprovider_datacurso_new_ia_credits.png)

6. To create a license key, we enter the **My Licenses** section and click the **Create License** button
   
   ![Create License](./_docs/images/aiprovider_datacurso_create_license.png)

7. In the confirmation window that appears, click the **Create** button
   
   ![Confirm Create License](./_docs/images/aiprovider_datacurso_confirm_create_license.png)
   
8. Once the license key is created, we can assign credits to use it in moodle. Click the **Assign Credits** button

   ![Assign IA Credits](./_docs/images/aiprovider_datacurso_assign_ia_credits.png)

9.  In the confirmation window that appears, enter the amount of credits you want to assign to the license key and click the **Confirm Assignment** button
   ![Confirm Assign IA Credits](./_docs/images/aiprovider_datacurso_confirm_assign_ia_credits.png)

10. Once the credits are assigned, we can copy the license key to use it in moodle as indicated in the [Plugin Configuration](#plugin-configuration) section
    
    ![Copy License Key](./_docs/images/aiprovider_datacurso_copy_license_key.png)

**Note:** We can create several license keys and assign different amounts of credits to use them in different moodle sites.

## Plugin Configuration

1. Log in to your Moodle site as an admin and go to `Site administration > General > AI > AI Providers`.
   
   ![AI Providers](./_docs/images/aiprovider_datacurso_ai_providers.png)

2. Enable the **Datacurso AI Provider** and click on **Settings**

   ![Enable Datacurso AI Provider](./_docs/images/aiprovider_datacurso_enable_datacurso_ai_provider.png)

3. Enter the following settings:

   - **Link configuration provider of tenant**: Enter the link configuration tenant

   ![Config](./_docs/images/aiprovider_datacurso_config.png)

4. Configure the settings:

   - **License key**: Enter the license key that we copied in the [Obtain License Keys](#obtain-license-keys) section

   ![Config tenant](./_docs/images/aiprovider_datacurso_config_tenant.png)

### ⚠️IMPORTANT: 

This configuration only applies to the tenant in which it is configured. In this example, this provider configuration is applied and saved only in the Company1 tenant.


## Datacurso AI Provider 

In this section we will find global reports and configurations from our provider.

![Config](./_docs/images/aiprovider_datacurso_5_link_section.png)

## Actions

From the same configuration page of the **Datacurso AI Provider**, you can enable and customize the following Moodle AI-powered actions, seamlessly integrated with Moodle’s native capabilities:

- **Generate Text** – Create meaningful content from any prompt.  
- **Generate Image** – Produce original images from text descriptions.  
- **Summarize Text** – Quickly generate concise summaries from course content.

![Actions](./_docs/images/aiprovider_datacurso_actions.png)

> **Image delivery contract.** The AI service returns generated images inline (`b64_json`). If it returns an image URL instead, the plugin only downloads it over `https` from the same host as the AI service endpoint, with a `png`/`jpg`/`jpeg`/`webp` extension, without following redirects and up to 10 MiB; images hosted on a third-party CDN are rejected by design.

## Consumption limits and credits per action

The settings page of each Datacurso plugin (Datacurso plugins list, **Settings** link; `/ai/provider/datacurso/admin/plugin_settings.php?component=<plugin>`)
lets an administrator limit the credits a user can consume in a time window. As in release 1.10.0 of the Moodle 4.5 line the page has
**Enabled**, the credit limit (enable, credits per window, window and credits per action) and, for Share Certificate AI, the request
limit. On Workplace the page edits one scope, shown in a line at the top: a tenant, or the site default that every tenant without
values of its own inherits (the scope selector of the plugins list chooses it). The tenant configuration page keeps the
licence key and the tenant switch of the provider. Each service also declares how many credits each of its actions consumes; the provider sends that value to
the token manager (`X-RateLimit-MaxPerAction`) so it can stop a request that would exceed the limit. It only declares the
consumption of an action: the real charge is still calculated by the token manager.

The first row of the plugins list is the **Datacurso AI Provider** itself, and it acts on the scope shown:

- On the site scope ("Site default" in the scope selector, or a site without tenancy) its switch enables or disables
  the provider for the whole site, the same state as `Site administration > General > AI > AI providers` (it needs
  `moodle/site:config`), and its **Settings** link opens the site credit limit and request limit of the provider's own
  text and image actions.
- On a tenant scope (a tenant administrator, or a site administrator who chose a tenant) its switch is the tenant switch
  of the provider and its **Settings** link opens the tenant configuration page of that tenant (licence key, switch and
  the limit of the provider's own actions). While the provider is disabled for the whole site, the tenant row shows it
  disabled and offers no switch.

The site licence key is set only on the settings page of the provider (`Site administration > General > AI > AI
providers > Datacurso`). On a new site the provider is disabled, like any other AI provider, until an administrator
enables it. On the settings page of a plugin, the fields the plugin adds itself (for example the AI service of Jedomi)
are in a section of their own, "<plugin> settings", after the limits.

Two independent limits exist per plugin. Each applies per user within a time window (minutes, hours or days), and the one
reached first blocks the request:

- **Credit limit.** The credits a user can consume in the window. The token manager counts them after the AI answers.
  Each service also declares how many credits each of its actions consumes; the provider sends that value to the token
  manager (`X-RateLimit-MaxPerAction`) so it can stop a request that would exceed the limit. It only declares the
  consumption of an action: the real charge is still calculated by the token manager. A credit limit of 0 is unlimited.
- **Request limit.** The requests a user can send in the window. It is **on by default for every suite service**, with
  the documented value of the table below, so a site that configured nothing is already protected and nothing errors.
  The **services count it**, in one single counter reserved before the generation starts; Moodle does not count. The
  provider registers the limit of the site, signed, with the token manager (after saving a plugin's settings, after the
  license key changes and by a daily task), and every request it sends is signed (`X-Datacurso-Token`, a JWT of 60
  seconds over the exact request) so the limit cannot be bypassed by calling the services directly. When the limit is
  reached the service answers 429 and the user sees the "try again on" message, in the language and time zone of the
  user. Requests without a user (cron, cli) and the privacy requests (`/privacy/...`) are not limited: a deletion of
  personal data is never blocked.
- **One request at a time.** A user can have only one counted request of a plugin in progress. The service refuses
  another one sent before the first finishes with "You already have a request in progress", before anything runs. It is
  **on by default** and each plugin's settings page has **One request at a time**; only the signed registration of the
  site can turn it off, and only while **Enable request limit** stays ticked. The turn is per user and plugin, so other
  users and other plugins are never blocked.

  | Plugin | Default | What counts |
  |---|---|---|
  | Share Certificate AI (`local_socialcert`) | 5 per hour | each request |
  | Ratings AI (`local_datacurso_ratings`) | 10 per hour | each request |
  | Life story (`report_lifestory`) | 10 per hour | each request |
  | Forum AI (`local_forum_ai`) | 30 per day | each request (automatic answers and grading) |
  | Assignment AI (`local_assign_ai`) | 100 per hour | each request |
  | Tutor AI (`local_dttutor`) | 10 per day | only the start of a conversation |
  | Tutor AI, messages (`local_dttutor_messages`) | 300 per day | each message; counted by the Datacurso service, Moodle only registers the limit |
  | Course Creator AI (`local_coursegen`) | 5 per day | only the start of a course |
  | Course Creator AI, activities (`local_coursegen_activity`) | 20 per hour | only the start of an activity |
  | Smart Rules AI (`local_coursedynamicrules`) | 200 per day | only the start of an activity, per user it is made for |
  | Jedomi (`local_jedomi`) | 100 per day | one question: its follow-up rounds are marked by the plugin and do not count |
  | Moodle AI actions, text and summaries (`aiprovider_datacurso`) | 10 per hour | each request |
  | Moodle AI actions, images (`aiprovider_datacurso_image`) | 3 per hour | each request (an image costs about 26 times a text) |

  The values are the starting point agreed for the suite; they are meant to be tuned per site. Why a limit at all and why
  these units: without any limit, a logged-in user could send as many requests as they wanted (finding
  `SOCIALCERT-SEC-002-RESIDUAL-002` of the MindFree report 5). Flows that need many internal requests (a course, a
  conversation, a question with several rounds) are counted once, when they start, so a limit never cuts a flow in half.

  **Change it.** On the settings page of each plugin (`Reports > Datacurso AI reports`, **Plugins** tab,
  **Settings**), section **Request limit**: change the number and the window. A site can only make a limit stricter than
  the default of the services. Unticking **Enable request limit** does not remove the limit: the services then apply
  their default, one request at a time included. Only Datacurso support can raise or remove a limit. The page always
  shows the value that applies. Until a choice is saved the default applies; a saved choice is never replaced by a later
  default. The same values live in the config names `ratelimit_<service>_requests_enable|limit|window` of
  `aiprovider_datacurso`.

  **The Moodle AI actions** (text, summaries, images) refuse with the same limit message in the response of the action
  (`errorcode` 403 and the text with the retry time). Moodle 4.5 shows its own generic error in the editor and the course
  assistant and ignores that text; the provider cannot change that.

  **Signed headers (signature version 2).** The token in `X-Datacurso-Token` carries `ver` 2 and signs the exact values
  of `X-Service-Id` (claim `svc`) and `X-Follow-Up-Of` (claim `fu`), empty when the header is not sent. A value that
  differs from the signed one is refused. A plugin with its own HTTP client passes them to
  `request_signer::header_lines()`, which returns both header lines; for `local_dttutor`, which adds `X-Service-Id`
  itself, that value is signed without passing it.

  **For plugin developers.** A refusal is a `\aiprovider_datacurso\local\request_limit_exceeded` exception (a
  `moodle_exception` with the error code `error_ratelimit_exceeded`), raised before anything is sent; its `resetat`
  property is the moment (unix time) the user may try again. A plugin whose flow needs several requests marks the ones
  after the first, on its server side only, with `$client->mark_follow_up_of_counted_flow()`; the mark is honoured only
  when the user already has a counted request in the current window. Never derive it from a browser parameter.

  **Telling the moment to try again.** `\aiprovider_datacurso\local\reset_time::format($resetat, $lang, $timezone)` words it relative to now, in the language and time zone of the user and without the year ("today at 9:03 PM", "tomorrow at 8:00 AM", "on Monday 21 December at 8:00 AM"). A plugin that builds its own limit text calls it instead of formatting the date itself.

When both are enabled and they contradict, the settings page warns (saving is still allowed): if the request limit allows
more credits per window than the credit limit, the credit limit applies first once enough credits are spent; if it allows
fewer, the credit limit can never be reached and the request limit always applies first.

Jedomi (`local_jedomi`) has one value per action, 2 credits each by default. The provider tells the action from the
route Jedomi calls, so Jedomi needs no extra parameter:

| Action | Key | Route |
| --- | --- | --- |
| Generate Jedomi chat message | `chat` | `/jedomi/v1/chat/completions` |
| Generate Jedomi voice answer | `speech` | `/jedomi/v1/audio/speech` |
| Transcribe Jedomi audio | `transcription` | `/jedomi/v1/audio/transcriptions` |
| Process a file or image with Jedomi | `file_read` | `/jedomi/v1/files/read` |

Any other Jedomi route (such as `/jedomi/v1/files/extract`, which is not billed) uses the `default` value. A single
value saved before version 1.9.0 (`{"default": N}`), site-wide or for a tenant, keeps applying to every Jedomi action
until the form is saved again.

When the credit limit and the request limit of a plugin contradict, the settings page shows a warning; saving is never blocked.

## Reports Datacurso AI Provider

In this section you can monitor credit usage in detail for each action performed in each plugin of the Datacurso suite, including totals, trends, and distribution by service.

To view the reports, go to `Site administration > Reports > General report Datacurso AI`.

![Report Link](./_docs/images/aiprovider_datacurso_page-general-report.png)

### History Consumption Credits 

Here we can see three sections. The first section shows the credit consumption history for AI usage in plugins that use the Datacurso provider, as well as the predefined AI actions in Moodle.

![History](./_docs/images/aiprovider_datacurso_page-report-history.png)

### Reports grafics

The second section displays information about credit usage through visual graphs.

![Grafics](./_docs/images/aiprovider_datacurso_page-report-grafics-bar-pai.png)
![Grafics day](./_docs/images/aiprovider_datacurso_page-report-grafics-day.png)

### Datacurso List Plugins

The third section shows the list of Datacurso plugins that are compatible with the Datacurso AI provider.

![List plugins](./_docs/images/aiprovider_datacurso_page-report-listplugins.png)

## Privacy and audit

### Audit log of external requests

Every request the plugin sends to a Datacurso service is recorded in the Moodle log as the event
`\aiprovider_datacurso\event\external_request_completed`: requests of the AI services and course service clients
(including uploads and downloads), of the shop client, and of the core AI actions (text, summary, image and the image
download). Each event records the user, the context, the client, the service, the HTTP method, the endpoint path without
its query string, the result (`success`, `failure`, or `refused` when nothing left the site, for example when the service
URL is not HTTPS or the request has no license key), the HTTP status and, on failure, an error code.

The event never records the license key, the headers, the payload or prompt, file names, the response body, the site URL,
the user pseudonym or the transport error text. Path segments that identify a record or a session (numbers, UUIDs, long
hexadecimal strings and long tokens mixing letters and digits) are logged as `{id}`. It is logged in the system context
unless the plugin making the request passes its own with `set_audit_context()` on the client. Logging never breaks a
request.

Only requests sent by the Moodle server are logged. The streams that a browser opens directly to a service, such as the
chat stream whose URL `ai_services_api::get_streaming_url_for_session()` builds, do not pass through the server and are
not in the log.

### Transport security

Every request to a Datacurso service travels over HTTPS with the certificate chain and the host name verified. A
redirect answer is never followed, because it would hand the license key and the content to another host: the request
fails instead. Requests to the AI services give up after 300 seconds, file downloads after 300 seconds and requests to
the shop after 30 seconds; opening the connection may take up to 30 seconds. The privacy routes (`/privacy/erase`,
`/privacy/export`, `/chat/sessions/purge` and `/chat/sessions/export`) give up sooner, after 20 seconds, with 5 seconds to open the connection,
because they run inside user deletions that the data privacy tool makes for many users in one cron run.

Developers who run the services locally over plain HTTP can allow it by adding this line to `config.php`:

```php
$CFG->aiprovider_datacurso_allow_insecure_transport = true;
```

It only allows the `http` scheme; certificates are still verified on HTTPS and redirects are still refused. Never set it
on a production site.

### Registration of the limits with the services

The Datacurso services enforce the request limits, so the limits chosen on this site are registered with the token
manager (`POST /site-config`) in a way it can verify:

- **What is sent.** The site identifier and URL, the request limit of every counter (enabled, limit, window in seconds,
  one request at a time) under the counter names of the service (`local_socialcert`, `local_datacurso_ratings`,
  `report_lifestory`, `local_forum_ai`, `local_assign_ai`, `local_dttutor`, `local_dttutor_messages`, `provider_text`, `provider_image`,
  `local_coursegen_course`, `local_coursegen_activity`, `local_coursedynamicrules`) and the credit limit of the provider.
  No user data is sent.
- **When.** After the settings of a plugin are saved, after the license key changes, and once a day by the scheduled task
  "Send the limits of the site to the Datacurso services". A failure never prevents saving: a notice is shown, the cause
  is kept in the configuration `siteconfig_lasterror` (the time of the last success in `siteconfig_lastsync`), and the
  next save or the daily task try again.
- **Signature.** The site creates a random signing secret of 32 bytes the first time (configuration
  `config_signing_secret`, never logged, exported or printed). The first registration of a license delivers it in the body
  as `signing_secret`; every request, that one included, carries `X-Config-Timestamp`, `X-Config-Nonce` and
  `X-Config-Signature`, the HMAC-SHA256 in hexadecimal of `timestamp + "\n" + nonce + "\n" + "POST" + "\n" + "/site-config" + "\n" + exact body` keyed with the
  64-character hexadecimal secret as UTF-8 text. A new license receives the secret again.
- **Where.** The token manager URL is the one configured in "Token manager URL (development)" only when
  `$CFG->aiprovider_datacurso_allow_insecure_transport = true;` is in `config.php`, because it receives the license key and
  the signing secret; otherwise, or when it is empty, the services URL of the region of the license is used.
- **Conflict.** If the token manager answers 409, the limits of the site are registered under another key. The page of the
  provider settings says so until a registration succeeds; Datacurso support has to reset the registration, and the plugin
  never replaces its secret by itself.

**On Moodle Workplace.** Each tenant uses its own license key when it saved one, else the site license key. Every
license in use is registered with the token manager, with the limits of the tenants that use it, and every request is
signed for the license of the tenant of its user. The token manager keeps one configuration per license and site: when
several tenants share a license, the most restrictive combination of their settings is registered (the limit is on when
any of them has it on, with the lowest limit and the longest window, and one request at a time when any asks for it), so
give a tenant its own license to keep its limits apart. The credit limit of a tenant always travels with its requests, so
the registration of a shared license holds the loosest combination of it and no tenant is tightened by another.

### What the services receive about the site and the user

The requests of the AI services and course service clients carry `site_id`, `userid`, `lang` and `tenant_id`. The
course service also receives `site_url` and the user's `timezone` on its generation routes; the AI services never receive
the timezone, and no privacy route carries either one. The site URL reaches the token manager with the configuration of
the site, so the AI services (and the text and image processors, in `X-Site-Url` next to `X-Site-Id`) send it only while
the site has not registered that configuration for the license of the request: without it a free license could only be
bound by site id.

### How the user pseudonym is computed

The `userid` sent to the services is never the Moodle user id. It is computed in
`classes/local/outbound_privacy.php` as an HMAC-SHA256 of the user id, keyed with a secret of 32 random bytes generated
once per site and stored in the plugin configuration, truncated to 32 hexadecimal characters. The secret is never sent to
any service and is not the `site_id`, so the services cannot recover the user id from the pseudonym, and pseudonyms of
the same person on different sites cannot be matched.

Updating from a release that sent the Moodle user id gives each user a new identifier at the services. The per-user
consumption counters and rate-limit windows start again (the totals of the licence are kept), the consumption recorded
under the old identifier stays in the shop history without a user, and the data the course service stored under the old
identifier is not reached by the Moodle data erasure and export requests.

### Deletion of user data

Inside Moodle, the privacy API of the provider exports and deletes the rows of the user in the local tables
`aiprovider_datacurso_consumption` and `aiprovider_datacurso_reqlimit`. When a Moodle user is deleted, the consumption
records of that user already copied to the local history are unlinked from the account (they are attributed to nobody
and stay in the totals of the site), and the pseudonym of that user is removed from the local cache, so records
synchronised later are not linked to the account either. The erasure in the token manager is queued at that moment.

The provider also erases and exports the data the Datacurso services keep under the user's pseudonym, through
`\aiprovider_datacurso\local\remote_privacy`. Its privacy API calls `erase()` for the user after the local rows are
deleted, and adds the outcome of `export()` to the user's export, under the subfolder "Data kept by the Datacurso
services" of the "Datacurso AI provider" folder, one entry per store. A remote failure never stops the local deletion;
every remote call is recorded with the event `external_request_completed` described above.

| Store | What it keeps per pseudonym | Erase and export | Retention |
| --- | --- | --- | --- |
| Course service (course-ai-v2) | The generation requests of `local_coursegen` and `local_coursedynamicrules` | Automatic. The provider calls `POST /api/v1/privacy/erase` and `POST /api/v1/privacy/export` once per plugin, by site, pseudonym and scope `user`. An erasure is confirmed by a follow-up export that must come back empty. The service runs them only with a valid signature of the site and only reaches data created with the license key of the request. On a site that has not registered its signing secret yet the call is refused: the store reports `sitenotregistered` and stays pending | Purged after 30 days by default |
| AI services (plugins-ai) | The AI tutor chat sessions | Erase automatic: the provider calls `POST /chat/sessions/purge` for the user on this site, and confirms it with a second purge that must find no session. The AI tutor (`local_dttutor`) also calls it from its own privacy API. Export automatic: `POST /chat/sessions/export` returns the conversations opened with the license key of the request, and only counts the others. Services without that route leave the export `unsupported`. The same conversations are also in the export of the AI tutor, so a data export can hold them twice | 7 days from the last use of the session |
| Token manager | The credit and request limit counters and the consumption records (see below) | Automatic. The provider calls `POST /privacy/erase` and `POST /privacy/export` of the AI services, which forward them to the token manager, with the body `{site_id, userid, scope: "user", account_deleted}` signed for that pseudonym. An erasure is confirmed by a follow-up export that may only hold the records declared retained | See below |
| Shop | The credit consumption ledger (service, action, credits, balance and date) | Through the token manager, where the shop supports it (off by default in the service); otherwise requested from Datacurso support with the pseudonym | While the license exists |

The course service is reached at the same URL the generation requests use: the one configured in the development
settings of Course Creator AI (`local_coursegen`) when there is one, and the public service otherwise.

Nothing is sent when the site has no pseudonym secret (it never sent a pseudonym, so every store reports `nothing` and
the secret is not created), when the provider is disabled or when there is no license key (the stores report
`skipped`). The requests follow the transport rules above and do not carry the credit limit headers, so the services
do not check the credit limit of the user on them. The AI services still check the license before the purge: a license without
balance or with an inactive subscription is refused there, and the store then reports `failed`.

**Retry.** When a store of an erasure ends `failed` or `skipped`, or a course service store still holds files of the
user (`files_failed` above 0), the adhoc task
`\aiprovider_datacurso\task\erase_remote_privacy_task` is queued with the pseudonym, the Moodle user id, the pending
stores and the account flag, and Moodle retries it with an increasing delay, up to 18 attempts (a little over seven days).
Site administrators are notified when the erasure is given up. After the last one the
task ends (the pseudonym goes with it) and the event `remote_privacy_incomplete` is logged with `final = 1`. The status
check "Remote erasures pending" (`Site administration > Reports > System status`) counts the tasks still waiting.

**Deleted accounts.** Deleting a Moodle user, with or without a data request, also queues an erasure of the course
service, the AI tutor chat sessions and the token manager (with the shop), with `account_deleted: true`,
so that the counters of a window still open are erased too. While the account exists they are retained until their
window ends, so that erasing never gives a new quota.

**Older services.** A service without the token manager routes answers 404 or 405: the token manager and the shop are
reported `unsupported`, with the pseudonym to quote to Datacurso support.

When a service does not answer (no connection, timeout) or answers with a server error (5xx), the provider stops calling
that service for the rest of the PHP process (one cron run, one web request): its stores report `skipped` with the error
`servicedown`, so a dead service does not stall the deletion of every other user. A refusal (4xx, such as a license
not allowed) does not stop the calls.

The data request still completes when a store was not handled, so check the logs: whenever a store that the provider
can reach failed, was skipped or its erasure is unconfirmed, the event "Remote erasure or export of user data
incomplete" (`\aiprovider_datacurso\event\remote_privacy_incomplete`) is logged in the system context (`Site
administration > Reports > Logs`, filter by "Other" and the event name). Its related user is the Moodle user id, and its
data lists, per store, only the status, the error code and the confirmation, never the pseudonym or any answer, plus
the retry attempt and whether it was the last one. A store that is `unsupported` does not trigger it alone. To follow up, fix the cause (the
error code says which: `servicedown`, `providerdisabled`, `invalidlicensekey`, `license_not_allowed`...) and run a new
delete data request for the user, which is safe to repeat; if the user is already gone, or the store keeps failing, get
the pseudonym with `cli/pseudonym.php --userid=<related user id>` and send it to Datacurso support.

Other plugins of the suite can call the same operation from their own privacy API:

```php
$result = \core\di::get(\aiprovider_datacurso\local\remote_privacy::class)->erase($userid);
foreach ($result->get_stores() as $store => $outcome) {
    // $outcome['status']: erased, exported, nothing, unsupported, failed or skipped.
    // $outcome['detail']: counts erased, exported data, or the support route and the pseudonym.
    // $outcome['error']: error code of a failed or skipped store.
    // $outcome['confirmation']: confirmed or unconfirmed for an erasure, else null.
}
$incomplete = $result->has_failures(); // A store failed, was skipped or is unconfirmed.
```

`export($userid)` returns the same structure, read-only. Neither method throws.

The other routes of the AI services do not store the data they receive.

Smart Rules AI (`local_coursedynamicrules`) requests leave out the site URL and the timezone too; which other
requests carry them is described under "What the services receive about the site and the user".

The pseudonym of a user is deterministic and the site secret is never rotated, so the site can always recompute it,
even after the user is deleted, and give Datacurso the exact value for a manual erasure or export request. There are
two ways to get it:

- **Privacy export.** The data export of a user (`Site administration > Users > Privacy and policies > Data requests`)
  includes the pseudonym in the metadata of the "Datacurso AI provider" folder, with a note saying to quote it to
  Datacurso support for data a service could not handle automatically. Once the site has its pseudonym secret, every user's export includes the pseudonym, even when no
  local row of the user is left, because the remote stores may still hold data under it.
- **Command line.** For any user id, including a deleted user, an administrator can run:

  ```bash
  php ai/provider/datacurso/cli/pseudonym.php --userid=42
  ```

  It prints the 32-character pseudonym. It works from the id alone, with no user record needed.

Neither path creates the pseudonym secret. A site without one has never sent a pseudonym to the services: the export
then has no pseudonym, and the command line script says so and exits with an error. Ledger rows written by versions
earlier than 1.6.0 hold the Moodle user id instead of the pseudonym.

### What the token manager service keeps per user

The request limit is counted by the services, not by Moodle. The table `aiprovider_datacurso_reqlimit` of earlier
versions (user, service, start of the window, number of requests and time of the last change) is no longer written; the
privacy API still exports and deletes its rows until the table is dropped in the next release.

The token manager service applies the per-user consumption and request limits and reports consumption to the shop.
Moodle only calls it for the configuration of the site and, through the AI services, for the privacy routes: the rest
it receives from the AI services (the user pseudonym, the `site_id`, the service and the `X-RateLimit-*` values). It
keeps:

- The credit limit counter (MongoDB collection `ratelimit`) per license, site, user pseudonym and service: the start of
  the window, the credits used and the time of the last update. It expires shortly after its window ends. The license
  is stored as a digest of the license key, not the key itself.
- The request limit counter per license, site, user pseudonym and counter. It expires shortly after its window ends.
- For requests that carry a request id (Jedomi), a consumption record with the service, the models, the usage, the
  action, the costs, the `site_id` and the user pseudonym. The pseudonym is removed after 90 days and the record is
  deleted at 400 days (both configurable in the service); records not yet reconciled with billing are kept until they
  are.
- A request log with only the requests whose signature is not valid (missing, unregistered site, invalid, not matching,
  expired or replayed), accepted or refused, among those the request limit counts or that carry a signature. It is kept
  for 90 days. Requests with a valid signature are only counted per site, counter and hour, without personal data.

For each request it forwards the user pseudonym, the action, the service, the credits and the cost detail to the
consumption API of the shop. The privacy metadata of the provider declares these fields as the external location
`datacurso_token_manager`.

### Credit limit coverage

The per-user credit limit travels to the services as the headers `X-RateLimit-Enable`, `X-RateLimit-Limit`,
`X-RateLimit-WindowSeconds` and `X-RateLimit-MaxPerAction`, only while the limit of the service is enabled with a limit
and a window above zero. The service is resolved from the request path by `ratelimiter::resolve_service_for_path()`.

The headers are sent by:

- Every request, upload and raw request of the AI services and course service clients that goes through
  `datacurso_api_base` on a path mapped to a service.
- The core AI actions (text, summary and image generation, under `/provider/`).

They are not sent by:

- File downloads (`datacurso_api_base::download_file()`).
- The download of a generated image by the image processor.
- The chat stream that the browser opens directly to the AI services.
- Requests of the AI services client on paths with no mapped service, such as `/cv/` and `/jobmatch/`.
- The privacy routes `/privacy/erase`, `/privacy/export`, `/chat/sessions/purge` and `/chat/sessions/export`, so an erasure or export is never
  refused because the user used up a limit. They are not counted by the request limit either.

On Moodle Workplace a privacy erasure or export of a user is sent with the license of the user's tenant and with every
other license of the site, because a user may have been moved between tenants.

### Retention and location

- The course service keeps its logs for 30 days, without the user, the email, the license key or the texts. The AI
  services and the token manager write log lines with the user pseudonym, the site and the consumption. How long those
  lines are kept depends on the deployment and is not set by this plugin.
- In the token manager the limit counters expire after their window, the consumption detail keeps the pseudonym for 90
  days and is deleted at 400 days, and the log of requests without a valid signature is kept for 90 days. The ledger of
  the shop is kept while the license exists.
- The course service purges the generation requests after 30 days by default.
- The AI tutor chat sessions expire 7 days after their last use.
- The assignment grading service processes submissions in memory and does not store them.
- The services hand the text of the requests to the language model of a third party: the AI services use Google
  Gemini (paid mode) or OpenAI, and the course service uses DeepInfra by default (DeepSeek and Qwen models) or Google
  Gemini. How long each model provider keeps the data and where it processes it is set by its own terms and by the
  deployment of the services; this plugin does not verify it.
- The license decides whether a site uses the European Union address of the services. The country and the cloud region
  where each service and its databases run are set by the deployment and are not verified by this plugin.

## License ##

2025 Data Curso LLC <https://datacurso.com>

This program is free software: you can redistribute it and/or modify it under
the terms of the GNU General Public License as published by the Free Software
Foundation, either version 3 of the License, or (at your option) any later
version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE.  See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with
this program.  If not, see <https://www.gnu.org/licenses/>.
