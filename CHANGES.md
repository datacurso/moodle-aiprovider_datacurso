## [1.10.3-wp] - 2026-12-23

Request limit v2, privacy fixes and clearer messages when the AI usage limit is reached. The AI provider now words the refusals in plain language and tells the moment to try again as "today at 9:03 PM", "tomorrow at 8:00 AM" or "on Monday 21 December at 8:00 AM", in the time zone and language of the user, without the year.

New helper `\aiprovider_datacurso\local\reset_time::format()` words that moment; plugins that build their own limit text call it. The refusals for the usage limit, a licence over its site limit, a request counter that cannot be checked and a request that cannot be confirmed as coming from this site were rewritten in English and Spanish (always "usted" in Spanish).

Brings releases 1.10.2 and 1.10.3 of `MOODLE_405_STABLE` to Workplace, adapted to the configuration per tenant.

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Changed for Moodle Workplace
- **Every licence in use is registered, each with the limits of the tenants that use it**
  The new class `\aiprovider_datacurso\local\site_licence` gives the licence a tenant uses (its own, else the site licence; `site_licence::get(?int $tenantid)` is public so other plugins sign with the same one) and the licences in use. `site_config_service` registers each of them, and `config_signing_registered` keeps one fingerprint per licence, so one licence never overwrites the state of another. A tenant that switched the provider off is left out. The registration runs after the tenant configuration page is saved, after a tenant switches the provider from the plugins list, after a tenant saves the settings of a plugin, after the site licence changes and by the daily task.
- **Tenants that share one licence share one registered configuration**
  The token manager keeps one configuration per licence and site. When several tenants use the same licence, the most restrictive combination of their settings is registered for every counter: the limit is on when any of them has it on, with the lowest limit and the longest window of those that do, and one request at a time when any of them asks for it. So a tenant with a looser request limit gets the stricter one of a tenant it shares the licence with; give a tenant its own licence to keep its limits apart. The credit limit is not tightened this way: each request already carries the credit limit of its tenant in signed headers, so the shared registration holds the loosest combination (on only when all of them limit credits, highest limit, shortest window). A tenant without its own values has the ones of the site.
- **Every request is signed for the licence of its tenant**
  The plugin clients and the text, summary and image processors take the licence, the region and the credit limit headers of the tenant of the user the request is made for, and the token binds the request to that licence.
- **A privacy erasure or export reaches every licence that may hold data of the user**
  `remote_privacy` sends each request with the licence of the tenant of the user first and then with the site licence and every other licence a tenant has saved, because a user may have been moved between tenants. The stores report the combined outcome (the worst status, counts added, records joined), the circuit breaker is per service and licence, and the switch of the provider that applies is the site one and the one of the user's tenant. The retry task keeps the tenant of the user; it never keeps a licence key.
- The privacy metadata declares `tenant_id`, which the requests to the AI services and the course service carry on Workplace (not sent to the shop or the token manager). Backed by `identity_minimisation_test`.
- The local request limiter and its tests are removed, as on 4.5. The per-tenant credit limits and switch of the tenant configuration page are unchanged.

### Added
- **The AI tutor chat sessions are exported by the provider (`AIP-PRIV-001-R1`)**
  `remote_privacy` calls `POST /chat/sessions/export` for the user on this site and adds the conversations to the data
  export. It is a privacy route: no request limit, no credit limit headers, short timeouts. Services without it (404,
  405) leave the store `unsupported`, as before. The same conversations are also in the export of the AI tutor. Backed
  by `remote_privacy_test`, `privacy_remote_test` and `privacy_routes_test`.
- **The token manager data is erased and exported by the provider (`AIP-PRIV-001-R1`)**
  `remote_privacy` calls `POST /privacy/erase` and `POST /privacy/export` of the AI services, which forward them to the
  token manager, signed, with `{site_id, userid, scope: "user", account_deleted}`. The shop is reported from the same
  answer. An erasure is confirmed only when what remains was declared retained. Services without the routes (404, 405)
  leave both stores `unsupported`, as before. The export of a user has a section with the counts and records of the
  token manager. Backed by `remote_privacy_test`, `privacy_remote_test` and `privacy_provider_test`.
- **A refused signature of the course service privacy routes is named (`AIP-PRIV-001-R1`)**
  The course service runs an erasure or export only with a valid signature of the site and the `site_id` in the body,
  which every privacy request of the provider carries. A refusal (401) on a site that has not registered its signing
  secret is recorded as `sitenotregistered`; it, and an unavailable license check (503), stay pending and are retried.
  Backed by `remote_privacy_test`.
- **The token signs the counter and follow-up headers (signature version 2)**
  Every token carries `ver` 2, `svc` and `fu`: the exact values sent in `X-Service-Id` and `X-Follow-Up-Of`, empty when
  the header is not sent. The services count the messages of the AI tutor on their own counter and honour a follow-up
  only when they are signed. `header_lines()` signs `local_dttutor` as the service the AI tutor declares, and takes both
  values for other plugins. Backed by `request_signer_test` and `request_signing_test`.
- **The help of the request limit no longer says it can be turned off**
  The services apply their default limit, one request at a time included, when a site unticks **Enable request limit**;
  only Datacurso support raises or removes a limit, and **One request at a time** can be turned off only while the limit
  is ticked. The help texts and the README say so; the settings behave as before. Backed by `request_limit_help_test`.
- **An erasure left unconfirmed is kept until the final report (`AIP-PRIV-001-R1`)**
  The retry task remembers the stores erased without confirmation, also those of the data request that queued it, and
  its final event and notice include them. The notice lists apart what was not erased and what was not confirmed.
  Backed by `erase_remote_privacy_task_test`.
- **Failed remote erasures are retried (`AIP-PRIV-001-R1`)**
  New adhoc task `erase_remote_privacy_task` (18 attempts, a little over seven days; site administrators are notified
  through the message provider `remoteprivacyfailed` when it gives up), a status check that counts the pending ones, and `attempt`
  and `final` in the event `remote_privacy_incomplete`. Deleting a user queues the erasure of the course service, the AI
  tutor chat sessions and the token manager, with the account declared deleted. Backed by `erase_remote_privacy_task_test` and `remote_privacy_test`.
- **The privacy requests to the course service follow the URL of the site (`AIP-PRIV-001-R1`)**
  A client built without a URL now uses the course service URL the development settings of Course Creator AI configure,
  as the generation requests of Course Creator AI and Smart Rules AI do; without one the public service is used, as
  before. Backed by `ai_course_api_test`.
- The course service counts of files removed are reported, and files it could not remove (`files_failed`) leave the
  erasure unconfirmed and pending: the same erasure is sent again by the retry task until no file is left. Backed by
  `remote_privacy_test` and `erase_remote_privacy_task_test`.
- The site configuration also registers the request limit of Jedomi (`local_jedomi`, default 100 a day), now counted by the services.
- A 429 `request_site_limit_reached` (the license reached its maximum number of sites) shows its own message (en, es).
- `request_signer::header_lines()`: signed header lines (token, request id, identity of the component) for plugins that send their request with their own HTTP client.
- The privacy metadata declares the request counter and the 90-day log of the requests whose signature is not valid that the Datacurso services now keep (pseudonymous user, site, route, signature result, plugin); the unused local counter table stays declared.
- **Tool rounds follow the first call of their flow (`X-Follow-Up-Of`)**
  `datacurso_api_base::get_last_request()` tells the id of the last request (its `X-Request-Id`, the `jti` of its token) and `mark_follow_up_of()` makes the next requests send `X-Follow-Up-Of` with the id of the first call and the same `X-Service-Id` (`set_service_id()`), each with its own token. It replaces `mark_follow_up_of_counted_flow()`: the services decide whether the mark is honoured. Only plain identifiers are sent. A PUT is now sent as JSON, so its token signs the real bytes of the body.
- **Every request to the services is signed (request limit v2)**
  New `\aiprovider_datacurso\local\request_signer` builds a JWT (HS256, 60 seconds, one use id) with the signing secret of the site and the JWT library bundled with Moodle. It binds the request to the site, the license (hash), the user pseudonym, the plugin, the method, the path, the SHA-256 of the exact body that is sent and the hash of the credit limit headers, and it travels in `X-Datacurso-Token` together with `X-Request-Id` (the id of the token; a random one while the site has no secret yet). Both outbound paths send it (`datacurso_api_base` and the core AI processors, which now encode the body once so the hash is of the bytes sent). The registration of the site keeps its own HMAC. The secret is never sent, logged or put in a claim.
- **The message of a service refusal is a string of this plugin**
  A refusal (429 limit or request in progress, 503 limit unavailable in either text, 401 invalid signature, 403 credit limit) carries `message {string_id, string, string_args}`. The plugin shows its own string for a known `string_id`, in the language of the user and with the reset time in the user time zone, and the text of the service as plain text otherwise. What happens is still decided by `detail`. New strings `request_limit_unavailable` and `request_signature_invalid` (English and Spanish); `request_limit_exceeded`, `rate_limit_exceeded` and `request_in_progress` reuse `error_ratelimit_exceeded` and `error_request_in_progress`.
- **The limits of the site are registered with the token manager, signed (`POST /site-config`)**
  The services enforce the request limits, so the limits chosen here have to reach them verifiably. New `\aiprovider_datacurso\local\service\site_config_service` sends the site id and URL, the request limit of every counter (under the counter names of the services) and the credit limit of the provider, signed with an HMAC-SHA256 (`X-Config-Timestamp`, `X-Config-Nonce`, `X-Config-Signature` over `timestamp`, `nonce`, `POST`, `/site-config` and the exact body, so a signature is only valid for that route) keyed with a random 32-byte secret that the site creates on first use (`config_signing_secret`, never logged, exported or printed). The first registration of a license adds the secret to the body; later ones only sign. It is sent after the settings of a plugin are saved, after the license key changes and by the new daily scheduled task `\aiprovider_datacurso\task\sync_site_config`. A failure never breaks saving: a notice is shown, the error code is kept in `siteconfig_lasterror` and the task tries again. `datacurso_api_base` has two new protected hooks (`adds_identity_fields()` and `get_body_headers()`) that the new `site_config_client` uses to send exactly the body of the contract and to sign it. New development setting `tokenmanagerurl` (the services URL of the region when empty), new strings `siteconfig_syncfailed`, `task_sync_site_config`, `tokenmanagerurl` and `tokenmanagerurl_desc` in all the plugin's languages. Backed by `site_config_signer_test`, `site_config_secret_test`, `site_config_body_test`, `site_config_service_test` and `site_config_triggers_test`
- **The limit of the messages of the AI tutor is registered (`local_dttutor_messages`)**
  The services count the messages of the tutor in their own counter, but the site did not register its limit, so only the default of the service applied and the administrator had no setting for it. `request_limit_defaults` has the new counter (300 per day, the default of the service) and `SERVICE_COUNTED`, which lists the counters that only the service counts: Moodle stores and registers their limit and never counts them. The settings of the tutor show a new section "Request limit: messages", and the registration sends it as `local_dttutor_messages`. New strings `pluginsettings_requestlimit_heading_messages` and `pluginsettings_requestlimit_servicecounted` in all the plugin's languages (English in the packs without a translation). Backed by `tutor_messages_counter_test`
- **The provider erases and exports the remote data of a user (AIP-PRIV-001-R1)**
  New public API `\aiprovider_datacurso\local\remote_privacy`, resolved with `\core\di::get()`, with `erase(int $userid)` and `export(int $userid)`. Both compute the pseudonym read-only and return a `remote_privacy_result` with, per store, `status` (`erased`, `exported`, `nothing`, `unsupported`, `failed`, `skipped`), `detail`, `error` (an error code, never a message) and `confirmation`. The course service is called on `POST /privacy/erase` and `POST /privacy/export` once for `local_coursegen` and once for `local_coursedynamicrules`, with scope `user`; an erasure is `confirmed` only when the follow-up export comes back empty. The AI tutor chat sessions are erased with `POST /chat/sessions/purge` and confirmed by a second purge that finds no session; they have no export by user. The token manager and the shop are `unsupported`, with the pseudonym to quote to Datacurso support. A site without a pseudonym secret gets `nothing` everywhere and no request; a disabled provider or a missing license key gets `skipped` and no request. The requests go through the provider's clients (transport policy, audit event `external_request_completed` without the license key, the pseudonym or the answer), and no failure is thrown. Any plugin of the suite can call it from its own Privacy API. Backed by `remote_privacy_test`
- **The privacy API of the provider calls the remote erasure and export (AIP-PRIV-001-R1)**
  `delete_data_for_user()`, `delete_data_for_users()` and `delete_data_for_all_users_in_context()` call `remote_privacy::erase()` for the user after the local rows are deleted; a remote failure, even a thrown one, never stops the local deletion. `export_user_data()` adds the outcome of `remote_privacy::export()` per store under the new subfolder `privacy:export:remote`. The privacy strings `privacy:metadata`, `privacy:metadata:datacurso_ai_services` and `privacy:metadata:datacurso_course_service` and the README "Deletion of user data" section now say which stores the provider erases and exports, and how other plugins call the API. New string `privacy:export:remote` in all the plugin's languages. Backed by `privacy_remote_test` and `privacy_provider_test::test_course_service_erasure_is_done_by_the_provider`
- **The privacy export gives the user's pseudonym (AIP-PRIV-001-R1)**
  The README and the privacy strings say that the token manager and shop data is erased or exported by Datacurso support from the user's pseudonym, but nothing in the plugin showed that pseudonym to anyone. The privacy export of a user now includes it as metadata of the "Datacurso AI provider" folder (`pseudonym`), with a description saying that it is the identifier the Datacurso services know the user by and that it is the value to quote to Datacurso support. Since the remote stores may hold data under the pseudonym when no local row is left (the consumption mirror is synced on demand, the request counters exist only with a request limit, the AI tutor sessions leave no local row), `get_contexts_for_userid()` and `get_users_in_context()` now return the user context whenever the site has a pseudonym secret, and not only when the user has local rows. The delete paths are unchanged: the pseudonym is derived, not stored. A site without a secret never sent a pseudonym: then only local rows count, the export has no pseudonym and the secret is not created. New methods `outbound_privacy::has_pseudonym_secret()` and `outbound_privacy::get_existing_pseudonym()`, which never generate the secret; new string `privacy:export:pseudonym` in all the plugin's languages. Backed by `privacy_pseudonym_test`, `outbound_privacy_test::test_get_existing_pseudonym_matches_the_outbound_token_even_for_deleted_users` and `test_get_existing_pseudonym_does_not_create_the_secret`
- **Command line script that prints a user's pseudonym (AIP-PRIV-001-R1)**
  `php ai/provider/datacurso/cli/pseudonym.php --userid=N` prints the pseudonym of a user id, also for a deleted user or an id with no user record left, so an administrator can quote it to Datacurso support after the user is gone. On a site without a pseudonym secret it says that no pseudonym was ever sent and exits with an error, without creating the secret. The script only reads its options and prints: the behaviour lives in the new class `\aiprovider_datacurso\local\pseudonym_cli`. A missing, non-numeric, zero or negative id prints the help and exits 1; `--help` prints it and exits 0. New strings `cli_pseudonym_help` and `cli_pseudonym_nosecret` in all the plugin's languages. Backed by `pseudonym_cli_test` and `outbound_privacy_test::test_get_existing_pseudonym_matches_the_outbound_token_even_for_deleted_users`
- **An incomplete remote erasure or export is logged for the administrator (AIP-PRIV-001-R1)**
  The privacy API discarded the outcome of `remote_privacy::erase()`, so a store that failed, was skipped or stayed unconfirmed left no trace an administrator could see while the data request completed. When the outcome has such a store (`remote_privacy_result::has_failures()`), the privacy API now logs the new event `\aiprovider_datacurso\event\remote_privacy_incomplete` (system context, crud `d`, related user the Moodle user id), for the erasure and for the export (`other.operation` is `erase` or `export`). Its data holds only, per store, the status, the error code and the confirmation: never the pseudonym, the license key or any answer. The unsupported stores (token manager, shop) alone never trigger it. The README "Deletion of user data" section says where to find it and how to follow up. New string `event_remote_privacy_incomplete` in all the plugin's languages. Backed by `privacy_remote_test::test_incomplete_remote_erasure_is_logged_for_the_administrator`, `test_complete_remote_erasure_is_not_logged`, `test_erasure_without_secret_is_not_logged`, `test_incomplete_remote_export_is_logged_for_the_administrator` and `test_incomplete_event_refuses_other_data`

### Changed
- **The site URL and the timezone only travel where they are used (`AIP-PRIV-001-R1`)**
  The requests of the AI services carry no `timezone` (the CV and job matching routes included: it never changed their
  answers), and no privacy route carries `site_url` or `timezone`. The course generation requests keep both. The site
  URL reaches the token manager with the configuration of the site; once the site has registered it for its license, the
  AI services requests and the text and image processors (`X-Site-Url`) stop sending it. Until then they keep sending
  it, so the license check can still bind a free license to the site. Backed by `identity_minimisation_test`,
  `jedomi_contract_test`, `process_site_headers_test` and `privacy_provider_test`.
- **Smart Rules AI requests carry no site URL or timezone (`CDR-PRIV-001-R2`)**
  The shared transport leaves both out of the requests of `local_coursedynamicrules`; the site id, the pseudonym and the
  language are still sent, and every other component is unchanged. Backed by `datacurso_api_base_test`; the signature of
  the activity stream read with `request_signer::header_lines()` is pinned by `request_signer_test`.
- The privacy declaration adds the site URL sent to the token manager, describes its automatic erasure, export and
  retention, and says that the 90-day request log holds only the requests whose signature is not valid, accepted or
  refused. Backed by `privacy_provider_test`.
- **Moodle no longer counts requests (request limit v2)**
  The services hold the only request counter, reserved before the generation starts. `request_limiter`, `request_inflight`, `request_turn`, `request_use`, the refunds and the mark `mark_follow_up_of_counted_flow()` are removed, and `datacurso_api_base` and the core AI processors send every request. The limit settings, their form and consistency check, the signed registration of the limits and the translation of the refusals stay. The table `aiprovider_datacurso_reqlimit` stays, unused, with its privacy provider, until the update step of the next release drops it. The entries below that describe the counting in Moodle are superseded by this one.
- **The request limit is on by default for every suite service (MindFree report 5, `SOCIALCERT-SEC-002-RESIDUAL-002` and `DTT-SEC-006-R1`)**
  Until now the request limit existed only for Share Certificate AI and was off unless an administrator turned it on, so a user could send any number of simultaneous requests. Every suite service (`local_socialcert`, `local_datacurso_ratings`, `report_lifestory`, `local_forum_ai`, `local_assign_ai`, `local_dttutor`, `local_coursegen`, `local_coursedynamicrules`, `local_jedomi` and the provider's own Moodle AI actions) is now limited, and the limit is on when `ratelimit_{service}_requests_enable` was never stored, with the documented default of the new class `\aiprovider_datacurso\local\request_limit_defaults` (table in the README). An explicit choice still wins: stored values replace the defaults one by one, so existing sites keep what they saved (a stored 0 is kept too, but the services then apply their own default limit). Nothing errors when nothing is configured. `request_limiter::SUPPORTED_SERVICES` is removed; `is_supported()` now tells whether a counter has a default.
- **Flows are counted by their start, not by every internal request**
  Course Creator AI counts only `/course/init` (courses) and `/activity/init` (activities, in the new counter `local_coursegen_activity`), Smart Rules AI only `/activity/init`, and Tutor AI only `/chat/start/v2`; the reads, polls, uploads, feedback and replies of a flow already started do not consume and are never refused. A plugin can mark, on its server side, the rounds that follow a counted request with `datacurso_api_base::mark_follow_up_of_counted_flow()` (used by Jedomi so a question with tool rounds costs one); the mark is honoured only when the user already has a counted request in the window, so it never opens a flow for free.
- **`/activity/` belongs to the calling plugin**
  The routes `/activity/` are shared by Course Creator AI and Smart Rules AI and resolved to no service. They now resolve to the plugin named in the client (the `X-Plugin-Name` identity), so each has its own counter; this also lets their credit limit headers and audit log name the right service.
- **The provider's own settings page has a request limit, with a separate counter for images**
  The Moodle AI actions are limited (10 an hour for texts and summaries, 3 an hour for images, which cost about 26 times a text). The settings page of the provider and of Course Creator AI have one request limit section for each counter, and every page shows the default value that applies. The consistency warning is skipped for services that count flows.
- **A refusal carries the retry time**
  `\aiprovider_datacurso\local\request_limit_exceeded` (a `moodle_exception` with the code `error_ratelimit_exceeded`) is thrown, before anything is sent, with the moment to try again in `resetat`; the 403 `rate_limit_exceeded` answer of the service that carries `reset_at` raises it too.
- **One rule says which routes are privacy routes**
  The request limit (PR 99) matched `/privacy/...` and `/<service>/privacy/...` with a pattern, and the privacy timeouts and credit headers (PR 100) matched an exact list, so the two could disagree. The new `\aiprovider_datacurso\local\privacy_routes::is_privacy_path()` is the only rule: the union of the pattern and the exact `/chat/sessions/purge`. The request limiter, the in-flight turn, the `X-RateLimit-*` headers, the transport timeouts and `datacurso_api_base::is_privacy_path()` all call it. Backed by `privacy_routes_test`
- **A 429 of the services is the same refusal as the limit of the site**
  The Datacurso services now refuse with HTTP 429 and `{"detail": "request_limit_exceeded" | "request_in_progress", "reset_at": <epoch>}` when the user reached the request limit they enforce or already has a request running. `datacurso_api_base` and the processors of the Moodle AI actions map it to `\aiprovider_datacurso\local\request_limit_exceeded` and `\aiprovider_datacurso\local\request_in_progress` with the reset time (a short wait when the service gives none), so every plugin shows the message it already shows for the limit counted on the site. A 429 with another reason (such as the provider rate limit of Jedomi), or with a body that is not JSON, keeps the generic HTTP error. Backed by `service_rate_limit_answer_test` and `process_generate_text_test::test_429_request_limit_gives_the_message_of_the_site_limit`
- **Privacy API: the site configuration is declared as not personal data**
  The external location `datacurso_token_manager` declares the new field `siteconfig`: the site identifier and URL, the limits and the signing secret of the registration above. They are data of the site, not of a user, and the secret is never exported. New string `privacy:metadata:datacurso_token_manager:siteconfig` in all the plugin's languages
- **Security audit fixes for the site configuration and the privacy rule**
  The signing secret is created under a Moodle lock and read again once the lock is held, so two first registrations cannot produce two secrets; without the lock no secret is created. An HTTP 409 from `/site-config` is kept as the error code `siteconfigconflict`, the notice `siteconfig_conflict` (the limits are registered with another key and Datacurso support has to reset the registration) is shown when saving and on the provider settings page until a registration succeeds, and the secret is never regenerated automatically. A path with a `.` or `..` segment, an empty segment, `%`, a backslash or a control character is never a privacy route, and the client refuses a path with dot segments before sending it (`invalidrequestpath`). The setting `tokenmanagerurl` is used only when `$CFG->aiprovider_datacurso_allow_insecure_transport` is on, as it receives the license key and the signing secret; otherwise the services URL of the region is used. Backed by `privacy_routes_test`, `site_config_secret_test` and `site_config_service_test`
- **Privacy declarations and README no longer claim what the code does not support**
  The course service declaration now names the third-party model provider (DeepInfra by default, or Google Gemini). The README retention section drops the unverified claims of ephemeral service logs, a 55-day provider retention and Frankfurt hosting, and states what the services' code shows. Earlier entries that say remote erasure is handled through support describe those versions and are left unchanged.
- **Privacy routes do not carry the credit limit (AIP-PRIV-001-R1)**
  Requests of `datacurso_api_base` to `/privacy/erase`, `/privacy/export` and `/chat/sessions/purge` no longer send the `X-RateLimit-*` headers and are not counted by the request limit, so the services do not refuse an erasure or export because the user used up the credit limit of the service the data belongs to. This also applies to the purge the AI tutor sends. New method `datacurso_api_base::is_privacy_path()`. Backed by `privacy_route_limits_test`
- **A dead or slow service no longer stalls bulk user deletions (AIP-PRIV-001-R1)**
  The privacy routes used the timeouts of the AI generations (30 seconds to connect, 300 seconds per request), and a deletion makes up to six requests per user, so a dead service could hold the data privacy cron for minutes per user. The privacy routes now give up after `transport_policy::PRIVACY_TIMEOUT` (20 seconds) with `transport_policy::PRIVACY_CONNECT_TIMEOUT` (5 seconds) to connect; every other route keeps its timeouts (`transport_policy::curl_options()` takes the connect timeout as an optional argument). `remote_privacy` also has a circuit breaker per service, kept in a request cache shared by every instance: once the course service or the AI services fail with a transport error (no connection, timeout, empty answer) or a 5xx, no other request is sent to that service in the same PHP process, and its stores report `skipped` with the new error `remote_privacy::ERROR_SERVICE_DOWN` (`servicedown`). A 4xx answer, such as a license not allowed, does not open it. `remote_privacy::reset_circuit_breaker()` closes it. Backed by `privacy_route_limits_test::test_privacy_routes_use_the_short_privacy_timeouts`, `remote_privacy_test::test_transport_failure_stops_later_calls_to_that_service`, `test_server_error_stops_later_calls_until_the_breaker_is_reset` and `test_refusal_does_not_stop_later_calls`
- **The privacy metadata declares what the shop and the token manager keep (AIP-PRIV-001-R1)**
  The external location `datacurso_shop` declared only the license key, although the shop keeps the credit consumption ledger per user. It now also declares `userid`, `service`, `action`, `credits`, `balance` and `timecreated`, and its summary says that this site sends the shop only the license key, that the ledger is kept while the license exists and that ledger rows written before 1.6.0 hold the Moodle user id. The new external location `datacurso_token_manager` declares what the token manager keeps per license, site, pseudonym and service: `licensekey` (a digest of the key, not the key), `site_id`, `userid` (the pseudonym), `service_id`, `ratelimit` (the credit limit window) and `consumption` (the consumption records of requests that carry a request id, such as Jedomi); its summary says that it receives these data from the AI services and not from Moodle. New strings `privacy:metadata:datacurso_shop:*` and `privacy:metadata:datacurso_token_manager*` in all the plugin's languages. Backed by `privacy_provider_test::test_declares_four_external_locations`, `test_shop_location_declares_ledger_fields` and `test_token_manager_location_declares_kept_fields`
- **The README states how the remote data of a user is erased (AIP-PRIV-001-R1)**
  The "Deletion of user data" section said that the course service was the only Datacurso service storing data per user and that Smart Rules AI retried its erasure until confirmed. It now lists, per store, what is kept per pseudonym, the erase and export operation and who calls it, and the retention: the course service (erased and exported by the provider, see Added; purged after 30 days by default), the AI tutor chat sessions of the AI services (erased by the provider and by the Privacy API of `local_dttutor`; 7 days from the last use), and the token manager and the shop (no privacy endpoint yet; requested from Datacurso support with the user's pseudonym, which the site can always recompute; kept while the license exists). "What the token manager service keeps per user" now matches the metadata, and the new section "Credit limit coverage" lists which outbound paths carry the `X-RateLimit-*` headers and which do not

### Fixed
- **The refusal "request limit unavailable" has its own error code**
  `\aiprovider_datacurso\local\request_limit_unavailable` was raised under the code of the generic HTTP error (503) and only replaced its message, so any layer that rebuilds the text from the code (the AJAX web service layer) showed "Unexpected error (HTTP 503)". It now uses the error code `request_limit_unavailable`, whose string is the dedicated text, so it shows everywhere. Tests: `tests/httpclient/service_message_test.php`
- **One out-of-range limit no longer makes the whole registration fail**
  A limit above 10 million or a window above 366 days made the token manager answer 422 for the whole `/site-config` body. Each counter, and the credit limit with its window (up to 10 000 000 000 credits and 366 days), is now clamped to the range the service accepts, a developer notice names what was clamped, and the rest registers. Backed by `site_config_body_test`
- **The request limit settings say that the service keeps its own maximum, and the token manager URL that it needs the development flag**
  A value above the default applies only in Moodle, because the service accepts only stricter values; raising the service maximum is done by Datacurso support. `tokenmanagerurl` states that it is ignored without `$CFG->aiprovider_datacurso_allow_insecure_transport`. New strings `pluginsettings_requestlimit_servicemax` and `tokenmanagerurl_flagnote` (en, es, English fallback in the other packs)
- **The pseudonym secret is created under a lock**
  `outbound_privacy::get_pseudonym_secret()` creates the secret under a Moodle lock and reads it again once the lock is held, as the signing secret does, so two first requests never create two secrets and orphan the pseudonyms already sent. Without the lock no secret is created (`locktimeout`). Backed by `outbound_privacy_test`
- **The Moodle AI actions identify the site to the service**
  The text, image and summary processors sent neither the site identifier nor its URL, so the plugins service could not find the registered limits and applied its defaults. They now send `X-Site-Id` and `X-Site-Url`, the headers the service reads for these routes, because the body of these routes is forwarded to the model.
- **The reset time of a service refusal is bounded to the next 24 hours**
  The `reset_at` of a 429 (`request_limit_exceeded`, `request_in_progress`) and of the older 403 (`rate_limit_exceeded`) comes from the network, so a damaged or hostile value (a huge number, a past time, text) could push a retry centuries ahead. It is now kept only when it is between now and 24 hours ahead (`service_refusal::bounded_reset_at()`); otherwise the usual short wait applies, or the plain message without a time for the old 403. Backed by `service_rate_limit_answer_test` and `process_generate_text_test`
- **A failed registration of the limits is visible and a refused signature has its own code**
  The provider settings page now shows the last error of the registration of the limits (`siteconfig_lasterror`) with its code until a registration succeeds, and the time of the last success (`siteconfig_lastsync`). An HTTP 401 from `/site-config` is reported as `siteconfigunauthorized` with its own notice, like the 409 already was; the daily task prints the code with `mtrace`. New strings `siteconfig_lasterror`, `siteconfig_lastsync` and `siteconfig_unauthorized` in all the plugin's languages. Backed by `site_config_service_test`
- **User names are escaped in the user filter of the consumption report (AIP-PRIV-001-R1)**
  The user autocomplete of the report charts showed the full name returned by `aiprovider_datacurso_get_users`, which the core autocomplete renders as HTML (`{{{label}}}` and an option appended as markup). The name was protected only by the `PARAM_TEXT` cleaning of the web service returns. `user_service::get_users()` now escapes it with `s()`, so a name holding markup is shown as text. Backed by `user_service_test::test_get_users_escapes_the_full_name` and `test_web_service_returns_the_escaped_full_name`
- **The privacy strings and comments no longer describe a remote erasure that does not exist (AIP-PRIV-001-R1)**
  `privacy:metadata`, `privacy:metadata:datacurso_ai_services` and `privacy:metadata:datacurso_course_service` said that remote erasure was handled through Datacurso support, and the docblocks of `export_user_data()` and `delete_user_data()` described a hypothetical `request_remote_export()` / `request_remote_erasure()` contract. The strings and docblocks now state what is exported and deleted locally, that the course service and the AI services data is erased by the provider through its own Privacy API (see Added), and that the token manager and the shop data is requested from Datacurso support with the user's pseudonym. In German, French, Indonesian, Brazilian Portuguese and Russian, `privacy:metadata` no longer says that the plugin stores no personal data, and the privacy strings that fell back to English are translated. Backed by `privacy_provider_test::test_remote_store_privacy_strings_exist_in_every_language` and `test_course_service_erasure_is_done_by_the_provider`

### Security
- **One request at a time per user and plugin, enforced by the services**
  A script could send the whole allowance of the request limit at the same instant. The services now reserve one counted request at a time per user and plugin (on by default); the setting of each plugin (`ratelimit_{service}_requests_single`) is registered, signed, with the token manager, and only that signed registration can turn the turn off. Moodle takes no turn itself.
- **Privacy requests are never limited**
  Any path whose first or second segment is `privacy` (`/privacy/delete`, `/<service>/privacy/delete`) is outside the request limit, so a deletion of personal data can never be blocked by it.

## [1.10.1-wp] - 2026-12-02

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

**Brings the provider settings and plugins list changes of `MOODLE_405_STABLE` (commit 5299ac8, its [1.10.1] entry) to Workplace**, adapted to the configuration per tenant: the provider row of the plugins list acts on the scope of whoever uses it. No data migration is needed: the site limit keeps its config names (`ratelimit_aiprovider_datacurso_*`), a tenant keeps its values in the tenant configuration table, and the tenant switch keeps its single source of truth (`provider_enabled`, `\aiprovider_datacurso\local\provider_status`).

### Added
- **The provider is the first row of the plugins list, for the scope shown**
  The plugins tab (`admin/report_sections.php?tab=pluginslist`) now starts with the Datacurso AI Provider itself, always shown as installed. New class `\aiprovider_datacurso\local\provider_settings` and `plugin_list_page::create($tenantid, $scopenotice, $scopeselector)`; new strings `plugindesc_provider` and `provider_sitedisabled_note` in all the plugin's languages. The existing `aiprovider_datacurso_set_plugin_enabled` web service accepts the component `aiprovider_datacurso`, after the same scope check as the suite plugins (`plugin_settings::require_manage_scope()`); the provider is never stored as a suite plugin state and is not added to `suite_plugins`. Backed by `provider_settings_test`, `plugin_list_page_test` and `set_plugin_enabled_test`
  - **Site scope** (a site administrator with the scope selector on "Site default", or any site without tenancy): the switch is the real state of the provider, the one of `Site administration > General > AI > AI providers`. It needs `moodle/site:config` and goes through the core API (`\core\plugininfo\aiprovider::enable_plugin()`, which writes the config log and resets the plugin caches), exactly as on the 4.5 line; a user without `moodle/site:config` gets no switch. The settings link opens `admin/plugin_settings.php?component=aiprovider_datacurso&tenantid=0`.
  - **Tenant scope** (a tenant administrator, or a site administrator who chose a tenant in the scope selector): the switch is the tenant switch of the provider (`provider_status::set_tenant_enabled()`, the same value the tenant configuration page saves, logged as `provider_enabled (tenant <id>)`), and the settings link opens the tenant configuration page of that tenant (`admin/settings_tenant.php?tenantid=<id>`), where the tenant license key, switch and limit of the provider's own actions live. A tenant administrator never reaches the site scope (the service answers `nopermissions` for tenant 0 or another tenant), so they can toggle neither the core provider nor another tenant.
  - **Provider disabled for the whole site**: following `provider_status`, the site switch wins over every tenant (`provider_status::is_enabled()` is the site switch and the tenant switch). The tenant row therefore shows the provider disabled, offers no switch and says "Disabled for the whole site in Site administration > AI > AI providers." instead. The web service, if called anyway, still saves the tenant switch (as the tenant configuration page does) but answers the effective state, which stays disabled.
- **Settings page of the provider in the plugins list (site scope)**
  `admin/plugin_settings.php?component=aiprovider_datacurso` shows only the site credit limit of the provider's own text and image actions, with the same config names and validation as before; it has no license key, no "Enabled" field, no request limit and no extension. A license key submitted to it is ignored. For a tenant scope the page redirects to the tenant configuration page of that tenant, and `plugin_settings_form::save()` refuses the provider on a tenant scope (`nopermissions`), so the tenant limit is only written by the tenant configuration page (one storage, `limit_settings`). The page title and breadcrumb use the provider name. Backed by `plugin_settings_form_test`
- **The tenant configuration page can edit a named tenant**
  `admin/settings_tenant.php` accepts an optional `tenantid`, checked with `plugin_settings::require_manage_scope()` (new `settings_tenant_form::resolve_scope()`; `settings_tenant_form::save()` takes the tenant as an optional second argument): a site administrator may edit any tenant from the provider row of a tenant scope, and a tenant administrator only their own one. Without the parameter the page edits the tenant of the current user, as before. On Workplace, tenant 0 (the site scope) redirects to the provider page of the plugins list. The site license key is still never shown to a tenant administrator (`hides_site_licence()` now checks the tenant edited, which for them is always their own). Backed by `settings_tenant_form_test`

### Changed
- **The provider settings page only holds the license key**
  `Site administration > General > AI > AI providers > Datacurso` keeps the license key (now built by `provider_settings::create_license_key_setting()`, still forgetting the resolved region on change) and, on Workplace, the link to the tenant configuration page. The link to the plugins list was removed from it. The unused class `admin_setting_duration_unit` and the unused string `ratelimits_heading` were removed. `admin_setting_ratelimit_window` and `admin_setting_credit_per_action` never existed on this branch. The strings `providerlimits_heading` and `ratelimits_moved_desc` are kept, because the tenant configuration page still uses them. Backed by `settings_test`

### Fixed
- **Plugin specific fields have their own section**
  On the settings page of a plugin (site default), the fields of its settings extension (for example those of Jedomi) were shown inside the last limit section. They now have their own expanded section, "<plugin> settings", after the limits. New string `pluginsettings_extension_heading` in all the plugin's languages. Backed by `plugin_settings_form_test::test_extension_fields_live_under_their_own_header`
- **A license that is not bound to the site, or whose subscription is not active, says so**  
  The Datacurso services refuse a request with `site_not_allowed` (a license used from a site it is not bound to) or `subscription_inactive`, and the clients only knew three reasons, so these two ended as the generic "You are not allowed to perform this action with the current license". Each now has its own message, without links, so the person knows what to ask the administrator for.

## [1.10.0-wp] - 2026-11-30

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

**Upgrade note:** The upgrade creates the table `aiprovider_datacurso_reqlimit`. The request limit is off by default, so no tenant changes behavior when it upgrades. A site that ran release 1.10.0 of `MOODLE_405_STABLE` (2026113000) and then moves to this branch gets the Workplace schema (settings per tenant and tenant of each consumption record) in the same upgrade.

**Brings release 1.10.0 of `MOODLE_405_STABLE` to Workplace**, adapted to the configuration per tenant.

### Added
- **Per-user request limit, enforced inside Moodle before the request is sent (Mindfree SOCIALCERT-SEC-002-RESIDUAL-001)**
  The credit limit is counted by the Datacurso service after the AI answers, so a user who sent many requests at the same time could exceed it (with a limit of 1, ten simultaneous requests all passed). Share Certificate AI (`local_socialcert`) now also has a request limit, off by default (the engine is generic, but only the services in `request_limiter::SUPPORTED_SERVICES` offer and enforce it; today only that one). New class `\aiprovider_datacurso\local\request_limiter` counts each request of a user and service before it leaves Moodle, in the single place of each outbound path (`datacurso_api_base::dispatch()` for the plugins, including `request_raw()`, and `abstract_processor::query_ai_api()` for the core AI actions). The counter of a user and service is read and updated under a Moodle lock (`\core\lock\lock_config::get_lock_factory('aiprovider_datacurso')`), so parallel requests cannot overtake it; if the lock cannot be obtained the request is refused (fail closed). A request that is refused is not sent and reaches the caller as the same "rate limit exceeded, try again on <date>" error the service gives (`moodle_exception` `error_ratelimit_exceeded` for the plugins, errorcode 403 for the core actions), with the end of the window as the date. The count is taken before sending, so a request that later fails still counts. Requests without a user (cli, cron), to a path no service claims and to a service that does not support the limit are not limited. The user a consumer plugin names in the request, by Moodle id or by the pseudonym it derived, is mapped back to the local user, so the counters are kept per local user. New table `aiprovider_datacurso_reqlimit` (userid, service, windowstart, requests, timemodified; unique index on userid and service), identical to the 4.5 line, with its upgrade step, and its declaration, export and deletion in the Privacy API. The request limit stays in Moodle: it is not sent to the services. Backed by `request_limiter_test`, `limit_settings_test`, `request_limit_enforcement_test`, `privacy_reqlimit_test` and `upgrade_test`
- **The limits are edited on the settings page of each plugin, per scope, as in release 1.10.0 of the 4.5 line**
  In the plugins list (`report_sections.php?tab=pluginslist`) every installed suite plugin has a **Settings** link to `/ai/provider/datacurso/admin/plugin_settings.php?component=<plugin>`, which shows "Enabled", the credit limit (enable, credits per window, window and credits per action) and, only for Share Certificate AI (`local_socialcert`), the request limit (enable, requests per window, 10 by default and at least 1, and a window in minutes, hours or days), with the same fields, strings and validation as the 4.5 line, and the warning that appears, without blocking the save, when the two limits contradict (new class `limit_consistency`, strings `limitconflict_*`). On Workplace the page edits the scope chosen with the existing scope selector: a tenant or the site default, and a line at the top names it (new string `pluginscope_tenant_named`, `plugin_settings::describe_scope()`). A tenant keeps its own values in the tenant configuration (`ratelimit_{service}_enable|limit|window_value|window_unit|creditperaction` and `ratelimit_{service}_requests_*`, the names the limiters already read); the site default keeps the names and JSON windows of the 4.5 line, and a tenant that saved nothing inherits it. Saving the site default drops the values the former tenant form kept for the no-tenant scope, which would shadow it. The request limiter keeps counting with the limit of the tenant of the user. `limit_settings` now reads and writes both limits for a scope (`get_credit_settings()`, `save_credit_settings()`, `get_request_settings()`, `save_request_settings()`, all with an optional tenant). The tenant configuration page (`settings_tenant.php`) no longer has the limits of the suite plugins: it keeps the licence key, the tenant switch of the provider and the limit of the provider's own text and image actions (new heading `providerlimits_heading`), which it now reads and saves through `limit_settings`, with a link to the plugins list (string `ratelimits_moved_desc`, also on the provider settings page, now pointing to the plugins list). Saving it leaves the limits of the suite plugins as they are. The licence key stays hidden from tenant managers. Backed by `limit_settings_test`, `limit_consistency_test`, `plugin_settings_form_test` (including two tenants), `plugin_settings_test`, `plugin_list_page_test` and `settings_tenant_form_test`
- **The "Datacurso AI settings" tab is a pointer page, as the Configuration tab of the 4.5 line**
  `report_sections.php?tab=config` has no form: it says whether the Datacurso AI provider is enabled in Moodle (a warning with a link to the AI providers page when it is not) and has a button that opens the provider settings page in a new browser tab (a user who may manage the configuration but cannot see the site settings is sent to the tenant settings page). New class `output\config_page`, template `config_page` and strings `config_open_settings`, `config_provider_*`, `pluginsettings_creditlimit_*` in all the plugin's languages. Backed by `config_page_test`

## [1.9.0-wp] - 2026-11-24

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

**Brings releases 1.8.0 and 1.9.0 of `MOODLE_405_STABLE` to Workplace**, adapted to the configuration per tenant.

### Added
- **`request_raw()` returns the body of an answer without decoding it, and every billed Jedomi action has a label**
  The new public method `datacurso_api_base::request_raw(string $method, string $path, array $body = []): string` (on `ai_services_api` and `ai_course_api`) sends exactly the request `request()` sends, including the `tenant_id` of the user and the tenant licence, through the same shared `dispatch()`: the same checks before sending (provider enabled for the site and for the tenant, AIP-SEC-003; licence key; HTTPS), the same timeouts and the same audit event. Error answers raise the same exceptions as `request()`; only the body of a successful answer is returned unchanged, so binary routes such as `POST /jedomi/v1/audio/speech` no longer fail with `jsondecodeerror`. The consumption history now names `/jedomi/v1/audio/speech` ("Generate Jedomi voice answer"), `/jedomi/v1/audio/transcriptions` ("Transcribe Jedomi audio") and `/jedomi/v1/files/read` ("Process a file or image with Jedomi"). New strings `generate_jedomi_speech`, `transcribe_jedomi_audio` and `read_jedomi_file` in all the plugin's languages. Backed by `request_raw_test` (including `test_request_of_a_disabled_tenant_never_reaches_the_service`), `provider_test::test_get_actions_labels_every_billed_jedomi_route` and `consumption_service_test::test_jedomi_action_rows_resolve_to_their_labels`
- **Hidden development settings page for the AI services URLs**
  `/ai/provider/datacurso/admin/devsettings.php` holds `devservicesurl` and `devservicesurleu` for development or staging sites only. It is not linked from any menu nor found by the admin search, and only site administrators can use it. `ai_services_api` uses, in this order, the URL passed to its constructor, the development URL of the region and the production URL of the region (`ai_services_api::configured_base_url(bool $eu)`); a European licence never falls back to the standard development URL. On Workplace the second constructor argument may still be a tenant id, whose licence and region then decide the URL. New strings `devsettings`, `devsettings_desc`, `devsettings_effectiveurl`, `devsettings_saved`, `devservicesurl`, `devservicesurl_desc`, `devservicesurleu`, `devservicesurleu_desc` and `devservicesurl_invalid` in all the plugin's languages; README section "Development settings". Backed by `ai_services_api_test` and `devsettings_form_test`

### Changed
- **Jedomi has a credits-per-action value for each of its actions, per tenant**
  Jedomi lists four billed actions, `chat`, `speech`, `transcription` and `file_read`, 2 credits each by default, resolved from the route Jedomi calls; any other Jedomi route uses `default`. A tenant may save its own values in its Datacurso AI settings, and a tenant without them follows the site-wide values. A `{"default": N}` saved before this version, for the site or for a tenant, keeps applying to every Jedomi action, and the tenant settings form prefills every action with N, until new values are saved. Backed by `provider_test` (including `test_tenant_overrides_the_jedomi_credits_of_each_action`), `ratelimiter_test` and `settings_tenant_form_test::test_jedomi_actions_prefill_from_a_saved_default`, `test_jedomi_saved_action_wins_over_the_legacy_default` and `test_other_service_actions_do_not_prefill_from_a_saved_default`
- **CI uses the standard Jenkinsfile for Moodle 4.5**
  `Jenkinsfile.moodleplugin` runs the plugin CI on MariaDB and PostgreSQL; the stale root `Jenkinsfile` is removed

### Fixed
- **Rate limit windows in months and years**
  A window saved in months or years was enforced as one hour. Months now count 30 days and years 365 days, as on `MOODLE_500_STABLE`. Backed by `ratelimiter_test::test_window_units_map_to_their_length`
- **A site that ran 1.8.0 or 1.9.0 of `MOODLE_405_STABLE` gets the Workplace tables and columns**
  Those versions (2026111100 to 2026111900) are above the 2026111001 repair, so a site moving from them to this branch skipped it. The new step 2026112400 creates the table `aiprovider_datacurso_tenant_config` and the fields `tenant_id` and `licence` of `aiprovider_datacurso_consumption` when they are missing (the rows mirrored without them are pulled again), and leaves a Workplace site as it is. Backed by `upgrade_test::test_a_site_from_the_moodle_branch_1_9_gets_the_workplace_schema` and `test_a_workplace_1_7_3_site_keeps_its_records`
- **The site installs when a suite plugin asks for the tenant before tool_tenant exists**
  `tenant_resolver::get_tenant_id()` resolves no tenant during the initial install, when the tables of `tool_tenant` may not exist yet; the settings of `report_lifestory` asked for it and the install failed with `Table "tool_tenant" does not exist`. Backed by `tenant_resolver_test`

## [1.7.3-wp] - 2026-11-11

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Security
- **The Datacurso AI settings never show the site licence key to tenant managers**
  Since 1.7.2-wp a manager holding `aiprovider/datacurso:manageconfig` may open the Datacurso AI settings of their tenant. When the tenant had no licence key of its own, the "License key" field was filled with the site licence key, so the manager could read it with the unmask button, and saving the form copied the site key into the tenant configuration. Now, for a user without `moodle/site:config`, a tenant with no key of its own gets an empty field with the note "Uses the site licence", and the site key is never sent to the browser; saving the form with the field empty stores nothing, so the tenant keeps using the site licence. A key stored for the tenant is shown to its managers and kept as before, and site administrators see the form as before. The rate-limit fields the form fills from the site configuration hold no secret and are unchanged. New string `licensekey_usessitelicence` in all the plugin's languages. Backed by `settings_tenant_licence_key_test` (`test_tenant_manager_never_receives_the_site_key`, `test_saving_an_empty_key_stores_nothing`, `test_tenant_with_its_own_key_sees_and_keeps_it` and `test_site_administrator_still_sees_the_site_key`)

## [1.7.2-wp] - 2026-11-11

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

**Brings the security controls of `MOODLE_405_STABLE` that this branch lacked:** the provider "Enabled" switch (1.7.0), the separation of reading the reports from changing the configuration (AIP-SEC-003, 1.6.0) and the Jedomi call contract tests (1.7.0), adapted to the configuration per tenant of Workplace.

### Security
- **The AI clients respect the provider's "Enabled" switch, for the site and for each tenant**
  With the provider disabled in Site administration > AI > AI providers, `ai_services_api` and `ai_course_api` (through `datacurso_api_base`) refuse every AI request, upload and download of every tenant with the `providerdisabled` exception before a connection is opened, so no plugin that uses them reaches the AI services and no credit is consumed; the refusal is logged by the audit event as `refused` with that error code. On Workplace a tenant may also switch the provider off for itself with the new "Enabled for this tenant" field of its Datacurso AI settings (`provider_enabled` in the tenant configuration): the requests of its users are refused with `providerdisabled_tenant`, the core AI actions of its users return that message without calling the service and are logged as `refused`, and the other tenants keep working. The site switch always wins over the tenant one, and every change of the tenant switch is written to the config log naming the tenant. The shop client (`datacurso_api`) is not affected, so balance, consumption history and synchronisation keep working. The rules live in the new `\aiprovider_datacurso\local\provider_status` class. New strings `providerdisabled`, `providerdisabled_tenant`, `provider_enabled` and `provider_enabled_desc` in all the plugin's languages. Backed by `provider_disabled_test` (the five cases of `MOODLE_405_STABLE` plus `test_disabled_tenant_refuses_its_requests_and_other_tenants_keep_sending`, `test_site_switch_wins_over_an_enabled_tenant`, `test_a_tenant_without_a_saved_value_follows_the_site_switch` and `test_tenant_switch_changes_are_written_to_the_config_log`), `external_request_completed_test::test_disabled_provider_logs_refused_without_a_connection` and `test_core_ai_action_of_a_disabled_tenant_is_refused_and_logged`; `datacurso_api_base_test` and `datacurso_api_plugin_headers_test` now enable the provider, as on `MOODLE_405_STABLE`
- **Upgrade keeps existing sites sending**
  Until 1.7.1-wp the AI clients ignored the switch, so a site could use the suite plugins with the provider switched off in AI providers. The upgrade to 2026111101 switches the provider on when nobody ever changed its switch (no `config_log` row), so nothing stops working; a switch an administrator turned off stays off and now stops the AI requests. Turning the switch on also lets core AI offer the provider's actions where its placements are enabled, as with any enabled provider. No tenant value is written, so every tenant follows the site switch until it saves its own. Backed by `upgrade_test::test_upgrade_keeps_the_ai_clients_sending_when_nobody_touched_the_switch`, `test_upgrade_keeps_the_provider_off_when_an_administrator_switched_it_off` and `test_upgrade_keeps_an_enabled_provider_on`
- **Changing the configuration needs its own capability, per tenant (AIP-SEC-003)**
  The Datacurso AI settings page (license key, the new tenant switch and the per-service rate limits) and its tab in the reports page are now offered through `settings_tenant_form::can_manage()`: `aiprovider/datacurso:manageconfig` (`RISK_CONFIG`, granted to no archetype) or `moodle/site:config` as before. Holding only `aiprovider/datacurso:viewreports`, the read capability granted to managers, gives neither the tab nor the page. Saving moved from the page into `settings_tenant_form::save()`, which checks the capability again, so a reports-only user cannot post to it either, and always writes to the tenant of the current user, so nobody changes another tenant from it. Cancelling the form now returns to the reports page, which a user without `moodle/site:config` can open. Site administrators keep their access. Grant `aiprovider/datacurso:manageconfig` through a role override to the managers, including tenant managers, who must change the configuration of their tenant. Backed by `access_control_test` (`test_manageconfig_capability_is_declared`, `test_viewreports_only_user_cannot_manage_config`, `test_viewreports_only_user_cannot_save`, `test_manageconfig_user_can_save`, `test_site_administrator_can_save`, `test_save_switches_the_provider_for_the_tenant`, `test_manageconfig_user_changes_only_their_own_tenant` and `test_form_offers_the_tenant_switch_enabled_by_default`) and by the new scenarios of `tests/behat/access_control.feature`

### Added
- **Jedomi call contract on the AI services client**
  A call to `/jedomi/v1/chat/completions` is pinned to send `License-Key`, Jedomi's `X-RateLimit-*` headers when its limit is enabled, the pseudonymised `userid`, `site_id`, `lang`, `site_url` and, on Workplace, the `tenant_id` of the user, and no `timezone`, keeping `model` and `messages` as given; and the answers of plugins-ai are pinned to their exceptions: 400 `jedomi_invalid_model`, 429, 502 and 504 as `httperror` with the status, 403 without credit as `notenoughtokens` and 403 over the window limit as `error_ratelimit_exceeded`, never echoing the body. Backed by `jedomi_contract_test::test_chat_call_sends_the_headers_and_fields_plugins_ai_requires`, `test_chat_call_without_a_jedomi_limit_sends_no_rate_limit_headers` and `test_error_answers_become_provider_exceptions`

## [1.7.1-wp] - 2026-11-11

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

**Brings release 1.7.1 of `MOODLE_405_STABLE` (fixes of the third Mindfree report) to Workplace.** It also brings the user pseudonym of `MOODLE_405_STABLE` (`outbound_privacy`), as it is there. The provider "Enabled" switch (`providerdisabled`) of `MOODLE_405_STABLE` is not part of this branch and is not ported.

### Fixed
- **A site that ran the provider of MOODLE_405_STABLE gets the Workplace tables and columns**
  Moodle only runs the upgrade steps numbered above the installed version. A site that had the provider 1.7.0 (2026110400) or 1.7.1 (2026111000) of `MOODLE_405_STABLE` and then moved to this branch skipped the Workplace steps 2025121900 (table `aiprovider_datacurso_tenant_config`) and 2026100800 (fields `tenant_id` and `licence` of `aiprovider_datacurso_consumption`), and the consumption history failed with `Unknown column 'rbalias3.tenant_id' in 'WHERE'`. The new step 2026111001 creates whatever of them is missing and leaves a site that already has them as it is; when the fields are added, the mirrored rows that carry no tenant are emptied and pulled again on the next visit, as 2026100800 does. Its number is above 1.7.1 of `MOODLE_405_STABLE`, so a site on that release can move to this branch without a downgrade. Tests: `tests/upgrade_test.php`

### Changed
- **The AI services no longer receive the user's timezone where they do not use it (AIP-PRIV-001-R1)**
  Requests of the AI services client (`ai_services_api`) carried the user's `timezone` on every route, although the AI services read it only on their CV and job matching routes. It is now sent only on paths starting with `/cv/` or `/jobmatch/`; every other request and upload of that client leaves it out. The course service client (`ai_course_api`), which uses it, keeps receiving it, and `site_id`, `site_url`, `userid`, `lang` and `tenant_id` are sent as before. Backed by `timezone_minimisation_test::test_ai_services_request_omits_timezone`, `test_ai_services_upload_omits_timezone`, `test_cv_and_jobmatch_routes_keep_timezone` and `test_course_client_keeps_timezone`
- **The README documents the privacy of the requests**
  New "Privacy and audit" section: the audit event, the transport security, what the services receive, how the user pseudonym is computed and what changes when a site updates to it, how deletion of a user is handled today, what the token manager service keeps per user, the retention of the data at the services, where the European services are hosted, and the remote erase operation of the course service

### Removed
- **GitHub Actions workflows**
  The `.github` folder (the plugin CI workflow) is removed. CI runs on Jenkins, which publishes the required status check and blocks merges until every test and validation passes.

### Security
- **The user identifier sent to the Datacurso services is a pseudonym (AIP-PRIV-001-R1)**
  Every request to the AI services, the course service and the shop carried the raw Moodle user id as `userid`. It now carries a site-scoped pseudonym, as on `MOODLE_405_STABLE`: an HMAC-SHA256 of the id, truncated to 32 hexadecimal characters, keyed with a per-site random secret (`pseudonym_secret`) that the plugin generates at install and in the new upgrade step 2026111002, never sends to the services and never regenerates; it is not the site UUID sent as `site_id`. The token is stable per person and site, so the services keep their per-user accounting and rate limits. It is derived in one place per path: the base API client (`datacurso_api_base`, requests, uploads and downloads, where a numeric id handed by a consumer plugin is pseudonymised and a pseudonym it already derived is kept) and the core AI processors (`abstract_processor::query_ai_api`, which still resolves the tenant licence from the local user). `site_id`, `site_url`, `lang` and `tenant_id` are sent as before. New class `\aiprovider_datacurso\local\outbound_privacy` (`pseudonymise_userid()`, `is_pseudonym()`, `pseudonymise_userid_value()`, `get_pseudonym_secret()`, `resolve_pseudonym()`) and application cache `aiprovider_datacurso/pseudonyms`; the consumption synchronisation resolves a pseudonym back to the local user (and so to its tenant), keeps a shorter all-digit value as a user id (history written before this version) and stores 0 for anything else; the audit event never reverses a pseudonym to name a related user. There is no data migration: after the update every user has a new identifier at the services, so per-user consumption counters and rate-limit windows start again (the licence totals are kept), the consumption recorded under the old identifier stays in the shop history without a user, and the data the course service stored under the old identifier is not reached by the Moodle data erasure and export requests. The privacy metadata strings of both external locations describe the token. Backed by `outbound_privacy_test`, `datacurso_api_base_test::test_post_sends_pseudonymous_userid_and_keeps_site_fields`, `test_post_pseudonymises_caller_provided_numeric_userid` and `test_post_keeps_caller_provided_pseudonym`, `test_request_body_carries_pseudonymous_userid` in the three processor test classes, the pseudonym cases of `consumption_sync_test` and `external_request_completed_test`, and `upgrade_test`
- **Error logging no longer includes the remote body (AIP-PRIV-002)**
  When the AI service failed, the processors wrote up to 1000 characters of the upstream body to the developer debugging output, which may carry the prompt or upstream internals. They now log the HTTP status and the body size only, as on `MOODLE_405_STABLE`. Backed by `process_generate_text_test::test_error_debugging_omits_remote_body`, `test_generic_service_error_is_sanitized` and `test_non_json_error_body_is_not_surfaced`
- **Every external request is recorded in the Moodle log (AIP-SEC-005-R1)**
  The new event `\aiprovider_datacurso\event\external_request_completed` is logged once per request to a Datacurso service: requests, uploads and downloads of the AI services and course service clients, requests of the shop client, and the requests of the core AI actions, including the download of a generated image. It records the user, the context, the client, the service, the HTTP method, the endpoint path without its query string, the result (`success`, `failure`, or `refused` when nothing left the site, such as without a license key or with a service URL that is not `https`), the HTTP status and, when the request did not succeed, an error code. Its data is validated against an allowlist, so it never carries the license key, headers, payload, prompt, file names, response body, site URL, the user pseudonym or transport error text. The event is logged in the system context unless the plugin making the request passes its own context, and optionally the user the request is for, with the new `set_audit_context()` of the client; the core AI actions use the context of the action. A problem while logging is reported to developers and never breaks the request. New string `event_external_request_completed` in all the plugin's languages. Backed by `external_request_completed_test`
- **Requests to the Datacurso services only travel over verified HTTPS and never follow a redirect**
  The AI services and course service clients (`datacurso_api_base`, including file downloads), the shop client (`datacurso_api`) and the core AI actions now verify the certificate chain and the host name of the service, and refuse a redirect answer instead of following it, so the license key and the content of the users never reach another host or travel in clear. A redirect answer fails with `httperror` and its status. A service URL that is not `https` is refused before any connection with the new `insecuretransport` exception (in all the plugin's languages) and logged as `refused`; developers who run the services locally over plain HTTP can allow it with `$CFG->aiprovider_datacurso_allow_insecure_transport = true;` in `config.php`. The rules live in the new `\aiprovider_datacurso\local\transport_policy` class. Downloads now use the same transport as the other requests instead of `create_file_from_url()`, which followed redirects. Backed by `transport_hardening_test::test_ai_request_sends_hardened_curl_options`, `test_shop_request_sends_hardened_curl_options`, `test_ai_redirect_answer_is_not_followed`, `test_shop_redirect_answer_is_not_followed`, `test_http_base_url_is_refused_without_a_connection`, `test_http_base_url_is_allowed_with_the_developer_flag`, `test_require_secure_url_accepts_only_https_by_default`, `test_download_sends_hardened_curl_options`, `test_download_redirect_answer_is_not_followed`, `test_download_from_http_base_url_is_refused`, `test_core_ai_request_sends_hardened_guzzle_options`, `test_core_ai_redirect_answer_is_not_followed` and `test_core_ai_http_endpoint_is_refused`
- **Requests to the Datacurso services give up after a total timeout**
  Besides the 30 seconds allowed to connect, a request to the AI services or a core AI action now gives up after 300 seconds, a file download after 300 seconds and a shop request after 30 seconds, so a service that stops answering no longer holds a web server process until PHP's own limit. Backed by the `transport_hardening_test` option tests
- **The consumption report escapes the action and the service it shows**
  The action and service columns of the consumption history printed unknown values from the shop as HTML. They are now escaped, and the synchronisation strips from each record anything that is not part of a component name (service) or a route path (action) before storing it. Backed by `consumption_history_test::test_markup_in_action_and_service_is_escaped` and `consumption_sync_test::test_markup_in_service_and_action_is_stripped`
- **Deleting a user unlinks the consumption history already copied to the site**
  When a user is deleted, the records of that user in the local consumption history are now attributed to nobody (userid 0) and kept in the site totals, so the report no longer shows the name of the deleted person with the consumption, and the pseudonym of that user is dropped from the reverse map, so records synchronised later are not attributed to the account either. The observer is `\aiprovider_datacurso\local\outbound_privacy::user_deleted` (`db/events.php`). Backed by `outbound_privacy_test::test_deleted_user_consumption_rows_are_unlinked` and `test_deleted_user_token_no_longer_resolves`
- **The audit log records the refusals it was missing and no identifiers in paths**
  A shop request without a license key (of the tenant, or of the site) is now refused when the request is made, and logged as `refused` with its endpoint, instead of failing when the client is built. A file download without a license key is refused and logged instead of sending an empty key. Path segments that identify a record or a session (numbers, UUIDs, long hexadecimal strings and long tokens mixing letters and digits) are logged as `{id}`. The README now says that browser-side streams, such as the chat stream, do not pass through the server and are not logged. Backed by `transport_hardening_test::test_shop_without_license_key_is_refused_and_logged`, `test_download_without_license_key_is_refused`, `request_audit_test::test_normalise_endpoint` and `test_event_records_the_normalised_endpoint`; `datacurso_api_test::test_missing_license_key_raises_localized_exception` now expects the refusal on the request
- **Viewing the reports is flagged as a personal data risk**
  The capability `aiprovider/datacurso:viewreports` now declares `RISK_PERSONAL`, since the reports show the consumption of every user by name. It takes effect on the next upgrade of the plugin. The reports page title is now the language string `reportspagetitle`, in all the plugin's languages. Backed by `capabilities_test`

## [1.7.0-wp] - 2026-11-09

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Added
- **Each suite plugin is switched on and off from the provider, per tenant**
  The Datacurso plugins tab lists the suite plugins from a single list, `\aiprovider_datacurso\local\suite_plugins`, which `provider::get_services()` also reads without changing any service id, so rate limits and consumption keep working. The state of each plugin is kept in `plugin_enabled_<component>` per tenant, as the rate limits are: a tenant value is stored in `aiprovider_datacurso_tenant_config`, a tenant without one inherits the site default (`aiprovider_datacurso/plugin_enabled_<component>`), and a plugin with no saved state is enabled. Disabling a plugin in one tenant leaves every other tenant unchanged. Plugins read it with `\aiprovider_datacurso\local\plugin_settings::is_enabled('<component>', ?int $tenantid = null)`, where a null tenant is the tenant of the current user (`tenant_resolver`); on a site without tenancy only the site value is used. `set_enabled('<component>', bool $enabled, ?int $tenantid = null)` writes the site default without a tenant and the tenant value with one; every change is written to the config log (tenant changes as `plugin_enabled_<component> (tenant <id>)`).
- **Suite plugins stop their pages and web services while disabled**
  `plugin_settings::require_enabled('<component>', ?int $tenantid = null)` returns when the plugin is enabled for the tenant and otherwise throws a `moodle_exception`: `plugindisabled` for users without `moodle/site:config`, `plugindisabled_admin` with a link to the Datacurso plugins list for administrators. Suite plugins that use it require version 2026110901.
- **The plugins tab switches each plugin on and off in place, per tenant**
  The table shows Plugin, Description, Installed, Enabled, Settings and Link. The Enabled switch calls the new `aiprovider_datacurso_set_plugin_enabled` web service (`classes/external/set_plugin_enabled.php`, AJAX), which takes an optional `tenantid` and checks the same permission as the tenant configuration page (`moodle/site:config`, or the new `aiprovider/datacurso:manageconfig`). A tenant administrator changes only their own tenant; a site administrator chooses between the site default and their tenant with the Scope selector of the tab, and may name another tenant. Only installed suite plugins have a switch, and users who may only view the reports see the state without switches. New capability `aiprovider/datacurso:manageconfig`, granted to no archetype.
- **Each suite plugin has a settings page in the provider**
  `admin/plugin_settings.php?component=<component>[&tenantid=<id>]` has an "Enabled" field for the scope being edited. A suite plugin that ships `\<component>\aiprovider\settings_extension` implementing `\aiprovider_datacurso\local\plugin_settings_extension` adds its own fields; they are kept per site, so they are offered only on the site default, and the Settings column links to the page only there.
- **Jedomi is a provider service**
  `local_jedomi` is listed in the plugins tab and registered as a service of the provider with a single `default` action of 2 credits, `/jedomi/` resolves to it in the rate limiter, and the reports label the service as "Jedomi" and `/jedomi/v1/chat/completions` as "Generate Jedomi chat message".
- **Upgrade keeps the state of every plugin**
  The upgrade to 2026102900 copies the current "Enabled" value of each plugin that had one (`enableforumai`, `enableassignai`, `enabled` of Tutor AI, Ranking Activities AI and Jedomi, where for Jedomi only `0` disabled it) into the provider's site default, so no site changes state. Share Certificate AI is left out on Workplace: its `enableai` only switched the AI assistant of a tenant off and is kept by the plugin as `aiassistant_enabled`. It never writes tenant values: each suite plugin copies its own per-tenant values in its own upgrade with `set_enabled($component, $value, $tenantid)`. New strings in all the plugin's languages: `datacurso:manageconfig`, `generate_jedomi_chat`, `invalidsuiteplugin`, `plugindesc_jedomi`, `plugindisabled`, `plugindisabled_admin`, `pluginlink_title`, `pluginname_jedomi`, `pluginnotinstalled`, `pluginscope`, `pluginscope_othertenant`, `pluginscope_site`, `pluginscope_site_desc`, `pluginscope_tenant`, `pluginscope_tenant_desc`, `pluginsettings`, `pluginsettings_enabled`, `pluginsettings_enabled_desc`, `pluginsettings_saved` and `pluginsettings_title`. Backed by `suite_plugins_test`, `plugin_settings_test`, `plugin_settings_form_test`, `plugin_list_page_test`, `set_plugin_enabled_test`, `upgrade_test`, the Jedomi cases of `provider_test`, `ratelimiter_test` and `consumption_service_test`, and the Behat scenario `plugins_list.feature`.

## [1.6.4-wp] - 2026-10-26

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Changed
- **Every request also carries the build number of the plugin**
  Besides `X-Plugin-Name` and `X-Plugin-Version` (the release), the requests now send `X-Plugin-Build`, the number in `$plugin->version` of the calling plugin (for example `2026102602`). The services compare that whole number with the minimum they accept, so they do not have to read release names such as `1.6.3-wp`. `plugin_identity` builds the header from its `version` property.

## [1.6.3-wp] - 2026-10-26

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Added
- **Every request says which plugin makes it and its release**
  The Datacurso services need to know which plugin release is calling so that one that is too old can be told to update instead of failing in a confusing way. `datacurso_api_base` now sends `X-Plugin-Name` and `X-Plugin-Version` (the release in the plugin's `version.php`) with every request and file download, next to `License-Key`. A plugin that uses the client names itself with the new `$callercomponent` constructor argument (`local_coursegen` and `local_coursedynamicrules` do); a client that is not told sends no `X-Plugin-*` header, because the provider does not speak for the plugins that use it. The headers are built by the new `plugin_identity` class and `get_plugin_headers()` returns them.

### Changed
- **A plugin that is too old gets a clear message**
  When a service answers HTTP 426 the person now sees "update the plugin to version X" (`plugin_update_required`, naming the plugin, its release and the minimum) or "update the plugin to the latest version" (`plugin_version_required`, when no release was reported) instead of a generic HTTP error. The texts are in all the plugin's languages. What happened is read from the service's `error_code` (`PLUGIN_UPDATE_REQUIRED`), never from its text, by the new `upgrade_required_response` class.

## [1.6.2-wp] - 2026-10-19

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Changed
- **Course creator API endpoint for the European Union**
  Sites licensed in the European Union now reach the course generation service at `https://eu.course-ai-v2.datacurso.com/api/v1` instead of the standard endpoint, so their course creation requests are served by the EU deployment. Sites of other regions keep using `https://course-ai-v2.datacurso.com/api/v1`.

## [1.5.4-wp] - 2026-10-08

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Fixed
- **The consumption history is read per tenant**: the local mirror of the consumption history kept no tenant and no licence. Each administrator synced the history of the licence of their own tenant into the same table, and the history, the charts and their totals showed the consumption of every licence of the site together. A single watermark for the whole table also meant that the history of a licence with lower ids than another one was never synced. Each record now keeps the tenant of the user who consumed and the fingerprint of the licence it was synced with; every licence keeps its own watermark; and the history and the charts only show the consumption of the users of the tenant of the viewer paid with the licence that tenant uses now, so they add up to the balance of that licence. Consumption paid with an earlier licence of the tenant, or with the licence of another tenant, is not shown. Records without a user belong to the tenant that holds the licence.
- **The user filter of the charts only offers users of the tenant**: it searched every user of the site, so the administrator of a tenant could look up the names of the users of other tenants.

### Changed
- **Upgrade step `2026100800`** adds the tenant and licence columns to the consumption mirror and empties it: the rows already mirrored cannot be attributed to a tenant. The history is pulled again from the service the next time the history page is opened.
- **Privacy**: the tenant of the consumption record is declared to the privacy API.

## [1.5.3-wp] - 2026-10-07

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

Brings `MOODLE_405_STABLE` up to 1.5.3 (entries 1.5.0 to 1.5.3 below) into the Workplace branch.

### Changed
- **The region of the licence is resolved once per tenant**
  The source resolves the region once and keeps it in the site configuration, because a site has a single licence. A Workplace site has one licence per tenant, so a region kept for the whole site let the first tenant to reach the shop decide where every other tenant's requests went. The region is now kept per tenant, with the fingerprint of the licence that tenant uses (its own, or the site licence it falls back to), and the shop is asked with that same licence. A site without tenancy keeps it in the site configuration exactly as the source does. Saving the licence on the tenant configuration page drops the region kept for that tenant; saving the site licence drops it everywhere.
- **The provider's own actions use the tenant licence**
  Text generation, summaries and image generation sent the site licence in the `License-Key` header while the region was resolved with the tenant licence, so a tenant with its own licence spent the site's credits. They now send the licence of the user's tenant, falling back to the site licence.

### Fixed
- **Consumption table on sites upgrading from 1.4.3-wp**
  The source creates the consumption history table in an upgrade step numbered `2026090100`, lower than the `2026091601` that the Workplace branch had already reached, so a Workplace site upgrading from 1.4.3-wp skipped it and the history page failed reading a table that did not exist. A new step creates the table on those sites.
- **Configuration acceptance test**
  `tests/behat/configuration.feature` still drove the "Configuration" tab and the field names of the site-wide form that was replaced by the tenant configuration page. It now drives the tenant configuration page.

## [1.5.3] - 2026-10-05

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Fixed
- **A fresh install no longer prints a debugging message**
  The `service` field of the consumption table was declared as a required text column with an empty default, which XMLDB does not accept: every new install printed a debugging message, and `moodle-plugin-ci` stops the install of any plugin that depends on this one when it sees it. The empty default is gone. Sites that already have the table are unaffected, because the upgrade step created the field without a default.

## [1.5.2] - 2026-09-30

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Changed
- **The region of the licence is resolved once and kept**
  Which region serves a site was asked of the shop while building every API client, so each call to an AI service paid a round trip to `shop.datacurso.com` first, and a shop that did not answer took every service down with it although the services themselves were up. The region is a property of the licence, not of the request: it is now resolved once, kept with a fingerprint of the licence it belongs to, and asked for again only when that licence changes or after a week. On a site of the pilot the first resolution costs 1.4 seconds and every one after it costs a millisecond.
  When the region is already known and the shop cannot be reached, the known region is used and the service keeps working. When it is not known —a licence that has never reached the shop— the call still fails rather than guess: choosing a region wrongly would send the data of a site to a deployment it may not be allowed to reach.
  Saving the licence key drops the region resolved for the previous one, so a change of licence is seen at once instead of waiting for the answer to go stale. The week is there for the other case: a site whose region is moved between deployments without its key changing.
- **The privacy declaration names the whole chain**
  The declaration of the AI services said the request data reaches Datacurso and stopped there, although those services do not generate the answers themselves: they hand the request on to a large language model of a third party, today Google Gemini or OpenAI depending on the model, which may sit outside the European Union. The declaration now says so, and says what that provider does not receive: the identifier of the user, the identifier of the site and the timezone are stripped before the request leaves. It also stops claiming that every erasure request goes through support, which is no longer true of the AI tutor: the platform now asks the service to delete the conversations of a person or of a course on its own.

## [1.5.1-wp] - 2026-09-07

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Security
- **Upstream error responses are no longer shown to end users**
  When the AI service failed (HTTP error or transport failure), the processors returned the raw upstream body or the transport message as `errormessage`, which Moodle core displays in the editor and persists in `ai_action_register`. They now return the localized `httperror` / `serviceunavailable` messages; the raw detail is only written to developer debugging output.
- **Hardened image download fallback**
  When the AI service returns an image URL instead of inline base64, the plugin now only fetches it over `https`, from the same host as the AI service endpoint, with an allowed image extension (`png`, `jpg`, `jpeg`, `webp`), without following redirects, within 30 seconds and up to 10 MiB (declared length and streamed length). The downloaded bytes, like inline base64 images, must sniff as PNG, JPEG or WEBP before being stored, and the stored name is always `datacurso_image_<timestamp>.<ext>`. Contract note: images hosted on a third-party CDN are rejected by design; the service must return `b64_json` (already the preferred format). The public `download_file()` method of the image processor was removed and the request body (including the prompt) is no longer written to debugging output.
- **Shop client, API client and user lookup no longer leak internals**
  The shop API client raises localized exceptions (`invalidlicensekey`, `curlerror`, `httperror`, `jsondecodeerror`) carrying only the cURL error number or the HTTP status, never the request URL or the response body; the base API client stops writing response bodies to debugging output; and the `get_users` web service returns a localized message instead of the database error text.
- **AI service endpoint resolved once per request**
  The processors resolve the AI service endpoint (which performs a license check against the shop) a single time per request instead of two or three times, and a failure while pinning the image host now degrades to the localized invalid-image error instead of raising an exception after a successful AI response.
- **Base API client no longer exposes cURL error text**
  `datacurso_api_base` reports transport failures with the cURL error number only; the raw libcurl message (which may contain hostnames) is confined to developer debugging output.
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
  Strings for the single generic external location (`privacy:metadata:aiprovider_datacurso:*`) and for the rate-limit table removed in `2026062601` (`privacy:metadata:aiprovider_datacurso_rlimit*`) were removed in every language; `privacy:metadata:aiprovider_datacurso` is kept as the export root label.
- **Testable transport in the HTTP clients**
  `datacurso_api` and `datacurso_api_base` build their cURL wrapper through a `create_curl()` substitution point, and `user_service::get_users()` accepts an optional database instance, so error handling is covered by automated tests without network access.
- **Changelog correction for 1.4.3**
  The 1.4.3 "Service user cleanup on upgrade" entry described the opposite of what the code does; see the corrected entry below.

## [1.5.0] - 2026-09-03

**Compatibility note:** This version is compatible only with **Moodle 4.5**.

### Added
- **Consumption history built on Moodle Report Builder**
  The credit consumption history is now a native Moodle report backed by a local mirror table, with filters by user, service, action and date range, column sorting, pagination and downloads in standard formats (CSV, Excel, ODS). The mirror is refreshed when the page is opened, pulling only the records created after the last known consumption, so no scheduled task is required.
- **License key in the plugin configuration tab**
  The configuration tab now exposes the license key and shares the same setting as the native AI provider page, so saving it in either place updates the other.
- **Year filter and aggregated data in the general report**
  A year selector, defaulting to the current year, scopes the credit cards and every chart. The chart data is now produced by a dedicated aggregation endpoint.
- **Privacy coverage for the local consumption store**
  The per-user consumption mirror is declared in the plugin privacy metadata and is exported and deleted together with the rest of the user's personal data.
- **Automated test suite**
  PHPUnit coverage for the rate limiter, the service catalogue, the configuration form, the consumption service and its synchronisation, the AI processors and the privacy provider, plus Behat feature definitions for the four report tabs and the access control.

### Changed
- **Charts read from the local mirror with server-side aggregation**
  The general report no longer fetches the full history from the external service on every load; it reads pre-aggregated buckets from the local mirror, reducing the transferred payload substantially.
- **Default tab and tab order**
  Consumption history is now the landing tab and Configuration was moved to the last position.
- **Downloads export the whole filtered set**
  Exporting the consumption history returns every record of the filtered set instead of only the rows visible on the current page.
- **Removal of the legacy consumption history service**
  The previous custom history service, its output classes and the `get_all_consumption` endpoint were removed, superseded by the report and the aggregation endpoint.
- **Substitutable client in the consumption synchronisation**
  The synchronisation now builds its API client through a substitution point, so its payload mapping, incremental watermark and date handling are covered by automated tests without network access.
- **GitHub Actions workflow runs on manual dispatch only**
  The workflow is no longer triggered automatically on push and pull request.

### Fixed
- **System instruction never reached the model**
  The instruction configured by the administrator was stored under `action_{action}_instruction` but read under a different setting name that nothing ever wrote, so the configured text had no effect on generation or summarisation. The processor now derives the setting name from the action, matching what the settings page writes.
- **Configuration tab did not persist any change**
  Saving reloaded the page on the default tab and discarded every change, because the page URL dropped the tab parameter and the save branch never ran. The tab is now part of the page URL, so the form posts back to its own tab and the redirect returns to it.
- **Privacy export returned a single consumption record**
  Every row was written to the same export subcontext and overwrote the previous one, so only the last record survived. All records are now exported together, with readable dates.
- **Invalid validation message in the limits form**
  The limit, window and cost validations referenced a language string that does not exist in Moodle, emitting debugging notices on every rejected field. They now use a plugin string.
- **Connection failures were not handled**
  Only request exceptions were caught, so a dropped connection to the AI service escaped the graceful degradation path. Transfer-level failures are now caught and reported with their code and message.

## [1.4.3-wp] - 2026-08-14

**Compatibility note:** This version is compatible only with **Moodle Workplace 4.5**.

### Changed
- **Course creator API endpoint**
  The course generation service now points to `https://course-ai-v2.datacurso.com/api/v1` for both the standard and EU regions.
- **Default per-window rate limit**
  The rate limit configuration form now prefills the credit limit per service from `provider::get_default_window_limit()` instead of a flat `10` for every service, so each service starts with a sensible default based on its most expensive action.
- **Site URL in outgoing payloads**
  Requests to the Datacurso API now include `site_url` so the service can identify the originating site.

### Fixed
- **Missing database schema on a fresh install**
  The plugin shipped no `db/install.xml`, so `aiprovider_datacurso_tenant_config`
  was only ever created by an upgrade step. Sites that installed the plugin from
  scratch got no table at all, and the tenant settings page died with
  `La tabla "aiprovider_datacurso_tenant_config" no existe` the moment it read the
  licence key. The install file now defines the table, and an upgrade step creates
  it on sites that were installed while it was missing.
- **Leftover webservice setup tab in the report page**
  The report page still offered a "webservice setup" tab guarded by
  `aiprovider/datacurso:configurews`, a capability removed in 1.3.0 together with
  the page it linked to. The tab therefore never rendered, but the check made
  Moodle log `Capability "aiprovider/datacurso:configurews" was not found!` on
  every visit with debugging on. The dead block is gone.
- **Tenant resolution on sites without Workplace tenancy**
  Every entry point resolved the current tenant by calling `\tool_tenant\tenancy`
  directly, so any site that does not provide that plugin — a plain Moodle install,
  or the environment where the test suite runs — fatally failed the moment an API
  client was built. Tenant resolution now goes through
  `local\tenant_resolver`, which falls back to a single implicit tenant (`0`) when
  tenancy is unavailable, and tenant configuration then falls back to the site-wide
  values.
- **Service user cleanup on upgrade**
  The `2026071601` upgrade step removes the artifacts of the deprecated Datacurso webservice setup: the `datacursows` external service (which cascades to its tokens), the `datacursows` role and the `registration_*` configuration keys.

  > **Correction (1.5.1):** this entry originally stated that the upgrade step also deletes the `datacursows` service account. That is not what the code does. The account is deliberately left for the site administrator to delete from the users management page, because `delete_user()` cannot run inside an upgrade step (see the 2026-08-03 entry below, "The upgrade step no longer removes the service user account").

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

## [1.4.2-dev] - 2026-08-03

Interim build `2026080300`, labelled 1.4.2 at the time and superseded by the tagged 1.4.2 of 2026-08-10 above.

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

## [1.1.6-wp] - 2026-05-05

**Compatibility note:** This version is compatible **only with Moodle Workplace 4.5**

### 🔄 Changed

- Forward-ported Workplace branch updates and aligned plugin behavior with the Moodle 4.5 baseline
- Added and refined tenant-focused configuration flow, including tenant settings form support
- Restored Workplace navigation integration for plugin admin/report sections
- Updated language string sets across maintained locales for Workplace-specific admin/report labels
- **Optimized ratelimit settings class lookup in admin settings**
  Replaced dynamic class discovery per service with an explicit service-to-class map in the provider, reducing unnecessary autoload checks when loading plugin settings.

### ❌ Removed

- Removed legacy user token limits UI/build references that are no longer part of the Workplace flow

### ✅ Added

- **Tests for ratelimit settings mapping**
  Added PHPUnit coverage for known and unknown service ids to ensure class resolution remains predictable and maintainable.

### 🐞 Fixed

- Fixed report tabs flow to avoid redirect-after-output errors in admin pages
- Fixed language key ordering issues required by coding standards checks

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
