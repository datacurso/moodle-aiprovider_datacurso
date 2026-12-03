## [2.5.0] - 2026-12-02

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.3**.

**Upgrade note:** This line goes from 2.2.3 to 2.5.0: it gains releases 2.3.0 and 2.4.0 of the Moodle 5.0 line (listed below) and the plugins list changes of release 1.10.1 of `MOODLE_405_STABLE`. The upgrade creates the table `aiprovider_datacurso_reqlimit` (step 2026113000); the request limit is off by default, so no site changes behavior when it upgrades. The version (2026120201) is above the Moodle 4.5 build (2026120200), as the Moodle plugins directory requires.

### Added
- **From 2.3.0 and 2.4.0 of the Moodle 5.0 line**
  `request_raw()` for answers that are not JSON (Jedomi audio), the labels of every billed Jedomi action, the hidden development URLs page (`admin/devsettings.php`), credits per action for each Jedomi action, the per-user request limit for Share Certificate AI (`request_limiter`, table `aiprovider_datacurso_reqlimit`), the settings page of every suite plugin with its credit limit (`admin/plugin_settings.php`), the Configuration tab of the reports and the move of the plugin limits out of the provider instance form. The license refusal messages of 2.2.3 (`site_not_allowed`, `subscription_inactive`) are kept. See the 2.4.0 and 2.3.0 entries below
- **The provider is the first row of the plugins list**
  As on the 4.5 line (1.10.1), the plugins tab (`admin/report_sections.php?tab=pluginslist`) now starts with the Datacurso AI Provider itself, always shown as installed. On Moodle 5 its state is the one of its provider instances: it is enabled when an enabled Datacurso instance exists. Its switch uses the existing `aiprovider_datacurso_set_plugin_enabled` web service, which accepts the component `aiprovider_datacurso` and, for it alone, also requires `moodle/site:config` and goes through the core AI manager (`enable_provider_instance()` on the first Datacurso instance, `disable_provider_instance()` on every enabled one), as `core_ai\external\set_provider_status` does; the provider is never stored as a suite plugin state. Its **Settings** link opens the settings page of the provider (see "The provider has its own settings page" below). Without a Datacurso instance the row has no switch and the web service refuses with the new `provider_noinstance` message. New class `\aiprovider_datacurso\local\provider_settings` and `plugin_list_page::create()`; new strings `plugindesc_provider` and `provider_noinstance` in all the plugin's languages. Backed by `plugin_list_page_test::test_the_provider_is_the_first_row` and `test_the_provider_row_follows_its_instance`, `set_plugin_enabled_test` (provider tests) and the Behat scenarios of `plugins_list.feature` and `access_control.feature`

### Changed
- **The provider has its own settings page, with only its credit limit**
  As on the 4.5 line, the **Settings** link of the provider row in the plugins list now opens `admin/plugin_settings.php?component=aiprovider_datacurso` (`provider_settings::get_settings_url()`) instead of the provider instance form, and that page no longer redirects. It needs `manageconfig`, like the page of every suite plugin, and shows only the credit limit of the provider's own text and image actions (enable, credits per window, window and credits per action for `text` and `image`): no "Enabled", no request limit, no extension, no license key. Values are prefilled from the enabled instance config and the catalogue, validated on the server and saved with `limit_settings::save_credit_settings('aiprovider_datacurso', ...)`, which merges `ratelimit_aiprovider_datacurso_*` into the instance config and keeps the license key and every other key. Without an enabled Datacurso instance the page shows a warning with a link to the AI providers page and no form. The license key stays in the instance form, linked from the page (new `provider_settings::get_instance_url()`, which returns to the provider settings page) and from the Configuration tab. Backed by `plugin_settings_form_test` (provider tests), `provider_settings_test`, `plugin_list_page_test` and the Behat scenarios of `plugins_list.feature`, `configuration.feature` and `access_control.feature`
- **The provider instance form keeps only the license key**
  The credit limit of the provider's own actions left the instance form (Site administration > AI > AI providers > Datacurso), which keeps only the license key and the note that points to the plugins list, where the provider is the first row. The saved `ratelimit_aiprovider_datacurso_*` keys now travel in hidden fields of the form, as the limits of the suite plugins already did (`hook_listener::add_preserved_limit_fields()`), so saving the form to change the license key does not erase the provider limit. New strings `pluginsettings_provider_licensekey` and `pluginsettings_provider_noinstance`; `ratelimits_moved_desc`, `plugindesc_provider` and `config_provider_desc` updated; `providerlimits_heading` removed, in all the plugin's languages. Backed by `hook_listener_test::test_saving_the_instance_form_keeps_the_provider_limit` and `test_saved_limits_are_kept_in_hidden_fields`

### Fixed
- **Plugin specific fields have their own section**
  On the settings page of a plugin, the fields of its settings extension (for example those of Jedomi) were shown inside the last limit section. They now have their own expanded section, "<plugin> settings", after the limits. New string `pluginsettings_extension_heading` in all the plugin's languages. Backed by `plugin_settings_form_test::test_extension_fields_live_under_their_own_header`

## [2.4.0] - 2026-11-30

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.3**.

**Upgrade note:** The upgrade creates the table `aiprovider_datacurso_reqlimit`. The request limit is off by default, so no site changes behavior when it upgrades.

**Brings release 1.10.0 of `MOODLE_405_STABLE` to Moodle 5.0 - 5.3**, adapted to the provider instance form that Moodle 5 uses for the provider settings.

### Added
- **Per-user request limit, enforced inside Moodle before the request is sent (Mindfree SOCIALCERT-SEC-002-RESIDUAL-001)**
  The credit limit is counted by the Datacurso service after the AI answers, so a user who sent many requests at the same time could exceed it (with a limit of 1, ten simultaneous requests all passed). Share Certificate AI (`local_socialcert`) now also has a request limit, off by default (the engine is generic, but only the services in `request_limiter::SUPPORTED_SERVICES` offer and enforce it; today only that one). New class `\aiprovider_datacurso\local\request_limiter` counts each request of a user and service before it leaves Moodle, in the single place of each outbound path (`datacurso_api_base::dispatch()` for the plugins, including `request_raw()`, and `abstract_processor::query_ai_api()` for the core AI actions). The counter of a user and service is read and updated under a Moodle lock (`\core\lock\lock_config::get_lock_factory('aiprovider_datacurso')`), so parallel requests cannot overtake it; if the lock cannot be obtained the request is refused (fail closed). A request that is refused is not sent and reaches the caller as the same "rate limit exceeded, try again on <date>" error the service gives (`moodle_exception` `error_ratelimit_exceeded` for the plugins, errorcode 403 for the core actions), with the end of the window as the date. The count is taken before sending, so a request that later fails still counts. Requests without a user (cli, cron), to a path no service claims and to a service that does not support the limit are not limited. On Moodle 5 the user a consumer plugin names in the request, by Moodle id or by the pseudonym it derived, is mapped back to the local user, so the counters are kept per local user. New table `aiprovider_datacurso_reqlimit` (userid, service, windowstart, requests, timemodified; unique index on userid and service), identical to the 4.5 line, with its upgrade step, and its declaration, export and deletion in the Privacy API. The request limit stays in Moodle: it is not sent to the services. Backed by `request_limiter_test`, `limit_settings_test`, `request_limit_enforcement_test`, `privacy_reqlimit_test`, `hook_listener_test` and `upgrade_plugin_settings_test`
- **Settings page of every suite plugin, with its credit limit and, for Share Certificate AI, its request limit**
  As on the 4.5 line (1.10.0), the **Settings** column of the plugins list now offers a link for every installed suite plugin, to `/ai/provider/datacurso/admin/plugin_settings.php?component=<plugin>`. The page has "Enabled", the credit limit section ("Enable rate limit", "Credit limit per window", "Time window" and "Credits per action") and, only for `local_socialcert`, the request limit section ("Enable request limit", "Requests per window" and "Request window"; 10 by default, at least 1, minutes, hours or days) with the same warning when the two limits contradict (new class `\aiprovider_datacurso\local\limit_consistency`, shown after saving). Fields, labels and validation are those of 4.5, and the numbers are validated on the server (credit limit and credits per action 0 or more, windows and request limit 1 or more), which the core instance form could not do. Access needs the `manageconfig` capability (new `plugin_settings::can_manage()` and `require_manage_capability()`). The values stay where this line already kept them: the config of the enabled Datacurso provider instance (`ratelimit_{service}_enable|limit|window_value|window_unit|credit_{action}` and `ratelimit_{service}_requests_*`), so the limiter, the headers sent to the services, existing sites and Share Certificate AI (`provider_limit` reads the instance config) keep working with no upgrade step; `\aiprovider_datacurso\local\limit_settings` gains `get_credit_settings()`, `save_credit_settings()` and `save_request_settings()`, which merge into the instance config and keep the license key. A credit window saved in seconds, months or years by the old instance form is shown in minutes or days. Without an enabled provider instance the limits cannot be kept, so the page shows a warning with a link to AI providers and only "Enabled" is saved. New strings `pluginsettings_creditlimit_*`, `pluginsettings_noinstance`, `error_positivevalue` and `limitconflict_*` in all the plugin's languages. Backed by `plugin_settings_form_test`, `limit_settings_test`, `limit_consistency_test`, `plugin_settings_test` and `plugin_list_page_test`
- **Configuration tab in the provider reports**
  New fourth tab of the reports page (only for users with `manageconfig`), as on the 4.5 line: it has no form. It tells whether the Datacurso AI provider is enabled (a warning with a link to Site administration > AI > AI providers when it is not) and has a button that opens the provider instance in a new browser tab (the AI providers page when the site has no instance yet). It replaces the former "Provider configuration" tab, which left the page for the instance form. New class `\aiprovider_datacurso\output\config_page`, template `config_page` and strings `config_*` and `link_config`. Backed by `config_page_test`

### Changed
- **The limits of the suite plugins left the provider instance form**
  The instance form (Site administration > AI > AI providers > Datacurso) keeps the license key and the limit of the provider's own text and image actions, and has a short note that points to the plugins list for the limits of each plugin, so they are edited in one place. The saved limits of the plugins travel in hidden fields of the form, because `ai/configure.php` stores exactly the submitted fields: saving the form to change the license key does not erase them. New strings `ratelimits_heading`, `ratelimits_moved_desc` and `providerlimits_heading`; `link_provider_config` is removed. Backed by `hook_listener_test`

## [2.3.0] - 2026-11-23

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.3**.

**Note for this line:** the privacy changes released on the Moodle 5.0 line with this version (user pseudonym, AIP-PRIV-001-R1 and AIP-PRIV-002) reached this line earlier, as 2.2.2 (see below), so only the other changes of 2.3.0 are listed here.

### Added
- **`request_raw()` returns the body of an answer without decoding it**
  The new public method `datacurso_api_base::request_raw(string $method, string $path, array $body = []): string` (available on `ai_services_api` and `ai_course_api`) sends exactly the request `request()` sends: the same headers (license, plugin, `X-RateLimit-*` with the look-ahead credits of the service), the same `site_id`, `userid` (the user pseudonym), `lang`, `site_url` and, where it applies, `timezone`, the same checks before sending (license key, HTTPS), the same timeouts and the same audit event. Error answers (403 credit, rate limit and license, 426 update required, any status from 400, redirects, empty answers and transport errors) raise the same exceptions as `request()`; only the body of a successful answer is returned unchanged instead of being decoded as JSON, so routes that answer audio or other binary content, such as `POST /jedomi/v1/audio/speech` (audio/mpeg), no longer fail with `jsondecodeerror`. `request()` and `request_raw()` share one implementation; only the JSON decoding of a successful answer differs. Backed by `request_raw_test::test_binary_body_of_a_successful_answer_is_returned_unchanged`, `test_json_body_of_a_successful_answer_is_returned_undecoded`, `test_request_is_identical_to_a_json_request`, `test_error_answers_raise_like_a_json_request` and `test_refused_request_never_reaches_the_service`
- **The consumption history names every billed Jedomi action**
  The Jedomi rows of the consumption history and report showed the route instead of a name for everything but the chat. `/jedomi/v1/audio/speech` (one row per sentence of a Jedomi answer read aloud) is now "Generate Jedomi voice answer", `/jedomi/v1/audio/transcriptions` "Transcribe Jedomi audio" and `/jedomi/v1/files/read` (files and images read by the vision model) "Process a file or image with Jedomi", in the history, the action filter, the report builder source and the `get_actions` web service. `/jedomi/v1/files/extract` is not billed, so it never appears in the history. New strings `generate_jedomi_speech`, `transcribe_jedomi_audio` and `read_jedomi_file` in all the plugin's languages. Backed by `provider_test::test_get_actions_labels_every_billed_jedomi_route` and `consumption_service_test::test_jedomi_action_rows_resolve_to_their_labels`
- **Development settings for the AI services URLs**
  A new page, `/ai/provider/datacurso/admin/devsettings.php` ("Development settings"), holds two optional site-wide URL settings, `devservicesurl` ("Services URL (development)") and `devservicesurleu` ("Services URL, Europe (development)"), for development or staging sites only. The page is deliberately not linked from the site administration, the navigation or any menu (it is reached only by typing its URL) and only site administrators can use it; a manager with `moodle/site:config` is refused. It shows the URL currently in use for each region, and saving records every change in the config log; an empty field removes the setting. `ai_services_api` now uses, in this order, the URL passed to its constructor, the development URL of the site's region, and the production URL of that region (new public `ai_services_api::configured_base_url(bool $eu)`), so every plugin that builds `new ai_services_api()` follows the setting and a developer's local URL no longer has to be written into the code. A site with a European licence only uses `devservicesurleu`; it never falls back to `devservicesurl`. The fields accept an absolute `http://` or `https://` URL or nothing (form `\aiprovider_datacurso\form\devsettings_form`), and the transport policy still applies to them: plain HTTP is refused unless `$CFG->aiprovider_datacurso_allow_insecure_transport` is set. New strings `devsettings`, `devsettings_desc`, `devsettings_effectiveurl`, `devsettings_saved`, `devservicesurl`, `devservicesurl_desc`, `devservicesurleu`, `devservicesurleu_desc` and `devservicesurl_invalid` in all the plugin's languages; README section "Development settings". Backed by `ai_services_api_test` and `devsettings_form_test`

### Changed
- **Jedomi has a credits-per-action value for each of its actions**
  Jedomi counted every call as its single `default` action (2 credits). Its credits-per-action catalog now lists the four billed actions, each with its own field in the provider instance form (`ratelimit_local_jedomi_credit_{key}`), 2 credits by default, labelled like the consumption history: `chat` ("Generate Jedomi chat message"), `speech` ("Generate Jedomi voice answer"), `transcription` ("Transcribe Jedomi audio") and `file_read` ("Process a file or image with Jedomi"). `ratelimiter::resolve_action_key()` resolves the action from the route Jedomi calls (`/jedomi/v1/chat/completions`, `/jedomi/v1/audio/speech`, `/jedomi/v1/audio/transcriptions` and `/jedomi/v1/files/read`), so Jedomi passes no new parameter; any other Jedomi route, such as the free `/jedomi/v1/files/extract`, resolves to `default`. The value is the look-ahead sent as `X-RateLimit-MaxPerAction` while the Jedomi limit is enabled; it declares the consumption of the action and restricts nothing by itself, and the real charge is still calculated by the token manager. A `ratelimit_local_jedomi_credit_default` saved in the provider instance before this version keeps applying to every Jedomi action (and the provider instance form prefills every action with it) until an administrator saves the form, so no upgrade step is needed. The other services keep their actions, values and keys. Backed by `provider_test::test_jedomi_lists_its_actions_with_labels_and_defaults`, `test_jedomi_action_credits_follow_their_saved_values`, `test_saved_default_keeps_applying_to_every_jedomi_action`, `test_saved_default_does_not_override_the_catalog_of_other_services`, `test_unknown_jedomi_action_falls_back_to_the_catalog` and `test_jedomi_action_labels_exist_in_every_language`, `ratelimiter_test::test_jedomi_routes_resolve_to_their_actions`, `test_jedomi_headers_carry_the_credits_of_each_action` and `test_existing_action_keys_are_unchanged`, and `hook_listener_test::test_jedomi_actions_prefill_from_a_saved_default`, `test_other_service_actions_do_not_prefill_from_a_saved_default` and `test_jedomi_prefill_ignores_instances_that_are_not_datacurso`

## [2.2.3] - 2026-12-01

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.3**.

### Fixed
- **A license that is not bound to the site, or whose subscription is not active, says so**  
  The Datacurso services refuse a request with `site_not_allowed` (a license used from a site it is not bound to) or `subscription_inactive`, and the clients only knew three reasons, so these two ended as the generic "You are not allowed to perform this action with the current license". Each now has its own message, without links, so the person knows what to ask the administrator for.

## [1.7.3-wp] - 2026-11-11

## [2.2.2] - 2026-11-11

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.3**.

**Upgrade note:** When updating from 2.2.1 or earlier, the services receive a new identifier for each user, so the per-user consumption counters and rate-limit windows start again (the totals of the licence are kept), and the data that the course service stored before under the old identifier (the Moodle user id) is not reached by the erasure and export of Moodle's Privacy API. The consumption history already synchronised keeps its users; history rows that the shop returns with the old identifier stay attributed to the same user. No data is migrated. A site coming from the Moodle 4.5 line keeps the secret it already has, so its users keep their identifiers.

### Added
- **Shared user pseudonym helper for the provider and its consumer plugins**
  New `\aiprovider_datacurso\local\outbound_privacy` class, the single source of the userid pseudonym, the same as in the Moodle 4.5 line (1.7.1): `pseudonymise_userid()`, `is_pseudonym()`, `pseudonymise_userid_value()` (keeps a value that already is a token), `get_pseudonym_secret()` (the per-site random secret, generated at install or upgrade — lazily on first use as a fallback — stored in the plugin configuration as `pseudonym_secret` and never sent to the services; explicitly not the site UUID, and never to be regenerated because every remote per-user counter depends on it) and `resolve_pseudonym()` (reverse lookup through the new `aiprovider_datacurso/pseudonyms` application cache, rebuilt from the non-deleted user ids at most once per request without loading user objects, with unresolvable tokens remembered for the request). New string `cachedef_pseudonyms` in all the plugin's languages. Backed by `outbound_privacy_test`, including `test_install_generates_the_secret`, `test_upgrade_generates_the_secret`, `test_upgrade_keeps_an_existing_secret`, `test_tokens_are_scoped_by_the_secret` and `test_unknown_tokens_rebuild_the_map_at_most_once_per_process`

### Changed
- **The consumption report resolves pseudonyms back to local users**
  The shop echoes in its consumption history whatever `userid` the site sent. The synchronisation now resolves a pseudonym through the reverse map, keeps a shorter all-digit value as the user id (history written before this version) and stores 0 for anything else. Pseudonym detection comes first, so a pseudonym is never cast to an integer. Backed by `consumption_sync_test::test_pseudonymous_userid_resolves_to_local_user`, `test_unknown_pseudonym_maps_to_zero`, `test_numeric_userid_still_maps`, `test_hex_token_with_leading_digits_is_not_cast_to_a_user_id` and `test_all_digit_pseudonym_is_resolved_not_cast`
- **The README describes the pseudonym**
  The "Privacy and audit" section no longer says that this version sends the Moodle user id: it explains how the pseudonym is computed, what changes when updating from 2.2.1 or earlier, and that deletion also removes the pseudonym from the local cache.

### Security
- **The user identifier sent to the Datacurso services is a pseudonym (AIP-PRIV-001-R1)**
  Every request of the AI services and course service clients, including file uploads, and every core AI action carried the raw Moodle user id as `userid`. It now carries a site-scoped pseudonym: an HMAC-SHA256 of the id, truncated to 32 hexadecimal characters, keyed with the per-site secret. The token is stable per person and site, so the services keep their per-user accounting and rate limits, and it is never empty, so the limits stay enforced; the raw id cannot be recovered from it and tokens cannot be correlated across sites. It is derived in one place per path: the base API client (`datacurso_api_base`, where the outbound value always replaces the caller's: a numeric id handed by a consumer plugin is pseudonymised and a pseudonym it already derived is kept) and the core AI processors (`abstract_processor::query_ai_api`). `site_id`, `site_url`, `timezone` and `lang` are sent exactly as before, and the audit event still never records the user id sent to the service. The privacy metadata strings of both external locations describe the token. Backed by `datacurso_api_base_test::test_post_sends_pseudonymous_userid_and_keeps_site_fields`, `test_post_pseudonymises_caller_provided_numeric_userid`, `test_post_keeps_caller_provided_pseudonym`, `test_upload_sends_pseudonymous_userid`, `processor_pseudonym_test` and `external_request_completed_test`
- **Deleting a user also forgets the pseudonym of the user**
  The observer `\aiprovider_datacurso\local\user_deletion::user_deleted()` now also drops the token of the deleted user from the reverse map, so records synchronised later are not attributed to the account. Backed by `outbound_privacy_test::test_deleted_user_token_no_longer_resolves` and `test_deleted_user_consumption_rows_are_unlinked`
- **A failed core AI request no longer logs the upstream body (AIP-PRIV-002)**
  When a core AI action failed, the developer debugging output carried up to 1000 characters of the answer of the service, which may contain the prompt or upstream internals. It now carries the HTTP status and the size of the body only, as the API clients already did. Backed by `process_generate_text_errors_test::test_generic_service_error_is_sanitized` and `test_non_json_error_body_is_not_surfaced`

## [2.2.1] - 2026-11-10

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.3**.

### Changed
- **The AI services no longer receive the user's timezone where they do not use it (AIP-PRIV-001-R1)**
  Requests of the AI services client (`ai_services_api`) carried the user's `timezone` on every route, although the AI services read it only on their CV and job matching routes. It is now sent only on paths starting with `/cv/` or `/jobmatch/`; every other request and upload of that client leaves it out. The course service client (`ai_course_api`), which uses it, keeps receiving it, and `site_id`, `site_url`, `userid` and `lang` are sent as before. Backed by `timezone_minimisation_test::test_ai_services_request_omits_timezone`, `test_ai_services_upload_omits_timezone`, `test_cv_and_jobmatch_routes_keep_timezone` and `test_course_client_keeps_timezone`
- **The README documents the privacy of the requests**
  New "Privacy and audit" section: the audit event, the transport rules, what the services receive (the `userid` is the Moodle user id: this version does not pseudonymise it), how deletion of a user is handled, what the token manager service keeps per user, the retention of the data at the services, where the European services are hosted, and the erase operation of the course service

### Removed
- **GitHub Actions workflows**
  The `.github` folder (the plugin CI and release workflows) is removed. CI runs on Jenkins, which publishes the required status check and blocks merges until every test and validation passes.

### Security
- **Every external request is recorded in the Moodle log (AIP-SEC-005-R1)**
  The new event `\aiprovider_datacurso\event\external_request_completed` is logged once per request to a Datacurso service: requests, uploads and downloads of the AI services and course service clients, requests of the shop client, and the requests of the core AI actions, including the download of a generated image. It records the user, the context, the client, the service, the HTTP method, the endpoint path without its query string, the result (`success`, `failure`, or `refused` when nothing left the site, such as a service URL that is not HTTPS or a request without a license key), the HTTP status and, when the request did not succeed, an error code. Its data is validated against an allowlist, so it never carries the license key, headers, payload, prompt, file names, response body, site URL, the user id sent to the service or transport error text. The event is logged in the system context unless the plugin making the request passes its own context, and optionally the user the request is for, with the new `set_audit_context()` of the client; the user id in the payload is never read for the log. The core AI actions use the context of the action. A problem while logging is reported to developers and never breaks the request. Path segments that identify a record or a session (numbers, UUIDs, long hexadecimal strings and long tokens mixing letters and digits) are logged as `{id}`. The refusals the clients already made when they are built (`instance_disabled`, `licensekey_missing`) are unchanged and happen before there is a request to log. New string `event_external_request_completed` in all the plugin's languages. Backed by `external_request_completed_test`, `request_audit_test::test_normalise_endpoint` and `test_event_records_the_normalised_endpoint`
- **Requests to the Datacurso services only travel over verified HTTPS and never follow a redirect**
  The AI services and course service clients (`datacurso_api_base`, including file downloads), the shop client (`datacurso_api`) and the core AI actions now verify the certificate chain and the host name of the service, and refuse a redirect answer instead of following it, so the license key and the content of the users never reach another host or travel in clear. A redirect answer fails with `httperror` and its status. A service URL that is not `https` is refused before any connection with the new `insecuretransport` exception (in all the plugin's languages) and logged as `refused`; developers who run the services locally over plain HTTP can allow it with `$CFG->aiprovider_datacurso_allow_insecure_transport = true;` in `config.php`. The rules live in the new `\aiprovider_datacurso\local\transport_policy` class. Downloads now use the same transport as the other requests instead of `create_file_from_url()`, which followed redirects. Backed by `transport_hardening_test::test_ai_request_sends_hardened_curl_options`, `test_shop_request_sends_hardened_curl_options`, `test_ai_redirect_answer_is_not_followed`, `test_shop_redirect_answer_is_not_followed`, `test_http_base_url_is_refused_without_a_connection`, `test_http_base_url_is_allowed_with_the_developer_flag`, `test_require_secure_url_accepts_only_https_by_default`, `test_download_sends_hardened_curl_options`, `test_download_redirect_answer_is_not_followed`, `test_download_from_http_base_url_is_refused`, `test_core_ai_request_sends_hardened_guzzle_options`, `test_core_ai_redirect_answer_is_not_followed` and `test_core_ai_http_endpoint_is_refused`
- **Requests to the Datacurso services give up after a total timeout**
  Besides the 30 seconds allowed to connect, a request to the AI services or a core AI action now gives up after 300 seconds, a file download after 300 seconds and a shop request after 30 seconds, so a service that stops answering no longer holds a web server process until PHP's own limit. Backed by the `transport_hardening_test` option tests
- **The consumption report escapes the action and the service it shows**
  The action and service columns of the consumption history printed unknown values from the shop as HTML. They are now escaped, and the synchronisation strips from each record anything that is not part of a component name (service) or a route path (action) before storing it. Backed by `consumption_history_test::test_markup_in_action_and_service_is_escaped` and `consumption_sync_test::test_markup_in_service_and_action_is_stripped`
- **Deleting a user unlinks the consumption history already copied to the site**
  When a user is deleted, the records of that user in the local consumption history are now attributed to nobody (userid 0) and kept in the site totals, so the report no longer shows the name of the deleted person with the consumption. The new observer `\aiprovider_datacurso\local\user_deletion::user_deleted` is declared in `db/events.php`. Backed by `user_deletion_test::test_deleted_user_consumption_rows_are_unlinked`
- **Viewing the reports is flagged as a personal data risk**
  The capability `aiprovider/datacurso:viewreports` now declares `RISK_PERSONAL`, since the reports show the consumption of every user by name. It takes effect on the next upgrade of the plugin. The reports page title is now the language string `reportspagetitle`, in all the plugin's languages. Backed by `capabilities_test::test_viewreports_capability_is_flagged_as_personal_risk` and `test_installed_viewreports_capability_is_flagged_as_personal_risk`

## [2.2.0] - 2026-11-09

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.3**.

### Added
- **Moodle 5.3 support**
  `supported` is raised to `[500, 503]` and the Jenkins CI runs on Moodle 5.0, 5.2 and 5.3 (MariaDB).
- **Jedomi is a provider service with its own consumption limits**
  `local_jedomi` is registered as a service of the provider, so the provider instance settings offer it a per-window credit limit and a credits-per-action value like the other services. It has a single `default` action that costs 2 credits unless an administrator saves another value in `ratelimit_local_jedomi_credit_default`. Requests to `/jedomi/` resolve to `local_jedomi`, so the `X-RateLimit-*` headers carry its limit and its look-ahead cost; while the limit is disabled no header is sent. The consumption report and history show the service as "Jedomi" and the `/jedomi/v1/chat/completions` action as "Generate Jedomi chat message", with the new strings `pluginname_jedomi` and `generate_jedomi_chat` in all the plugin's languages. Backed by `provider_test::test_get_services_includes_jedomi`, `test_jedomi_has_a_single_default_action_of_two_credits`, `test_get_actions_includes_jedomi_chat` and `test_existing_services_and_catalogs_are_unchanged`, `ratelimiter_test::test_jedomi_path_resolves_to_jedomi_service`, `test_jedomi_headers_follow_its_limit_configuration` and `test_existing_path_mappings_are_unchanged`, and `consumption_service_test::test_jedomi_consumption_is_labelled`
- **Each suite plugin is switched on and off from the provider**
  The Datacurso plugins tab now lists the suite plugins from a single list, `\aiprovider_datacurso\local\suite_plugins`, which `provider::get_services()` also reads without changing any service id, so rate limits and consumption keep working. The state of each plugin is stored in `plugin_enabled_<component>` and every change is written to the config log; a plugin with no saved state is enabled. Plugins read it with `\aiprovider_datacurso\local\plugin_settings::is_enabled('<component>')` and drop their own "Enabled" setting.
- **Suite plugins stop their pages and web services while disabled**
  `plugin_settings::require_enabled('<component>')` returns when the plugin is enabled and otherwise throws a `moodle_exception`, so a suite plugin can guard its pages and web services with one call. A user without `moodle/site:config` gets `plugindisabled` ("{plugin} is not enabled on this site. Please contact your site administrator."); a site administrator gets `plugindisabled_admin`, which names the plugin and links to the Datacurso plugins list, and the same URL is the exception link. The plugin is named by its suite name string, or by its own `pluginname` outside the suite (`suite_plugins::get_display_name()`). New strings `plugindisabled` and `plugindisabled_admin` in all the plugin's languages. Suite plugins that use it on Moodle 5.0 to 5.3 require version 2026110900. Backed by `plugin_settings_test::test_require_enabled_passes_for_enabled_and_unsaved_plugins`, `test_require_enabled_tells_a_user_to_contact_the_administrator`, `test_require_enabled_links_an_administrator_to_the_plugins_list` and `test_require_enabled_names_other_components_by_their_pluginname`
- **The plugins tab switches each plugin on and off in place, like the core AI tables**
  The table now shows Plugin, Description, Installed, Enabled, Settings and Link. The Enabled column has the same switch as Site administration > AI > provider "Actions": flipping it calls the new `aiprovider_datacurso_set_plugin_enabled` web service (`classes/external/set_plugin_enabled.php`, AJAX, `aiprovider/datacurso:manageconfig` at system context), which accepts only installed suite plugins (`pluginnotinstalled` otherwise), saves through `plugin_settings::set_enabled()` and confirms with the core "{plugin} enabled/disabled" notification; the row is updated by `amd/src/plugin_list.js` without reloading. Plugins that are not installed show no switch. The Link column shows the external-link icon with "{plugin} link" as its accessible name (`pluginlink_title`) instead of the full URL. New strings `pluginlink_title` and `pluginnotinstalled` in all languages. Backed by `set_plugin_enabled_test`, `plugin_list_page_test`, `suite_plugins_test::test_is_installed_follows_config_plugins` and `plugin_settings_test::test_has_settings_only_for_plugins_with_an_extension`
- **Each suite plugin has a settings page in the provider**
  `admin/plugin_settings.php?component=<component>` requires `aiprovider/datacurso:manageconfig`, accepts only suite plugins and has an "Enabled" field for every plugin. It shows the breadcrumb Datacurso AI Provider > Datacurso plugins list > "{plugin} settings", each step linking back, with the site name as page heading. The Settings column of the plugins tab links to it only for installed plugins that add their own fields (`plugin_settings::has_settings()`); the page itself works for every suite plugin.
- **Plugins can add their own fields to their settings page in the provider**
  A suite plugin that ships `\<component>\aiprovider\settings_extension` implementing `\aiprovider_datacurso\local\plugin_settings_extension` adds fields, validation and saving to its settings page; the provider finds the class by name and never references the plugin.
- **New capability to manage the suite plugins**
  `aiprovider/datacurso:manageconfig` (system context, `RISK_CONFIG`, granted to no archetype) guards the plugin switches and the plugin settings pages, so viewing the reports does not imply being able to change the site configuration. New string `datacurso:manageconfig` in all the plugin's languages.
- **Upgrade keeps the state of every plugin**
  The upgrade to 2026102900 copies the current "Enabled" value of each plugin that had one (`enableforumai`, `enableassignai`, `enabled` of Tutor AI, Ranking Activities AI and Jedomi, where for Jedomi only `0` disabled it, and `enableai` of Share Certificate AI) into the provider, so no site changes state. Plugins that had no such setting stay enabled, and a state already saved in the provider is not overwritten. New strings `invalidsuiteplugin`, `plugindesc_jedomi`, `pluginsettings`, `pluginsettings_enabled`, `pluginsettings_enabled_desc`, `pluginsettings_saved` and `pluginsettings_title` in all the plugin's languages. Backed by `suite_plugins_test`, `plugin_settings_test`, `plugin_settings_form_test`, `plugin_list_page_test` and `upgrade_plugin_settings_test`; the Behat scenario `plugins_list.feature` was updated to the new table.

### Fixed
- **The provider's error messages reach the user on Moodle 5.1 to 5.3**
  From Moodle 5.1, core_ai builds the response of a failed action from its `errorcode`, `error` and `errormessage`. Every failure path of the provider left one of them out, so core threw a `TypeError`, the action was not recorded and the user only saw "Something went wrong". The rate limit, credits exhausted, licence not allowed, HTTP error, service unavailable and invalid response messages are now shown, under the title "The AI request could not be completed" (new string `errorrequestfailed`). On Moodle 5.0, which does not read `error`, only the invalid text response was affected. All failure paths go through the new `abstract_processor::error_response()`. Backed by `error_response_test`

## [2.1.10] - 2026-10-27

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Changed
- **Unique build number for the Moodle plugins directory**
  The release `2.1.9` carried the same build number (`2026102602`) as the Moodle 4.5 release `1.6.4`, which the plugins directory rejects because every version of a listing must have a higher build number than the earlier ones. The build is raised to `2026102603`; the behaviour is the one of `2.1.9` (and `2.1.8`), which never reached the directory for the same reason.

## [2.1.9] - 2026-10-26

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Changed
- **Every request also carries the build number of the plugin**
  Besides `X-Plugin-Name` and `X-Plugin-Version` (the release), the requests now send `X-Plugin-Build`, the number in `$plugin->version` of the calling plugin (for example `2026102602`). The services compare that whole number with the minimum they accept, so they do not have to read release names such as `1.6.3-wp`. `plugin_identity` builds the header from its `version` property.

## [2.1.8] - 2026-10-26

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Added
- **Every request says which plugin makes it and its release**
  The Datacurso services need to know which plugin release is calling so that one that is too old can be told to update instead of failing in a confusing way. `datacurso_api_base` now sends `X-Plugin-Name` and `X-Plugin-Version` (the release in the plugin's `version.php`) with every request and file download, next to `License-Key`. A plugin that uses the client names itself with the new `$callercomponent` constructor argument (`local_coursegen` and `local_coursedynamicrules` do); a client that is not told sends no `X-Plugin-*` header, because the provider does not speak for the plugins that use it. The headers are built by the new `plugin_identity` class and `get_plugin_headers()` returns them.

### Changed
- **A plugin that is too old gets a clear message**
  When a service answers HTTP 426 the person now sees "update the plugin to version X" (`plugin_update_required`, naming the plugin, its release and the minimum) or "update the plugin to the latest version" (`plugin_version_required`, when no release was reported) instead of a generic HTTP error. The texts are in all the plugin's languages. What happened is read from the service's `error_code` (`PLUGIN_UPDATE_REQUIRED`), never from its text, by the new `upgrade_required_response` class.

## [2.1.7] - 2026-10-20

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Changed
- **Unique build number for the Moodle plugins directory**
  The previous release carried the same build number as the Moodle 4.5 release of this plugin, which the plugins directory rejects because every version of a listing must have a higher build number than the earlier ones. The build number is raised; the behaviour is the one of `2.1.6`.

## [2.1.6] - 2026-10-19

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Fixed
- **A new licence no longer keeps showing the consumption of the previous one**
  The local mirror of the consumption history kept a single watermark, the highest external id stored, whatever licence the rows came from. After changing the licence the report kept listing the consumption of the old one, and the history of the new one was never pulled when its ids were lower. The mirror now remembers the licence it was filled for and is emptied the next time the history is synchronised with a different licence, so the new history is pulled in full. Removing the licence empties it as well, so nothing is reported while no licence is configured.

## [2.1.5] - 2026-10-19

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Changed
- **Course creator API endpoint for the European Union**
  Sites licensed in the European Union now reach the course generation service at `https://eu.course-ai-v2.datacurso.com/api/v1` instead of the standard endpoint, so their course creation requests are served by the EU deployment. Sites of other regions keep using `https://course-ai-v2.datacurso.com/api/v1`.

## [2.1.4] - 2026-10-05

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Changed
- **The region of the licence is resolved once and kept**
  Which region serves a site was asked of the shop while building every API client, so each call to an AI service paid a round trip to `shop.datacurso.com` first, and a shop that did not answer took every service down with it although the services themselves were up. The region is a property of the licence, not of the request: it is now resolved once, kept with a fingerprint of the licence it belongs to, and asked for again only when that licence changes or after a week.
  When the region is already known and the shop cannot be reached, the known region is used and the service keeps working. When it is not known —a licence that has never reached the shop— the call still fails rather than guess: choosing a region wrongly would send the data of a site to a deployment it may not be allowed to reach.
  The licence key lives in the configuration of the AI provider instance, which core saves without notifying the plugin, so a change of licence is detected by its fingerprint on the next request instead of by a save callback. The week is there for the other case: a site whose region is moved between deployments without its key changing.
- **The privacy declaration names the whole chain**
  The declaration of the AI services said the request data reaches Datacurso and stopped there, although those services do not generate the answers themselves: they hand the request on to a large language model of a third party, today Google Gemini or OpenAI depending on the model, which may sit outside the European Union. The declaration now says so, in every shipped language, and says what that provider does not receive: the identifier of the user, the identifier of the site and the timezone are stripped before the request leaves. It also stops claiming that every erasure request goes through support, which is no longer true of the AI tutor: the platform now asks the service to delete the conversations of a person or of a course on its own.

## [2.1.3] - 2026-09-08

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Security
- **Upstream error responses are no longer shown to end users**
  When the AI service failed (HTTP error or transport failure), the processors returned the raw upstream body or the transport message as `errormessage`, which Moodle core displays in the editor and persists in `ai_action_register`. They now return the localized `httperror` / `serviceunavailable` messages; the raw detail is only written to developer debugging output.
- **Hardened image download fallback**
  When the AI service returns an image URL instead of inline base64, the plugin now only fetches it over `https`, from the same host as the AI service endpoint, with an allowed image extension (`png`, `jpg`, `jpeg`, `webp`), without following redirects, within 30 seconds and up to 10 MiB (declared length and streamed length). The downloaded bytes, like inline base64 images, must sniff as PNG, JPEG or WEBP before being stored, and the stored name is always `datacurso_image_<timestamp>.<ext>`. Contract note: images hosted on a third-party CDN are rejected by design; the service must return `b64_json` (already the preferred format). The public `download_file()` method of the image processor was removed and the request body (including the prompt) is no longer written to debugging output.
- **Shop client, API client and user lookup no longer leak internals**
  The shop API client raises localized exceptions (`instance_disabled`, `licensekey_missing`, `curlerror`, `httperror`, `jsondecodeerror`) carrying only the cURL error number or the HTTP status, never the request URL or the response body; the base API client stops writing response bodies to debugging output; and the `get_users` web service returns a localized message instead of the database error text.
- **AI service endpoint resolved once per request**
  The processors resolve the AI service endpoint (which performs a license check against the shop) a single time per request instead of two or three times, and a failure while pinning the image host now degrades to the localized invalid-image error instead of raising an exception after a successful AI response.
- **Base API client no longer exposes cURL error text**
  `datacurso_api_base` reports transport failures with the cURL error number only; the raw libcurl message (which may contain hostnames) is confined to developer debugging output.
- **Removed a request-payload debug log**
  `datacurso_api_base` no longer writes the outgoing request payload (`PAYLOAD: ...`) to debugging output on every 4xx/5xx response; only the response size and status are logged.
- **Pixel-area cap on generated images**
  Generated images are rejected when their declared dimensions exceed 25 megapixels, so a small file cannot expand into a huge bitmap on decode.
- **Actionable 403 messages in the processors**
  Credit exhaustion (`tokens_not_sufficient`) and license rejections (`license_not_allowed`) from the AI service now surface the same localized, actionable messages used by the other Datacurso plugins instead of the generic HTTP 403 error.
- **Course service rate-limit headers declared**
  The privacy metadata for the course creation service now declares the rate-limit headers that are forwarded when the `local_coursegen` limit is enabled.
- **Complete privacy metadata**
  The privacy metadata now declares the three external Datacurso systems separately (`datacurso_ai_services`, `datacurso_course_service`, `datacurso_shop`) with every field actually transferred (messages, model, image size and count, site identifier and URL, timezone, language, uploaded files, license key header and rate-limit headers), declares the `externalid` column of the local consumption table, and the privacy statement no longer claims that no personal data is stored locally. The future remote erasure/export hook is documented in the privacy provider; it is not implemented because the services expose no privacy endpoints yet, so remote erasure requests are handled through Datacurso support.

### Changed
- **Privacy metadata language strings restructured**
  Strings for the single generic external location (`privacy:metadata:aiprovider_datacurso:*`) were removed in every language; `privacy:metadata:aiprovider_datacurso` is kept as the export root label. The dead rate-limit and per-user quota strings (`privacy:metadata:aiprovider_datacurso_rlimit*` and `privacy:metadata:aiprovider_datacurso_userlimit*`, left over from tables removed in earlier releases) were also removed in every language.
- **Testable transport in the HTTP clients**
  `datacurso_api` and `datacurso_api_base` build their cURL wrapper through a `create_curl()` substitution point, and `user_service::get_users()` accepts an optional database instance, so error handling is covered by automated tests without network access.

## [2.1.2] - 2026-09-04

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Added
- **Jenkins CI onboarding**: new `Jenkinsfile.moodleplugin` pins `moodlePluginCI` to
  `MOODLE_500_STABLE`, so the plugin can run through the shared Jenkins pipeline in addition to
  GitHub Actions.
- **Expanded automated test coverage**: the sync contract (duplicate external id rejection, the
  `/tokens/historial-consumos` request shape, and empty/garbage date parsing), the consumption
  history report's active columns, action/service id-to-name resolution (with unknown ids passing
  through verbatim), and privacy export with seeded data.

### Fixed
- **Admin-configured system instruction is now honored**: `generate_text` and `summarise_text`
  requests previously ignored the instance form's system instruction and always sent the
  hardcoded per-action default; the resolved value is now used.
- **Privacy export no longer drops rows**: exporting a user's consumption history returned only
  the last database row instead of the full history.
- **POST payloads no longer escape non-ASCII characters**: accented and multibyte text now
  reaches the API as raw UTF-8 instead of `\uXXXX` sequences.
- **Rate-limit form defaults corrected**: the instance form's credit-budget default was wired to
  the window-length field instead of the limit field, and the window unit had no default at all.
- **Connection failures are handled gracefully**: network-level errors (DNS, timeout, refused) now
  return the same graceful error response as an API-level failure, instead of an uncaught
  exception.
- **Removed a dead per-request debug log file** written to moodledata on every POST call with no
  rotation.

## [2.1.1] - 2026-09-01

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Added
- **Local consumption mirror table and Report Builder integration**
  A new `aiprovider_datacurso_consumption` table locally mirrors the external Datacurso credit
  consumption history (`externalid`, `userid`, `service`, `action`, `credits`, `balance`,
  `timecreated`). `consumption_sync` keeps it up to date on demand (page-load-driven, lock-guarded,
  watermarked on `MAX(externalid)`); the consumption history tab now renders it through a Report
  Builder system report (`consumption_history`), which provides filtering, sorting, pagination and
  download (CSV/Excel/ODS) for free.
- **`aiprovider_datacurso_get_consumption_summary` web service**
  New AJAX-callable external function returning server-side aggregated credit totals (grouped by
  month, day, action or service) for the general report charts, backed by
  `consumption_service::get_summary()` reading from the local mirror table.
- **Privacy metadata for the consumption mirror table**
  `classes/privacy/provider.php` now declares `aiprovider_datacurso_consumption` and maps it to
  the owning user, so it participates in data export/deletion requests.

### Changed
- **Consumption report download now honors active filters and columns**
  Downloading the consumption history now goes through Report Builder, so the exported file
  reflects whatever filters, sorting and visible columns are currently applied — replacing the
  previous single "export full history" CSV button, which always ignored active filters.
- **General report charts read from the local mirror, not the external API**
  `report_charts.js` now fetches pre-aggregated totals from
  `aiprovider_datacurso_get_consumption_summary` instead of downloading and grouping raw
  consumption rows client-side, reducing payload size and client-side processing.

### Removed
- **Legacy consumption history table UI**: `amd/src/consumption.js`, the
  `get_consumption_history` external function and its backing service, the
  `output/consumption_page` renderable, and the `consumption_page`/`consumption_row` Mustache
  templates — all superseded by the Report Builder system report above.
- **`get_all_consumption` external function**: superseded by the aggregated
  `get_consumption_summary` endpoint; the report charts no longer need the full raw history.

## [2.1.0] - 2026-08-26

**Compatibility note:** This version is compatible from **Moodle 5.0** to **Moodle 5.2**.

### Added
- **Per-action credit fields on the provider-instance form**
  The provider-instance configuration form now exposes a credits-per-action field
  (`ratelimit_{service}_credit_{action}`) for every action of every service, next to the
  existing enable/limit/window fields, replacing the abandoned global credit-per-action setting.
  Each field carries a client-side positive-integer validation rule, matching the 4.5 form's
  check (there is no server-side `validation()` seam on the core provider-instance form).
- **`execute_request()` test seam in the HTTP client**
  `datacurso_api_base::send_request()` now delegates the actual cURL dispatch to a protected
  `execute_request()` method, so tests can capture the outgoing request (including rate-limit
  headers) without a network call.

### Changed
- **Rate limiting moved from local enforcement to forwarded headers**
  The plugin no longer tracks per-user, per-service usage in local tables. It computes
  `X-RateLimit-*` headers from the provider-instance configuration and forwards them; the
  remote Datacurso token-manager accumulates consumption and enforces the limit centrally.
- **`ratelimiter` requires its owning provider instance**
  `new ratelimiter($instanceprovider)` is now mandatory (no default); all rate-limit reads come
  from `$instanceprovider->config`, never from global plugin config.
- **`provider::get_credit_for_action()` is now instance-aware**
  Changed from a static method reading a dead global config key to a public instance method
  reading `$this->config["ratelimit_{service}_credit_{action}"]`, with the existing
  catalogue-default fallback chain.
- **`upload_file()` takes a `\stored_file` again**
  Callers hold Moodle file storage objects, not filesystem paths; the temporary file needed by
  cURL is created and removed internally. The richer 403 detail handling (`rate_limit_exceeded`,
  `tokens_not_sufficient`, `license_not_allowed`) is restored.
- **Reports tab structure keeps the 5.0 provider-instance layout**
  `consumption`, `generalreport`, `pluginslist` and the "Provider configuration" link (pointing
  at the core AI provider-instance edit form) are unchanged; the CSV export and year filter are
  now available on the consumption and general report tabs.
- **Reports access capability widened to the manager archetype**
  The consumption/report page and its primary-navigation entry now gate on
  `aiprovider/datacurso:viewreports` instead of `moodle/site:config`, so any user with the
  manager role (not only admins) can reach AI usage reports.

### Removed
- **Webservice self-configuration**: the admin page, the `aiprovider/datacurso:configurews`
  capability, and the backend class that generated and managed a dedicated Moodle webservice
  token for the plugin.
- **Per-user AI credit token limits**: the `aiprovider_datacurso_userlimit` table, its admin
  page, and the associated external functions.
- **Per-service, per-action user allowlists**: `local_assign_ai`, `local_coursegen`,
  `local_datacurso_ratings`, `ratelimit_settings` and `report_lifestory` rate-limit classes, and
  their configuration fields and language strings.
- **Local per-window rate-limit usage tracking**: the `aiprovider_datacurso_rlimit` table and
  the DB-backed precheck/sync methods that read and wrote it.
- **Global admin license key and rate-limit settings**: removed from `settings.php`; both now
  live exclusively on the provider-instance configuration form.

### Fixed
- **Upgrade checkpoint `2025112706` no longer calls a removed class**
  The body called `webservice_config::upgrade_sync_ws_and_capabilities()` inside a try/catch
  that only caught `\Exception`, so a missing class raised an uncatchable `\Error` and aborted
  the upgrade. The savepoint number is retained; the body is now a no-op.
- **Upgrade step `2026082600` sweeps dead per-instance allowlist keys**
  The 4.5-line global config cleanup (`unset_config()`) could not reach per-instance settings,
  which live as JSON in `ai_providers.config`. This step strips the leftover
  `ratelimit_*_allowedusers*` / `*_coursecreators` / `*_activitycreators` / `*_courseanalysts` /
  `*_generalanalysts` keys from every Datacurso provider instance's stored configuration.
- **`ratelimiter` constructor arity mismatch**
  Merging the header-forwarding rate-limit model against the 5.0 instance-scoped constructor
  left two call sites passing zero arguments to a constructor that requires one
  (`ArgumentCountError`); both now pass the owning provider instance.

## 2.0.5

**Released on:** 2026-02-10

**Compatibility note:** This version is compatible **from Moodle 5.0 to Moodle 5.1**.

## Fixed
- **Fatal error when only course generation allowlist was considered**  
  Corrected the rate limit user check that previously only evaluated the
  `local_coursegen` course creator list, which could cause incorrect
  access validation or fatal errors when other services or actions were
  configured.

## Added
- **Service/action-specific allowlist handling**  
  Extended the rate limiter so each AI-enabled service can declare its own
  user allowlist per HTTP action path (for example, `/course/v2/start` vs
  `/resources/create-mod`), keeping the access rules for different actions
  completely independent.

## Changed
- **Centralised helpers and internal clean-up**  
  Introduced small internal helpers to map paths to configuration keys and
  to extract user ids from configuration, reducing duplication and making
  future changes easier to maintain.
- **Version bump**  
  Release version bumped to **2.0.5**.

## 2.0.4

**Released on:** 2026-01-29

**Compatibility note:** This version is compatible **from Moodle 5.0 to Moodle 5.1**.

## Fixed
- **Suppress developer debug warning when listing rate-limited users**  
  Updated the rate-limit user selector query to load all required name fields (`firstnamephonetic`, `lastnamephonetic`, `middlename`, `alternatename`) so that `fullname()` no longer triggers the developer `debugging()` warning when building the allowed users lists.


## 2.0.3

**Released on:** 2026-01-26

**Compatibility note:** This version is compatible **from Moodle 5.0 to Moodle 5.1**.

## Added
- **Configurable base URLs for DataCurso AI services**  
  Added support for configurable base URLs for both the **standard** and **EU-hosted** DataCurso AI services, allowing greater flexibility across environments.
- **Optional base URL parameters in constructors**  
  Updated service constructors to accept optional base URL parameters, enabling explicit overrides when needed.
- **CHANGE.md file for change history**  
  Added a new **CHANGE.md** file to maintain a clear, versioned history of changes and releases.


## Changed
- **Centralized base URL resolution via instance method**  
  Refactored base URL access to ensure the correct instance method is used when resolving the active base URL, improving consistency and maintainability.
- **Service initialization flow updated**  
  Adjusted internal initialization logic so all API requests correctly respect the configured base URL (standard or EU-hosted).
- **Version bump**  
  Release version bumped to **2.0.3**.


## 2.0.2

**Released on:** 2026-01-19

## Added

- **Enhanced webservice setup error logging.**  
Improved error reporting during webservice registration by including the original exception message, providing clearer diagnostics when the setup process fails.

## Changed

- **Improved boolean evaluation logic.**  
Adjusted the `is_for_ue` method to ensure proper and safe boolean comparison, preventing unintended conditional behavior.

## Fixed

- **Webservice setup debugging limitations.**  
Resolved an issue where webservice registration failures did not expose sufficient context, making troubleshooting difficult.

## Changed

- **Release bump to 2.0.2**  
Updated the plugin version and release metadata to **2.0.2** to reflect the included improvements and fixes.

## 2.0.1

**Released on:** 2025-12-15

**Compatibility note:** This version is compatible **only with Moodle 5.0 and 5.1**.

## Added

- **User-level AI credit usage limits.** 
Introduced functionality to control and restrict AI credit consumption on a per-user basis within the Datacurso provider.

## Changed

- **Support updated to Moodle 5.0.** 
The plugin now targets the **MOODLE_500_STABLE** branch and is aligned with Moodle 5.0 and 5.1

- **Updated core API and rate limiter logic.** 
Improved the `datacurso_api_base` class and rate limiter implementation to support user-specific credit limits.

- **Updated provider language strings.** 
Revised and improved provider strings for better clarity and consistency.

- **Code quality and linting improvements.** 
Fixed linting issues and applied coding standard adjustments in provider and form-related files.

## Fixed

- **String and character issues.** 
Resolved issues related to string definitions that could cause compilation or display problems.

- **General linting errors.** 
Addressed additional linter warnings and errors across the codebase.

## Changed

- **Release bump to 2.0.1** 
Updated the plugin release number to **2.0.1**.

---

_History below this point predates the 5.0 provider-instance / 4.5 rate-limiting port (2.1.0). It
is the 4.5 line's own changelog, preserved verbatim for audit purposes; its version numbers
(1.x.x) are a separate, now-retired numbering scheme._

## [1.4.3] - 2026-08-14

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Changed
- **Course creator API endpoint**
  The course generation service now points to `https://course-ai-v2.datacurso.com/api/v1` for both the standard and EU regions.
- **Default per-window rate limit**
  The rate limit configuration form now prefills the credit limit per service from `provider::get_default_window_limit()` instead of a flat `10` for every service, so each service starts with a sensible default based on its most expensive action.
- **Site URL in outgoing payloads**
  Requests to the Datacurso API now include `site_url` so the service can identify the originating site.

### Fixed
- **Service user cleanup on upgrade**
  The upgrade step that removes artifacts from the deprecated Datacurso webservice setup now also deletes the `datacursows` service account, instead of leaving it for a site administrator to remove manually.

## [1.4.2] - 2026-08-10

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Fixed
- **File upload from the Moodle file storage API**
  `upload_file()` declared a string path, but callers hold a `stored_file` and
  Moodle keeps files in the file storage API, so uploading a syllabus threw a
  `TypeError` before any request was made. It now takes the `stored_file`,
  copies its content to a temporary file for the request, and removes that copy
  even when the request fails. No caller changes were needed.

  This behaviour was added in 1.2.x and was lost when `MOODLE_405_STABLE` was
  merged into `dev`: that side was ahead everywhere else in the file, so its
  older `upload_file` was kept along with the rest.

### Added
- **Tests for the upload contract**
  Cover the signature and the behaviour that depends on it: the file argument
  type, the position of the extra parameters, the name and MIME type sent with
  the request, and the removal of the temporary copy on both success and
  failure.

## [1.4.2] - 2026-08-03

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Fixed
- **Upgrade no longer fails with "redissessionhandlerproblem"**
  The `2026071601` upgrade step called `delete_user()` on the legacy `datacursows` service account. `delete_user()` ends by calling `\core\session\manager::destroy_user_sessions()`, which makes lazily initialised session handlers such as Redis run `session_set_save_handler()` from within the upgrade; under CLI the output has already been sent at that point, so the handler could not be registered and the upgrade aborted before reaching its savepoint

### Changed
- **The upgrade step no longer removes the service user account**
  Cleanup is now limited to the artifacts the plugin owns (external service, role and registration config flags). The `datacursows` account is left in place for administrators to delete from the users management page

- **Version bump**
  Internal version bumped to **2026080300** and release version bumped to **1.4.2**

## [1.4.1] - 2025-07-25

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Changed
- **Image/no-image variants for all action identifiers** (PR #14)
  Replaced bare `create_activity_*` entries with `_image`/`_noimage` pairs in `get_actions()` so consumption reports distinguish between image-generating and non-image requests per activity type. Added `/course/execute_image` and `/course/execute_noimage` variants for course creation
- **40 new action entries with translations in all 7 supported languages**
  Added language strings for all image/noimage action variants in en, es, fr, de, id, pt_br, and ru
- **Version bump**
  Internal version bumped to **2026072500** and release version bumped to **1.4.1**

## [1.4.0] - 2025-07-25

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Added
- **19 Moodle activity type action identifiers** (PR #12)
  Registered `create_activity_*` identifiers in the provider's action catalog so consumption reports show specific activity types (assign, quiz, lesson, workshop, h5pactivity, scorm, feedback, choice, data, book, page, resource, url, folder, label, imscp, forum, glossary, wiki) instead of the generic "Generate activity or resource with AI"
- **Translations for activity type identifiers in all 7 supported languages**
  Added language strings for all 19 activity type action names in en, es, fr, de, id, pt_br, and ru

### Changed
- **Version bump**
  Internal version bumped to **2026072400** and release version bumped to **1.4.0**

### Fixed
- **Removed unnecessary ratelimiter routing for activity type identifiers**
  Cleaned up prefix routing in `ratelimiter.php` that was no longer needed for `create_activity_*` identifiers

## 1.3.0

**Released on:** 2026-07-23

**Compatibility note:** This version is compatible **with Moodle 4.5 only**.

## Removed
- **Removed the Datacurso webservice setup feature** (PR #11)  
  Deleted the "Datacurso webservice setup" admin page, its `aiprovider/datacurso:configurews` capability, the external service functions (`aiprovider_datacurso_webservice_setup`, `aiprovider_datacurso_webservice_regenerate_token`, `aiprovider_datacurso_webservice_get_status`), the `webservice_config` backend class and its AMD modules, and the related documentation and images.
- **Added an upgrade step to clean up legacy webservice artifacts**  
  On existing sites the upgrade removes the previously created service user, role, external service, token and stored registration config keys left by the old setup.

## 1.1.6

**Released on:** 2026-04-29

**Compatibility note:** This version is compatible **with Moodle 4.5 only**.

## Changed
- **Optimized admin settings loading path**  
  Added an `ADMIN->fulltree` guard in provider settings so heavy per-service user capability lookups are executed only when the Datacurso settings page is actually rendered.
- **Removed per-user allowlist controls from Datacurso rate limiting**  
  Deleted service-specific allowlist checks and settings so Moodle permissions are the only access control, while preserving existing per-service rate-limit enforcement.
- **Cleaned obsolete allowlist configuration and code paths**  
  Removed allowlist-only classes/strings and added an upgrade step to delete legacy allowlist config keys.

## 1.1.5

**Released on:** 2026-04-29

**Compatibility note:** This version is compatible **with Moodle 4.5 only**.

## Changed
- **Optimized ratelimit settings class lookup in admin settings**  
  Replaced dynamic class discovery per service with an explicit service-to-class map in the provider, reducing unnecessary autoload checks when loading plugin settings.
- **Added tests for ratelimit settings mapping**  
  Added PHPUnit coverage for known and unknown service ids to ensure class resolution remains predictable and maintainable.

## 1.0.10

**Released on:** 2026-02-10

**Compatibility note:** This version is compatible **with Moodle 4.5 only**.

## Fixed
- **Abstract ratelimit_settings caused fatal error**  
  Resolved a fatal error triggered when `ratelimit_settings` was treated as
  an abstract class while service-specific rate limit classes no longer
  extended it.

## Changed
- **Relaxed service binding for allowlist resolution**  
  Updated `ratelimit_settings::get_allowed_users_for_service()` to call the
  static `get_allowed_service_user_ids()` method only when it exists on the
  target service class, removing the hard requirement for inheritance and
  keeping services decoupled from the base helper.
- **Version bump**  
  Release version bumped to **1.0.10**.

## 1.0.9

**Released on:** 2026-02-10

**Compatibility note:** This version is compatible **with Moodle 4.5 only**.

## Fixed
- **Fatal error when only course generation allowlist was considered**  
  Corrected the rate limit user check that previously only evaluated the
  `local_coursegen` course creator list, which could cause incorrect
  access validation or fatal errors when other services or actions were
  configured.

## Added
- **Service/action-specific allowlist handling**  
  Extended the rate limiter so each AI-enabled service can declare its own
  user allowlist per HTTP action path (for example, `/course/v2/start` vs
  `/resources/create-mod`), keeping the access rules for different actions
  completely independent.

## Changed
- **Centralised helpers and internal clean-up**  
  Introduced small internal helpers to map paths to configuration keys and
  to extract user ids from configuration, reducing duplication and making
  future changes easier to maintain.
- **Version bump**  
  Release version bumped to **1.0.9**.

## 1.0.8

**Released on:** 2026-01-29

**Compatibility note:** This version is compatible **with Moodle 4.5 only**.

## Fixed
- **Suppress developer debug warning when listing rate-limited users**  
  Updated the rate-limit user selector query to load all required name fields (`firstnamephonetic`, `lastnamephonetic`, `middlename`, `alternatename`) so that `fullname()` no longer triggers the developer `debugging()` warning when building the allowed users lists.


## 1.0.7

**Released on:** 2026-01-26

**Compatibility note:** This version is compatible **from Moodle 4.5 to Moodle 5.1**.

## Added
- **Configurable base URLs for DataCurso AI services**  
  Added support for configurable base URLs for both the **standard** and **EU-hosted** DataCurso AI services, allowing greater flexibility across environments.
- **Optional base URL parameters in constructors**  
  Updated service constructors to accept optional base URL parameters, enabling explicit overrides when needed.

## Changed
- **Centralized base URL resolution via instance method**  
  Refactored base URL access to ensure the correct instance method is used when resolving the active base URL, improving consistency and maintainability.
- **Service initialization flow updated**  
  Adjusted internal initialization logic so all API requests correctly respect the configured base URL (standard or EU-hosted).
- **Version bump**  
  Release version bumped to **1.0.7**.


## 1.0.6

**Released on:** 2026-01-19

## Added

- **Enhanced webservice setup error logging.**  
Improved error reporting during webservice registration by including the original exception message, providing clearer diagnostics when the setup process fails.

## Changed

- **Improved boolean evaluation logic.**  
Adjusted the `is_for_ue` method to ensure proper and safe boolean comparison, preventing unintended conditional behavior.

## Fixed

- **Webservice setup debugging limitations.**  
Resolved an issue where webservice registration failures did not expose sufficient context, making troubleshooting difficult.

## Changed

- **Release bump to 1.0.6**  
Updated the plugin version and release metadata to **1.0.6** to reflect the included improvements and fixes.

## 1.0.5

**Released on:** 2025-12-04

 **Compatibility note:** This version is compatible **only with Moodle 4.5**.

## Fixed
- **Upgrade savepoint order corrected**  
  Reordered the upgrade savepoint to prevent upgrade failures related to the `aiprovider_datacurso_userlimit`

## 1.0.4

**Released on:** 2025-12-02

Fixed
- add missing capabilities and web service functions

## 1.0.3

**Released on:** 2025-12-02

 **Compatibility note:** This version is compatible **only with Moodle 4.5**.

## Added
- **Automated release workflow for the plugin.**  
  A new GitHub Actions workflow was added to streamline/automate Moodle plugin releases.
- **Support only for Moodle 4.5.**  
  Added `$plugin->supported` in `version.php` to declare Moodle 4.5 as the only supported version.

## Changed
- **Release bump to 1.0.3**  
  The plugin release number was updated to **1.0.3**.
