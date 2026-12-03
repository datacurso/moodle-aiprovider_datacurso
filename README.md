# Datacurso AI Provider for Moodle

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

These are site-wide settings (plugin config), not settings of the provider instance: they apply to every
`ai_services_api` client of the site, whichever provider instance holds the license key.

| Setting | Config name | Used for |
| --- | --- | --- |
| Services URL (development) | `aiprovider_datacurso/devservicesurl` | Sites whose licence belongs to the standard region |
| Services URL, Europe (development) | `aiprovider_datacurso/devservicesurleu` | Sites whose licence belongs to the European region |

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

2. Click **Create new provider instance**

   ![Providers list](./_docs/images/aiprovider_datacurso_5_page-providers.png)

3. Configure the settings to create instance:
   - **License key**: Enter the license key that we copied in the [Obtain License Keys](#obtain-license-keys) section

   ![Config](./_docs/images/aiprovider_datacurso_5_page-provider-create-form-datacurso.png)

4. Enable instance :

   ![Config](./_docs/images/aiprovider_datacurso_5_page-providers-register.png)

> **⚠️ Important:** Only one instance should be created with this provider for proper use.


## Datacurso AI Provider 

In this section we will find global reports and configurations from our provider.

To view the reports, go to `Site administration > Reports > General report Datacurso AI`.

![Config](./_docs/images/aiprovider_datacurso_5_link_section.png)

## Rate limits and credits per action

The limits of each Datacurso plugin are edited on its own settings page: open
`Site administration > Reports > General report Datacurso AI`, go to the **plugins list** tab and use the **Settings**
link of the plugin (`/ai/provider/datacurso/admin/plugin_settings.php?component=<plugin>`). The page has the
**Enabled** switch, the **credit limit** (enable, credits per window, window and estimated credits per action) and, only
for Share Certificate AI, the **request limit**. The values are validated on the server and kept in the configuration of
the enabled Datacurso provider instance, so the limiter and the consumer plugins read them from there; the provider
instance form (`Site administration > General > AI > AI Providers > Datacurso AI Provider`) keeps only the license key,
and points to the plugins list and to the settings page of the provider. Saving the instance form keeps every saved
limit (the plugins' and the provider's), which travel in hidden fields of the form. The **Configuration** tab of the
report has no form: it shows whether the provider is enabled and opens the provider instance in a new browser tab.
There are no per-user token limits and no per-service user allowlist: access control is handled entirely by Moodle
permissions, and consumption limits are enforced centrally by the Datacurso service against the values saved there.
Without an enabled provider instance the limits cannot be saved (the page says so and only "Enabled" can be saved).

The first row of the **plugins list** tab is the **Datacurso AI Provider** itself. Its switch enables or disables the
provider instance, the same state as `Site administration > General > AI > AI Providers` (it also needs
`moodle/site:config`; disabling it disables every enabled Datacurso instance), and its **Settings** link opens its own
settings page (`/ai/provider/datacurso/admin/plugin_settings.php?component=aiprovider_datacurso`, `manageconfig`), as on
the Moodle 4.5 line. That page holds only the **credit limit** of the provider's own text and image actions (no
"Enabled", no request limit); the license key stays in the provider instance form, which the page links to (it needs
`moodle/site:config`) and which returns to the page after saving. While the site has no Datacurso instance the row has
no switch, and without an enabled instance the settings page shows a link to the AI providers page instead of the form.

On the settings page of a plugin, the fields the plugin adds itself (for example the AI service of Jedomi) are in a
section of their own, "<plugin> settings", after the limits.

Each service declares how many credits each of its actions consumes; the provider sends that value to the token manager
(`X-RateLimit-MaxPerAction`) so it can stop a request that would exceed the limit. It only declares the consumption of
an action: the real charge is still calculated by the token manager.

Jedomi (`local_jedomi`) has one value per action, 2 credits each by default, stored in the provider instance as
`ratelimit_local_jedomi_credit_{key}`. The provider tells the action from the route Jedomi calls, so Jedomi needs no
extra parameter:

| Action | Key | Route |
| --- | --- | --- |
| Generate Jedomi chat message | `chat` | `/jedomi/v1/chat/completions` |
| Generate Jedomi voice answer | `speech` | `/jedomi/v1/audio/speech` |
| Transcribe Jedomi audio | `transcription` | `/jedomi/v1/audio/transcriptions` |
| Process a file or image with Jedomi | `file_read` | `/jedomi/v1/files/read` |

Any other Jedomi route (such as `/jedomi/v1/files/extract`, which is not billed) uses the `default` value. A single
value saved before version 2.3.0 (`ratelimit_local_jedomi_credit_default`) keeps applying to every Jedomi action, and
prefills every Jedomi action of its settings page, until the page is saved again.

### Request limit

The credit limit is counted by the Datacurso service after the AI answers, so a user who sends many requests at the same
time can exceed it. For Share Certificate AI (`local_socialcert`) its settings page has a second, independent
limit below the credit limit: the **request limit** (off by default; requests per window, 10 by default and at least 1, and
a window in minutes, hours or days). Moodle counts it before each request is sent, under a lock, so simultaneous
requests of one user cannot exceed it. Every request counts, even one that later fails, and a refused request is not
sent: it fails with the same "rate limit exceeded, try again on ..." error the service gives. The counters are kept in
the table `aiprovider_datacurso_reqlimit` (declared, exported and deleted by the Privacy API) and never leave Moodle.
Requests without a user (cli, cron) and the other services are not limited.

## Actions

From the same configuration page of the **Datacurso AI Provider**, you can enable and customize the following Moodle AI-powered actions, seamlessly integrated with Moodle’s native capabilities:

- **Generate Text** – Create meaningful content from any prompt.  
- **Generate Image** – Produce original images from text descriptions.  
- **Summarize Text** – Quickly generate concise summaries from course content.

![Actions](./_docs/images/aiprovider_datacurso_actions.png)

> **Image delivery contract.** The AI service returns generated images inline (`b64_json`). If it returns an image URL instead, the plugin only downloads it over `https` from the same host as the AI service endpoint, with a `png`/`jpg`/`jpeg`/`webp` extension, without following redirects and up to 10 MiB; images hosted on a third-party CDN are rejected by design.

### History Consumption Credits 

Here we can see three sections. The first section shows the credit consumption history for AI usage in plugins that use the Datacurso provider, as well as the predefined AI actions in Moodle.

![History](./_docs/images/aiprovider_datacurso_5_page-report-history.png)

### Reports grafics

The second section displays information about credit usage through visual graphs.

![Grafics](./_docs/images/aiprovider_datacurso_5_page-report-grafics-bar-pai.png)
![Grafics day](./_docs/images/aiprovider_datacurso_5_page-report-grafics-day.png)

### Datacurso List Plugins

The third section shows the list of Datacurso plugins that are compatible with the Datacurso AI provider.

![List plugins](./_docs/images/aiprovider_datacurso_5_page-report-listplugins.png)

## Privacy and audit

### Audit log of external requests

Every request the plugin sends to a Datacurso service is recorded in the Moodle log as the event
`\aiprovider_datacurso\event\external_request_completed`: requests of the AI services and course service clients
(including uploads and downloads), of the shop client, and of the core AI actions (text, summary, image and the image
download). Each event records the user, the context, the client, the service, the HTTP method, the endpoint path without
its query string, the result (`success`, `failure`, or `refused` when nothing left the site, for example when the service
URL is not HTTPS or the request has no license key), the HTTP status and, on failure, an error code. A client cannot be
built without an enabled provider instance that holds a license key (`instance_disabled` or `licensekey_missing`); that
refusal happens before there is any request, so it is not logged.

The event never records the license key, the headers, the payload or prompt, file names, the response body, the site URL,
the user pseudonym sent to the service or the transport error text. Path segments that identify a record or a session (numbers,
UUIDs, long hexadecimal strings and long tokens mixing letters and digits) are logged as `{id}`. It is logged in the
system context unless the plugin making the request passes its own with `set_audit_context()` on the client; only the
user named there is recorded as the related user. Logging never breaks a request.

Only requests sent by the Moodle server are logged. The streams that a browser opens directly to a service, such as the
chat stream whose URL `ai_services_api::get_streaming_url_for_session()` builds, do not pass through the server and are
not in the log.

### Transport security

Every request to a Datacurso service travels over HTTPS with the certificate chain and the host name verified. A
redirect answer is never followed, because it would hand the license key and the content to another host: the request
fails instead. Requests to the AI services give up after 300 seconds, file downloads after 300 seconds and requests to
the shop after 30 seconds; opening the connection may take up to 30 seconds.

Developers who run the services locally over plain HTTP can allow it by adding this line to `config.php`:

```php
$CFG->aiprovider_datacurso_allow_insecure_transport = true;
```

It only allows the `http` scheme; certificates are still verified on HTTPS and redirects are still refused. Never set it
on a production site.

### What the services receive about the site and the user

The requests of the AI services and course service clients carry `site_id`, `site_url`, `userid` and `lang`. The course
service also receives the user's `timezone`; the AI services receive it only on the CV and job matching routes, which use
it.

### How the user pseudonym is computed

The `userid` sent to the services is never the Moodle user id. It is computed in
`classes/local/outbound_privacy.php` as an HMAC-SHA256 of the user id, keyed with a secret of 32 random bytes generated
once per site and stored in the plugin configuration, truncated to 32 hexadecimal characters. The secret is never sent to
any service and is not the `site_id`, so the services cannot recover the user id from the pseudonym, and pseudonyms of
the same person on different sites cannot be matched.

When updating from 2.2.1 or earlier, the services receive a new identifier for each user, so the per-user consumption
counters start again (the totals of the licence are kept) and the data that the course service stored before under the
old identifier is not reached by the erasure and export of Moodle's Privacy API.

### Deletion of user data

When a Moodle user is deleted, the consumption records of that user already copied to the local history are unlinked
from the account (they are attributed to nobody and stay in the totals of the site), and the pseudonym of that user is
removed from the local cache, so records synchronised later are not linked to the account either. The course service is
the only Datacurso service that stores data per user (generation requests with the pseudonym, consumption and the
conversation state). It offers an erase operation by site, pseudonym and plugin, for the plugins that send it data to
invoke from their Privacy API. The other services do not store the data they receive.

### What the token manager service keeps per user

The token manager service, which applies the per-user consumption limits and reports consumption to the shop, keeps one
record per license key, site, user pseudonym and service, with the start of the current window, the credits used in it and the
time of the last update. Records are written only while a consumption limit is enabled for the service, and they are
kept while the license exists.

### Retention and location

- The request logs of the services are ephemeral: they are deleted every time the services are updated.
- Token consumption is kept while the license exists.
- The assignment grading service processes submissions in memory and does not store them.
- The language models are used in paid mode (Gemini API): the model provider does not use the data for training and
  keeps logs for about 55 days for abuse detection and legal compliance.
- The services for the European Union are hosted in Frankfurt (AWS `eu-central-1`).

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
