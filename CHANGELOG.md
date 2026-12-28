# Changelog

All notable changes to Marko are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project follows [Semantic Versioning](https://semver.org/). While Marko is in `0.x`, the API may change between minor versions.

Entries from `0.4.0` onward are generated automatically by `bin/release.sh` from merged PR titles and labels (see `.github/release.yml`). Earlier entries were backfilled from GitHub Releases. The full list of changes for any version is also available at https://github.com/marko-php/marko/releases.

<!-- new-entries-below — do not remove this marker; bin/release.sh inserts new versions directly below it -->

## [0.19.0] - 2026-12-28

### Breaking Changes
* feat: order plugins with lists in module.php and turn them on or off by @markshust in https://github.com/marko-php/marko/pull/1236
* feat: run every plugin of an object, on its class and all its interfaces by @markshust in https://github.com/marko-php/marko/pull/1240
* feat: state env ranges with a range object by @markshust in https://github.com/marko-php/marko/pull/1246
* feat: record every deprecation once in storage/deprecations.log by @markshust in https://github.com/marko-php/marko/pull/1249
### New Features
* feat: repair the slack release announcement and reply in its thread by @markshust in https://github.com/marko-php/marko/pull/1233
* feat: upgrade a site from one sentence, with upgrade notes per release by @markshust in https://github.com/marko-php/marko/pull/1237
* feat: pass arguments by position, enforced by a rector rule by @markshust in https://github.com/marko-php/marko/pull/1245
* feat: check the public and protected api for breaking changes by @markshust in https://github.com/marko-php/marko/pull/1253
* feat: parse each PHP file once per development boot by @markshust in https://github.com/marko-php/marko/pull/1259
* feat: walk each directory and read each file once per boot by @markshust in https://github.com/marko-php/marko/pull/1260
* feat: skip unchanged vendor files in development discovery by @markshust in https://github.com/marko-php/marko/pull/1261
* feat: keep development store paths relative to the project root by @markshust in https://github.com/marko-php/marko/pull/1262
* feat: refuse a minor release without its upgrade page by @markshust in https://github.com/marko-php/marko/pull/1264
### Bug Fixes
* fix: find the announcement bot's own slack posts by bot_id by @markshust in https://github.com/marko-php/marko/pull/1234
* fix: send slack read methods form-encoded in the release announcement by @markshust in https://github.com/marko-php/marko/pull/1235
* fix: forget built services on reset in four registries by @markshust in https://github.com/marko-php/marko/pull/1241
* fix: sign s3 temporary urls for the exact requested lifetime by @markshust in https://github.com/marko-php/marko/pull/1243
* fix: handle more file names in the pre-commit hook and name the config file for any detailed exception by @markshust in https://github.com/marko-php/marko/pull/1247
* fix: read the deprecation log once per process by @markshust in https://github.com/marko-php/marko/pull/1251
* fix: no notice when a process exits while its /proc entry is read by @markshust in https://github.com/marko-php/marko/pull/1263
### Documentation
* docs: read the upgrade skill from develop in the upgrade prompt by @markshust in https://github.com/marko-php/marko/pull/1239
* docs: add the upgrade page for 0.19 by @markshust in https://github.com/marko-php/marko/pull/1242
* docs: make one way to do something a core principle by @markshust in https://github.com/marko-php/marko/pull/1244
* docs: add a production guide and a security policy by @markshust in https://github.com/marko-php/marko/pull/1248
* docs: add the versioning and compatibility page by @markshust in https://github.com/marko-php/marko/pull/1250
* docs: state the security support window from 1.0 and the reply time by @markshust in https://github.com/marko-php/marko/pull/1252
* docs: new positioning: simple, extensible, maintained by @markshust in https://github.com/marko-php/marko/pull/1254
### Maintenance
* chore(deps): Bump astro from 7.5.2 to 7.5.3 in /docs by @dependabot[bot] in https://github.com/marko-php/marko/pull/1255
* chore(deps): Bump @astrojs/starlight from 0.43.3 to 0.43.4 in /docs by @dependabot[bot] in https://github.com/marko-php/marko/pull/1256


## [0.18.0] - 2026-12-19

### Breaking Changes
* fix(database-pgsql): report aborted transactions when creating a savepoint by @VitaliyBoyko in https://github.com/marko-php/marko/pull/1124
* fix(database): reject duplicate table names across entities by @VitaliyBoyko in https://github.com/marko-php/marko/pull/1127
* refactor: remove the errors for the old camelcase vite and inertia config keys by @markshust in https://github.com/marko-php/marko/pull/1132
* fix: throw at the next statement after the database ended the transaction by @markshust in https://github.com/marko-php/marko/pull/1133
* feat: give controller actions the typed current user by @markshust in https://github.com/marko-php/marko/pull/1135
* fix: reject a malformed routing.url by @markshust in https://github.com/marko-php/marko/pull/1141
* feat: add fallback bindings and reject preferences on interfaces by @markshust in https://github.com/marko-php/marko/pull/1143
* feat: convert dates and backed enums in query builder values by @markshust in https://github.com/marko-php/marko/pull/1144
* feat: give parallel test workers their own database and undo test changes automatically by @markshust in https://github.com/marko-php/marko/pull/1155
* feat: add guarded saves and expression updates by @markshust in https://github.com/marko-php/marko/pull/1156
* feat!: support comments after a value in .env files by @markshust in https://github.com/marko-php/marko/pull/1158
* feat: keep jobs and cached values valid across a key rotation by @markshust in https://github.com/marko-php/marko/pull/1168
* feat: delete expired log files automatically by @markshust in https://github.com/marko-php/marko/pull/1169
* feat: vite template functions, multi-entry tags and asset urls by @markshust in https://github.com/marko-php/marko/pull/1170
* feat: temporary urls, ranged reads and direct uploads for disks by @markshust in https://github.com/marko-php/marko/pull/1171
* feat: keep a session destroyed when another request is still using it by @markshust in https://github.com/marko-php/marko/pull/1172
* feat: log unexpected exceptions by default, exactly once by @markshust in https://github.com/marko-php/marko/pull/1174
* feat: typed config objects checked at boot by @markshust in https://github.com/marko-php/marko/pull/1178
* fix: count passed assertions of the fakes with phpunit by @markshust in https://github.com/marko-php/marko/pull/1182
* fix: show flash messages in the admin layout by @markshust in https://github.com/marko-php/marko/pull/1183
* fix: refuse a plugin hook on a method that does not exist by @markshust in https://github.com/marko-php/marko/pull/1188
* refactor: remove the unused notification.channels setting by @markshust in https://github.com/marko-php/marko/pull/1189
* refactor: read plain config settings from properties by @markshust in https://github.com/marko-php/marko/pull/1191
* refactor: remove the unused pubsub.driver setting by @markshust in https://github.com/marko-php/marko/pull/1195
* feat!: write dates in json as rfc 3339 strings by @markshust in https://github.com/marko-php/marko/pull/1202
* fix: write the items of collections and paginators in json by @markshust in https://github.com/marko-php/marko/pull/1207
* fix: throw for a missing class in an attribute argument by @markshust in https://github.com/marko-php/marko/pull/1208
* fix: write a nested api resource in its own form in json by @markshust in https://github.com/marko-php/marko/pull/1209
* refactor: remove the driver settings that switch nothing by @markshust in https://github.com/marko-php/marko/pull/1214
* feat!: throw for a value that cannot be written as json by @markshust in https://github.com/marko-php/marko/pull/1216
* feat: keep a property out of json with #[Hidden] by @markshust in https://github.com/marko-php/marko/pull/1220
* feat!: make a missing marko class in code an error by @markshust in https://github.com/marko-php/marko/pull/1221
* feat!: report three missing classes that were silent by @markshust in https://github.com/marko-php/marko/pull/1226
### New Features
* feat: bind backed enums to controller parameters by @markshust in https://github.com/marko-php/marko/pull/1128
* feat: exception, method and path filters on #[HttpExceptionResponder] by @markshust in https://github.com/marko-php/marko/pull/1130
* feat: report and render unexpected exceptions with their request by @markshust in https://github.com/marko-php/marko/pull/1134
* feat: allow any character in cache keys by @markshust in https://github.com/marko-php/marko/pull/1136
* feat: set the language server's memory limit with MARKO_LSP_MEMORY_LIMIT by @markshust in https://github.com/marko-php/marko/pull/1138
* feat: redirect back with a message on an expired csrf token by @markshust in https://github.com/marko-php/marko/pull/1139
* feat: add UriReader::origin() by @markshust in https://github.com/marko-php/marko/pull/1140
* feat: add an injectable uuid generator by @markshust in https://github.com/marko-php/marko/pull/1142
* feat: let a package bind its own unhandled exception handler by @markshust in https://github.com/marko-php/marko/pull/1145
* feat: add commands that generate the encryption and url signing keys by @markshust in https://github.com/marko-php/marko/pull/1148
* feat: redirect to a named route and answer with a message by @markshust in https://github.com/marko-php/marko/pull/1151
* feat: add marko/process, an injectable process runner by @markshust in https://github.com/marko-php/marko/pull/1152
* feat: keep the output of detached dev processes by @markshust in https://github.com/marko-php/marko/pull/1154
* feat: stream the raw request body by @markshust in https://github.com/marko-php/marko/pull/1157
* feat: add csrf, console and early autoloading helpers for tests by @markshust in https://github.com/marko-php/marko/pull/1161
* feat: bind entities from route parameters by @markshust in https://github.com/marko-php/marko/pull/1163
* feat: let an administrator act as another user by @markshust in https://github.com/marko-php/marko/pull/1165
* feat: add test fakes for the cache, locks and the rate limiter by @markshust in https://github.com/marko-php/marko/pull/1167
* feat: give FakeFilesystem temporary urls, ranged reads and direct uploads by @markshust in https://github.com/marko-php/marko/pull/1179
* feat: complete middleware classes and route paths in marko/lsp by @markshust in https://github.com/marko-php/marko/pull/1219
* feat: give only the answer for a mistyped plugin hook by @markshust in https://github.com/marko-php/marko/pull/1228
* feat: match a leftover before or after prefix in plugin hook suggestions by @markshust in https://github.com/marko-php/marko/pull/1230
### Bug Fixes
* fix: post each release to slack as one short message by @markshust in https://github.com/marko-php/marko/pull/1129
* fix: use the default of an enum parameter in the container by @markshust in https://github.com/marko-php/marko/pull/1137
* fix: require dependency releases without known advisories by @markshust in https://github.com/marko-php/marko/pull/1160
* fix: reject an override that drops a parameter attribute by @markshust in https://github.com/marko-php/marko/pull/1166
* fix: name a package that exists when discovery skips a class by @markshust in https://github.com/marko-php/marko/pull/1173
* fix: read a session file removed during the lock wait as missing by @markshust in https://github.com/marko-php/marko/pull/1175
* fix: do not log a skipped class when its module suggests the missing package by @markshust in https://github.com/marko-php/marko/pull/1176
* fix: show the expired-token message on the admin login page by @markshust in https://github.com/marko-php/marko/pull/1177
* fix: keep placeholder text in log messages and report failed log:clear deletions by @markshust in https://github.com/marko-php/marko/pull/1180
* fix: answer a malformed pagination cursor with a 400 by @markshust in https://github.com/marko-php/marko/pull/1185
* fix: record the real exit code of a dev process that ends at once by @markshust in https://github.com/marko-php/marko/pull/1199
* fix: declare every package the shipped code uses by @markshust in https://github.com/marko-php/marko/pull/1203
* fix: show the boot error page as plain text without html entities by @markshust in https://github.com/marko-php/marko/pull/1224
* fix: use the autoloader of the project in vendor/bin/marko by @markshust in https://github.com/marko-php/marko/pull/1225
### Documentation
* docs: tidy the json endpoint example in the first application guide by @markshust in https://github.com/marko-php/marko/pull/1121
* docs: add 0.14 to 0.16 steps and the notification_claims note to the upgrade guide by @markshust in https://github.com/marko-php/marko/pull/1131
* docs: say that integration is a required check by @markshust in https://github.com/marko-php/marko/pull/1150
* docs: teach the current way first in guides, tutorials and devai guidelines by @markshust in https://github.com/marko-php/marko/pull/1181
* docs: hide unpublished posts on the blog tutorial's public page by @markshust in https://github.com/marko-php/marko/pull/1184
* docs: add the 0.17 to 0.18 upgrade guide by @markshust in https://github.com/marko-php/marko/pull/1186
* docs: correct what a readStream() hook sees for range requests by @markshust in https://github.com/marko-php/marko/pull/1187
* docs: show how to write a narrow repository contract by @markshust in https://github.com/marko-php/marko/pull/1190
* docs: say when the url signing key is needed by @markshust in https://github.com/marko-php/marko/pull/1192
* docs: give the database packages complete types by @markshust in https://github.com/marko-php/marko/pull/1197
* docs: give 29 more packages complete types by @markshust in https://github.com/marko-php/marko/pull/1198
* docs: give the tooling and view packages complete types by @markshust in https://github.com/marko-php/marko/pull/1201
* docs: say how many files a PHPStan ignore may name by @markshust in https://github.com/marko-php/marko/pull/1212
* docs: rewrite the readme around modularity by @markshust in https://github.com/marko-php/marko/pull/1229
### Refactoring
* refactor: remove expressions that have no effect by @markshust in https://github.com/marko-php/marko/pull/1200
* refactor: cover 11 more packages with static analysis by @markshust in https://github.com/marko-php/marko/pull/1205
### Testing
* test: see a lock wait reliably in the database concurrency tests by @markshust in https://github.com/marko-php/marko/pull/1146
* test: make elapsed-time checks independent of machine load by @markshust in https://github.com/marko-php/marko/pull/1147
* test: follow the contender's own session in the database concurrency tests by @markshust in https://github.com/marko-php/marko/pull/1149
* test: give the process tests room on a busy machine by @markshust in https://github.com/marko-php/marko/pull/1153
* test: fix a deprecation and tight start probes in two tests by @markshust in https://github.com/marko-php/marko/pull/1164
* test: measure growth from the fastest runs by @markshust in https://github.com/marko-php/marko/pull/1206
* test: remove a symlink loop from the roadrunner fixture by @markshust in https://github.com/marko-php/marko/pull/1213
* test: check the growth measurement with a fake clock by @markshust in https://github.com/marko-php/marko/pull/1222
### CI
* ci: keep the rabbitmq health check from creating the erlang cookie by @markshust in https://github.com/marko-php/marko/pull/1159
* ci: run static analysis on 38 more packages by @markshust in https://github.com/marko-php/marko/pull/1196
* ci: run static analysis on every package by @markshust in https://github.com/marko-php/marko/pull/1210
* ci: download splitsh-lite once for all split jobs by @markshust in https://github.com/marko-php/marko/pull/1231
### Maintenance
* chore(deps): bump astro from 7.5.0 to 7.5.1 in /docs by @dependabot[bot] in https://github.com/marko-php/marko/pull/1217
* chore(deps): bump @fontsource/inter from 5.3.1 to 5.3.2 in /docs by @dependabot[bot] in https://github.com/marko-php/marko/pull/1218
* chore(deps): Bump astro from 7.5.1 to 7.5.2 in /docs by @dependabot[bot] in https://github.com/marko-php/marko/pull/1232

## New Contributors
* @VitaliyBoyko made their first contribution in https://github.com/marko-php/marko/pull/1124


## [0.17.0] - 2026-12-13

### Breaking Changes
* feat!: require guzzle 8 in marko/http-guzzle by @markshust in https://github.com/marko-php/marko/pull/796
* feat!: require php 8.6 by @markshust in https://github.com/marko-php/marko/pull/821
* feat!: use the SortDirection enum instead of sort direction strings by @markshust in https://github.com/marko-php/marko/pull/824
* feat!: use the php 8.6 stream errors api instead of suppressed stream calls by @markshust in https://github.com/marko-php/marko/pull/826
* feat!: parse and build urls with the uri extension instead of parse_url() by @markshust in https://github.com/marko-php/marko/pull/828
* feat!: use Time\Duration for cache ttls and lock lifetimes by @markshust in https://github.com/marko-php/marko/pull/829
* feat!: use Time\Duration for smtp, ssr and presigned url timeouts by @markshust in https://github.com/marko-php/marko/pull/830
* feat!: use Time\Duration for rate limits, cookie max age and retry-after by @markshust in https://github.com/marko-php/marko/pull/831
* feat!: use Time\Duration for session and authentication lifetimes by @markshust in https://github.com/marko-php/marko/pull/832
* feat!: use Time\Duration for queue delays, timeouts and backoff by @markshust in https://github.com/marko-php/marko/pull/833
* feat!: use Time\Duration in scheduler, webhooks, page cache and broadcasting by @markshust in https://github.com/marko-php/marko/pull/835
* fix: report module setup mistakes instead of ignoring them by @markshust in https://github.com/marko-php/marko/pull/967
* fix: search templates by source so an app template wins by @markshust in https://github.com/marko-php/marko/pull/969
* fix: apply a preference when its class is injected through an interface by @markshust in https://github.com/marko-php/marko/pull/970
* fix: give array initial values no database default by @markshust in https://github.com/marko-php/marko/pull/972
* fix: notification channels survive boot and the queue is optional by @markshust in https://github.com/marko-php/marko/pull/973
* fix: honour wildcard permissions in admin user hasPermission() by @markshust in https://github.com/marko-php/marko/pull/975
* fix: inject the application's container for every container type hint by @markshust in https://github.com/marko-php/marko/pull/977
* fix: apply preferences for SmtpMailer and SmtpTransport by @markshust in https://github.com/marko-php/marko/pull/981
* fix: run registered and configured health checks by @markshust in https://github.com/marko-php/marko/pull/982
* fix: honour joins in aggregates and reject what they cannot honour by @markshust in https://github.com/marko-php/marko/pull/984
* fix: return an instance of the requested type when an interface has a plugin by @markshust in https://github.com/marko-php/marko/pull/985
* fix: infer datetime and enum column types and reject a contradicting nullable by @markshust in https://github.com/marko-php/marko/pull/987
* fix: render Message::view() templates before a mailer sends them by @markshust in https://github.com/marko-php/marko/pull/988
* feat: let any module add an admin dashboard widget by @markshust in https://github.com/marko-php/marko/pull/994
* fix: let the highest-priority module win whatever the load order by @markshust in https://github.com/marko-php/marko/pull/997
* fix: use one mail exception hierarchy and apply mail.from as the default sender by @markshust in https://github.com/marko-php/marko/pull/999
* fix: use preferences for the read/write connection and its replica selectors by @markshust in https://github.com/marko-php/marko/pull/1000
* fix: exit with status 255 after an uncaught exception on the command line by @markshust in https://github.com/marko-php/marko/pull/1001
* fix: let plugins wrap interfaces with by-reference, static and property members by @markshust in https://github.com/marko-php/marko/pull/1002
* fix: move the whole admin area with admin.route_prefix by @markshust in https://github.com/marko-php/marko/pull/1003
* fix: sort by a json path and allow mixing -> with ->> in one path by @markshust in https://github.com/marko-php/marko/pull/1004
* fix: make repository save() write every change to the right row or throw by @markshust in https://github.com/marko-php/marko/pull/1005
* fix: apply preferences to the guards, login throttle, password hasher and authorization middleware by @markshust in https://github.com/marko-php/marko/pull/1006
* fix: apply a Preference on RedisConnection by @markshust in https://github.com/marko-php/marko/pull/1008
* fix: apply a Preference on a driver's connection or query builder everywhere by @markshust in https://github.com/marko-php/marko/pull/1010
* fix: throw RedisConnectionException when Redis cannot be reached by @markshust in https://github.com/marko-php/marko/pull/1011
* fix: wire the file translation loader, read module lang folders and share the locale by @markshust in https://github.com/marko-php/marko/pull/1012
* fix: bind the media services and ship their repositories by @markshust in https://github.com/marko-php/marko/pull/1014
* fix: apply preferences to the log formatters, logger and stream handler by @markshust in https://github.com/marko-php/marko/pull/1015
* fix: answer an oversized form post with 413 instead of 419 by @markshust in https://github.com/marko-php/marko/pull/1017
* fix: run short rabbitmq delays on time and queue commands on a fresh broker by @markshust in https://github.com/marko-php/marko/pull/1018
* fix: decide whether a request wants json with one rule by @markshust in https://github.com/marko-php/marko/pull/1020
* fix: send queued webhooks and store their attempts without an app binding by @markshust in https://github.com/marko-php/marko/pull/1022
* fix: remove the unread authentication.password.driver setting by @markshust in https://github.com/marko-php/marko/pull/1023
* fix: give guards one clear answer outside a request by @markshust in https://github.com/marko-php/marko/pull/1024
* fix: renew the session cookie of an active user by @markshust in https://github.com/marko-php/marko/pull/1026
* fix: keep idle pub/sub sse streams alive and end them on time by @markshust in https://github.com/marko-php/marko/pull/1027
* feat: one trusted-proxies setting for the whole framework by @markshust in https://github.com/marko-php/marko/pull/1028
* feat!: resolve job handle() and failed() parameters from the container by @markshust in https://github.com/marko-php/marko/pull/1029
* feat: return visitors to the page they asked for after login by @markshust in https://github.com/marko-php/marko/pull/1030
* fix: inject a search driver through a factory by @markshust in https://github.com/marko-php/marko/pull/1031
* fix: use whole regex and date rule parameters and reject invalid rules by @markshust in https://github.com/marko-php/marko/pull/1032
* fix: read the vite manifest when no environment is set by @markshust in https://github.com/marko-php/marko/pull/1033
* fix: make inertia server-side rendering work with the default url by @markshust in https://github.com/marko-php/marko/pull/1034
* fix: give a replaced connection or GD processor the app's config by @markshust in https://github.com/marko-php/marko/pull/1035
* fix: share one array cache between all services by @markshust in https://github.com/marko-php/marko/pull/1036
* feat: paginate, filter and index database notifications by @markshust in https://github.com/marko-php/marko/pull/1037
* fix: apply preferences on LocalFilesystem and S3Filesystem by @markshust in https://github.com/marko-php/marko/pull/1038
* fix: name the server when a pub/sub driver cannot connect by @markshust in https://github.com/marko-php/marko/pull/1039
* feat: rename vite and inertia config keys to snake_case by @markshust in https://github.com/marko-php/marko/pull/1042
* fix: report the real file visibility in info() on s3 by @markshust in https://github.com/marko-php/marko/pull/1044
* fix: build the hashers through the container by @markshust in https://github.com/marko-php/marko/pull/1045
* fix: keep the proportions in imagick thumbnails by @markshust in https://github.com/marko-php/marko/pull/1046
* fix: mark auth:clear-reset-tokens as destructive by @markshust in https://github.com/marko-php/marko/pull/1049
* fix: retry a failed notification channel alone by @markshust in https://github.com/marko-php/marko/pull/1052
* feat: add custom validation messages and failed rule names by @markshust in https://github.com/marko-php/marko/pull/1053
* fix: detect the pub/sub listener in marko up by @markshust in https://github.com/marko-php/marko/pull/1054
* fix: match the right days and reject invalid values in cron expressions by @markshust in https://github.com/marko-php/marko/pull/1056
* fix: remove the unused queue.connection config key by @markshust in https://github.com/marko-php/marko/pull/1061
* fix: discover seeders in src/Seed and data migrations in src/Data by @markshust in https://github.com/marko-php/marko/pull/1063
* fix: write junie files to .junie instead of junie by @markshust in https://github.com/marko-php/marko/pull/1065
* fix: fail devai:install when there is nothing to install by @markshust in https://github.com/marko-php/marko/pull/1069
* feat: stop encrypting csrf tokens by @markshust in https://github.com/marko-php/marko/pull/1074
* fix: reject null and empty criteria in findBy(), findOneBy() and existsBy() by @markshust in https://github.com/marko-php/marko/pull/1075
* fix: let the roadrunner worker ask AppEnvironment about error details by @markshust in https://github.com/marko-php/marko/pull/1077
* fix: honour subclasses of the routing attributes by @markshust in https://github.com/marko-php/marko/pull/1080
* fix: rotate log files at the size set by LOG_MAX_FILE_SIZE by @markshust in https://github.com/marko-php/marko/pull/1081
* fix: run a plugin on ComponentCollectorInterface once per page by @markshust in https://github.com/marko-php/marko/pull/1082
* fix: name the controller when its result cannot be sent by @markshust in https://github.com/marko-php/marko/pull/1084
* fix: let twig read a missing old field by @markshust in https://github.com/marko-php/marko/pull/1085
* fix: treat a column name in repository criteria like its property by @markshust in https://github.com/marko-php/marko/pull/1088
* fix: throw on a route placeholder in a cacheable tag by @markshust in https://github.com/marko-php/marko/pull/1089
* fix: refuse the same config values in the fake as in the real repository by @markshust in https://github.com/marko-php/marko/pull/1090
* fix: group raw where conditions and combine having calls by @markshust in https://github.com/marko-php/marko/pull/1092
* fix: resolve the gate's guard at every check by @markshust in https://github.com/marko-php/marko/pull/1093
* feat: store remember-me tokens in authentication-database by @markshust in https://github.com/marko-php/marko/pull/1101
* fix: let a plugin wrap every interface of a class or say why it cannot by @markshust in https://github.com/marko-php/marko/pull/1107
* fix: report a composer.json list, greet smtp without a host name and drop a dead routing method by @markshust in https://github.com/marko-php/marko/pull/1108
* fix: make save() throw for a changed primary key and a missing row by @markshust in https://github.com/marko-php/marko/pull/1109
* fix: document the migrations table on the search_path and remove DataMigrator::rollback() by @markshust in https://github.com/marko-php/marko/pull/1110
* fix: make delete() throw for a changed primary key by @markshust in https://github.com/marko-php/marko/pull/1112
* fix: let the container's has() follow preferences like get() by @markshust in https://github.com/marko-php/marko/pull/1113
* fix: run the plugins of an object a closure returns and refuse reserved names by @markshust in https://github.com/marko-php/marko/pull/1114
* fix: save an entity again after its transaction was rolled back by @markshust in https://github.com/marko-php/marko/pull/1116
* fix: throw when committing an aborted postgresql transaction by @markshust in https://github.com/marko-php/marko/pull/1117
### New Features
* feat: let #[RoutePrefix] take its prefix from config by @markshust in https://github.com/marko-php/marko/pull/974
* feat: ship a starter module in marko/skeleton by @markshust in https://github.com/marko-php/marko/pull/980
* feat: build a class with runtime values through the container by @markshust in https://github.com/marko-php/marko/pull/989
* feat: show the context and suggestion of a boot error in development by @markshust in https://github.com/marko-php/marko/pull/1009
### Bug Fixes
* fix: require predis 3.7.1+ so composer can install again by @markshust in https://github.com/marko-php/marko/pull/791
* fix(devserver): pick test ports from per-worker slices by @markshust in https://github.com/marko-php/marko/pull/793
* fix: require dependency releases without known security advisories by @markshust in https://github.com/marko-php/marko/pull/794
* fix: run the sse connection cap tests on php 8.6 and warn about the open-file limit by @markshust in https://github.com/marko-php/marko/pull/823
* fix: refuse to pin a request to a host curl would resolve itself by @markshust in https://github.com/marko-php/marko/pull/825
* fix: cap the built-in queue backoff at 24 hours by @markshust in https://github.com/marko-php/marko/pull/834
* fix: always show file and line on the basic error page by @markshust in https://github.com/marko-php/marko/pull/837
* fix: load with() relationships on repository queries by @markshust in https://github.com/marko-php/marko/pull/968
* fix: run token-only apps without a session driver by @markshust in https://github.com/marko-php/marko/pull/971
* fix: show the menu items in the admin dashboard sidebar by @markshust in https://github.com/marko-php/marko/pull/976
* fix: recognise module::template names in the language server and mcp by @markshust in https://github.com/marko-php/marko/pull/992
* fix: let apps with marko/errors-advanced boot by @markshust in https://github.com/marko-php/marko/pull/996
* fix: group and sort entity collections by enums and dates by @markshust in https://github.com/marko-php/marko/pull/1007
* fix: run migrations with the read/write database configuration by @markshust in https://github.com/marko-php/marko/pull/1016
* fix: stop marko/lsp from reporting errors on valid code by @markshust in https://github.com/marko-php/marko/pull/1019
* fix: report plugin sort order conflicts in validate_module by @markshust in https://github.com/marko-php/marko/pull/1021
* fix: allow unset user, password and database in pubsub-pgsql by @markshust in https://github.com/marko-php/marko/pull/1025
* fix: share one filesystem manager between services by @markshust in https://github.com/marko-php/marko/pull/1040
* fix: verify bcrypt hashes with the bcrypt hasher by @markshust in https://github.com/marko-php/marko/pull/1041
* fix: check the password reset throttle before the user lookup by @markshust in https://github.com/marko-php/marko/pull/1047
* fix: finish the current message before pubsub:listen stops by @markshust in https://github.com/marko-php/marko/pull/1051
* fix: run the marko command without the posix extension by @markshust in https://github.com/marko-php/marko/pull/1055
* fix: detect the bun.lock file in marko up by @markshust in https://github.com/marko-php/marko/pull/1057
* fix: name every failed job and retry past a bad one by @markshust in https://github.com/marko-php/marko/pull/1058
* fix: copy package skills for claude code, cursor and copilot by @markshust in https://github.com/marko-php/marko/pull/1059
* fix: ship the tests folder and a composer test script with the skeleton by @markshust in https://github.com/marko-php/marko/pull/1060
* fix: let a notification be sent only once by @markshust in https://github.com/marko-php/marko/pull/1062
* fix: accept a long password against an argon2 hash when bcrypt is the default by @markshust in https://github.com/marko-php/marko/pull/1064
* fix: name the missing user provider binding in the error by @markshust in https://github.com/marko-php/marko/pull/1066
* fix: make pagination cursors URL-safe by @markshust in https://github.com/marko-php/marko/pull/1067
* fix: find a preference or plugin attribute in every valid spelling by @markshust in https://github.com/marko-php/marko/pull/1068
* fix: report a broken module in every test, not only the first by @markshust in https://github.com/marko-php/marko/pull/1076
* fix: type the entity collection list methods as lists by @markshust in https://github.com/marko-php/marko/pull/1078
* fix: keep config files devai cannot read by @markshust in https://github.com/marko-php/marko/pull/1079
* fix: accept a long password against its argon2 hash without marko/hashing by @markshust in https://github.com/marko-php/marko/pull/1083
* fix: keep the rest of an agent config file as it is by @markshust in https://github.com/marko-php/marko/pull/1086
* fix: index translations from the lang folders by @markshust in https://github.com/marko-php/marko/pull/1087
* fix: check the token's user in hasAbility() by @markshust in https://github.com/marko-php/marko/pull/1096
* fix: list only the user's menu items in admin section detail by @markshust in https://github.com/marko-php/marko/pull/1097
* fix: end the old remember token when device tokens are used by @markshust in https://github.com/marko-php/marko/pull/1098
* fix: roll back data migrations with db:rollback, db:reset and db:rebuild by @markshust in https://github.com/marko-php/marko/pull/1100
* fix: name authentication-database when remember token storage is unbound by @markshust in https://github.com/marko-php/marko/pull/1102
* fix: read the postgresql schema along the search_path by @markshust in https://github.com/marko-php/marko/pull/1104
* fix: open the template of the app's view engine in marko/lsp and resolve_template by @markshust in https://github.com/marko-php/marko/pull/1105
* fix: read the schema for db:diff from the primary by @markshust in https://github.com/marko-php/marko/pull/1106
### Documentation
* docs: declare ConfigException on the guzzle client's verb methods by @markshust in https://github.com/marko-php/marko/pull/798
* docs: add an upgrade guide for 0.17 by @markshust in https://github.com/marko-php/marko/pull/838
* docs: correct the docs, tutorials and READMEs against the source by @markshust in https://github.com/marko-php/marko/pull/937
* docs(release): publish fixed security advisories after a release by @markshust in https://github.com/marko-php/marko/pull/956
* docs: correct docblocks and pages after the 0.17 fixes by @markshust in https://github.com/marko-php/marko/pull/1091
* docs: complete the package inventory, testing examples and throws tags by @markshust in https://github.com/marko-php/marko/pull/1111
* docs: add the last merged changes to the 0.17 upgrade guide by @markshust in https://github.com/marko-php/marko/pull/1115
### Refactoring
* refactor: remove phpdoc tags that repeat native types and enforce it in php-cs-fixer by @TomasVotruba in https://github.com/marko-php/marko/pull/788
* refactor: remove dead code by @TomasVotruba in https://github.com/marko-php/marko/pull/804
* refactor: use array_first(), array_last() and array_any() by @TomasVotruba in https://github.com/marko-php/marko/pull/805
* refactor: use clamp() instead of nested max(min()) by @markshust in https://github.com/marko-php/marko/pull/822
* refactor: use partial application for pass-through callbacks by @markshust in https://github.com/marko-php/marko/pull/836
### Testing
* test: stop the oversize password test from failing at random by @markshust in https://github.com/marko-php/marko/pull/983
* test: boot a real app with every package by @markshust in https://github.com/marko-php/marko/pull/990
* test: give parallel test runs their own temp paths and safe timings by @markshust in https://github.com/marko-php/marko/pull/993
* test: give tests unique names and safe waits by @markshust in https://github.com/marko-php/marko/pull/1095
* test: run the mysql queue round trip with a fixed clock by @markshust in https://github.com/marko-php/marko/pull/1099
### CI
* ci: check dependencies for advisories and new major versions every night by @markshust in https://github.com/marko-php/marko/pull/799
### Maintenance
* chore(rector): add rules that remove useless param, return and var tags by @TomasVotruba in https://github.com/marko-php/marko/pull/792
* chore: ignore ext-imagick when provisioning a worktree by @markshust in https://github.com/marko-php/marko/pull/795
* chore: update the docs site's npm dependencies by @markshust in https://github.com/marko-php/marko/pull/797
* chore(deps): bump actions/setup-python from 6 to 7 by @dependabot[bot] in https://github.com/marko-php/marko/pull/800

## New Contributors
* @dependabot[bot] made their first contribution in https://github.com/marko-php/marko/pull/800


## [0.16.1] - 2026-12-11

### Bug Fixes
* fix: require predis 3.7.1+ so composer can install again by @markshust in https://github.com/marko-php/marko/pull/791
* fix: require dependency releases without known security advisories by @markshust in https://github.com/marko-php/marko/pull/794
* fix: refuse to pin a request to a host curl would resolve itself by @markshust in https://github.com/marko-php/marko/pull/825

## [0.16.0] - 2026-12-01

### Breaking Changes
* fix!: resolve log.path against the project root by @markshust in https://github.com/marko-php/marko/pull/729
* fix!: keep #[Can], #[RateLimit] and #[RequiresPermission] on subclassed controllers by @markshust in https://github.com/marko-php/marko/pull/730
* fix!: close wildcard validation bypass, quadratic expansion and numeric exists match by @markshust in https://github.com/marko-php/marko/pull/733
* fix!: group or conditions so they cannot escape other where constraints by @markshust in https://github.com/marko-php/marko/pull/734
* fix!: keep method-level middleware when a preference overrides a routed action by @markshust in https://github.com/marko-php/marko/pull/736
* fix!: close page cache poisoning and variant cap bypasses by @markshust in https://github.com/marko-php/marko/pull/737
* fix!: stop request headers overriding HTTP_* environment variables by @markshust in https://github.com/marko-php/marko/pull/738
* fix!: harden password reset: atomic single use, no enumeration, sessions ended by @markshust in https://github.com/marko-php/marko/pull/740
* fix!: limit request body size in the generated roadrunner config by @markshust in https://github.com/marko-php/marko/pull/741
* fix!: count login failures per resolved user by @markshust in https://github.com/marko-php/marko/pull/744
* fix!: fail loudly on unknown tls settings instead of using plaintext by @markshust in https://github.com/marko-php/marko/pull/747
* fix!: harden request handling: body caps, signed urls, file responses, forwarded-for by @markshust in https://github.com/marko-php/marko/pull/748
* fix!: two-factor lockout, passkey confirmation and owner-scoped token revocation by @markshust in https://github.com/marko-php/marko/pull/749
* fix!: debugbar checks the host header and redacts bindings and previews by @markshust in https://github.com/marko-php/marko/pull/751
* fix!: log redaction covers objects and survives invalid utf-8 by @markshust in https://github.com/marko-php/marko/pull/753
* fix!: bound search paging, hide raw values in entity errors, unblock queues on bad payloads by @markshust in https://github.com/marko-php/marko/pull/754
* fix!: private discovery temp file, session reset, worker upload trust, slot nonce, debugbar capture guard by @markshust in https://github.com/marko-php/marko/pull/755
* fix!: dev tooling follows core module rules, validates pids, gates devai skills, checks project ownership by @markshust in https://github.com/marko-php/marko/pull/756
* fix!: skip global intelephense install in non-interactive devai:install by @markshust in https://github.com/marko-php/marko/pull/769
* fix!: pin session.serialize_handler to php in session configure by @markshust in https://github.com/marko-php/marko/pull/774
* fix!: redeem two-factor codes atomically through the cache by @markshust in https://github.com/marko-php/marko/pull/776
* fix!: read the session guard's user from the primary database by @markshust in https://github.com/marko-php/marko/pull/778
* fix!: require php 8.5.13 as the minimum by @markshust in https://github.com/marko-php/marko/pull/779
* feat!: run cleanly on php 8.6 and test it in ci by @markshust in https://github.com/marko-php/marko/pull/780
* feat!: close the post-audit follow-ups and move to pest 5 by @markshust in https://github.com/marko-php/marko/pull/781
* feat!: refuse a log.path inside the public directory by @markshust in https://github.com/marko-php/marko/pull/783
### New Features
* feat: run mcp query_database on a dedicated read-only connection by @markshust in https://github.com/marko-php/marko/pull/777
### Bug Fixes
* fix: limit tcp connections to the amphp sse server by @markshust in https://github.com/marko-php/marko/pull/731
* fix: raise third-party dependency floors past known advisories by @markshust in https://github.com/marko-php/marko/pull/732
* fix: keep credentials out of logged stack traces by @markshust in https://github.com/marko-php/marko/pull/739
* fix: bound outgoing webhook responses and keep the dns pin behind a proxy by @markshust in https://github.com/marko-php/marko/pull/742
* fix: file cache reads no longer delete an entry that is being rewritten by @markshust in https://github.com/marko-php/marko/pull/743
* fix: close private sse streams when their token expires by @markshust in https://github.com/marko-php/marko/pull/745
* fix: bound frame count and disk cache in the imagick image processor by @markshust in https://github.com/marko-php/marko/pull/746
* fix: close the query_database read-check bypasses by @markshust in https://github.com/marko-php/marko/pull/750
* fix: skip symlinked guideline files in devai with a logged warning by @markshust in https://github.com/marko-php/marko/pull/770
* fix: reset debugbar state per request in long-running workers by @markshust in https://github.com/marko-php/marko/pull/771
* fix: treat pr text as untrusted data in the release announcement by @markshust in https://github.com/marko-php/marko/pull/773
* fix: give release test workers the same memory as composer test by @markshust in https://github.com/marko-php/marko/pull/786
### Testing
* fix: unlink symlinks in the devai test cleanup helper by @markshust in https://github.com/marko-php/marko/pull/782
* test: count unreaped zombies as gone in devserver stop tests by @markshust in https://github.com/marko-php/marko/pull/787
### CI
* ci: keep the split and deploy token away from third-party code by @markshust in https://github.com/marko-php/marko/pull/752
* ci: split MARKO_BUILD_PAT into narrower docs and split tokens by @markshust in https://github.com/marko-php/marko/pull/772
* ci: notify packagist with the safe token only by @markshust in https://github.com/marko-php/marko/pull/784
* ci: retry the splitsh-lite download in the split workflow by @markshust in https://github.com/marko-php/marko/pull/785
### Maintenance
* chore: apply non-breaking npm audit fixes to the docs site by @markshust in https://github.com/marko-php/marko/pull/735
* chore: upgrade docs site to astro 7 and starlight 0.43 by @markshust in https://github.com/marko-php/marko/pull/775


## [0.15.0] - 2026-11-28

### Breaking Changes
* fix: reset resettable services between queue jobs and scheduler runs by @markshust in https://github.com/marko-php/marko/pull/723
* feat: run each migration in a transaction on postgresql by @markshust in https://github.com/marko-php/marko/pull/724
* fix: plugin interface wrappers keep the target's other interfaces by @markshust in https://github.com/marko-php/marko/pull/727
### New Features
* feat: split the release announcement summary into short paragraphs by @markshust in https://github.com/marko-php/marko/pull/713
* feat: post release announcements as the marko knight and split the changelog by section by @markshust in https://github.com/marko-php/marko/pull/714
* feat: opt-in #[Subject] parameter for plugins by @markshust in https://github.com/marko-php/marko/pull/725
### Bug Fixes
* fix: stop the release announcement rejecting php attribute names as markdown by @markshust in https://github.com/marko-php/marko/pull/712
* fix(database-pgsql): read index columns back without postgres's quotes by @etienne-scherrer in https://github.com/marko-php/marko/pull/715
* fix: reconnect after a lost database connection by @markshust in https://github.com/marko-php/marko/pull/720
### Documentation
* docs: use feature/ for every branch in CONTRIBUTING.md by @markshust in https://github.com/marko-php/marko/pull/719
### CI
* ci: pull service images from the google mirror of docker hub by @markshust in https://github.com/marko-php/marko/pull/722
* ci: require roadrunner-cli 3.1 so the roadrunner binary installs again by @markshust in https://github.com/marko-php/marko/pull/728


## [0.14.0] - 2026-11-18

### Breaking Changes
* fix(security)!: check the csrf token after the route's own middleware by @etienne-scherrer in https://github.com/marko-php/marko/pull/680
* fix: merge module config by source priority and correct config docs by @markshust in https://github.com/marko-php/marko/pull/707
* feat: read #[ForeignKey] and derive table-scoped index and foreign key names by @markshust in https://github.com/marko-php/marko/pull/709
### New Features
* feat: constructor argument substitution via an arguments key in module.php by @markshust in https://github.com/marko-php/marko/pull/687
* feat: show warnings on the error page in development web requests by @markshust in https://github.com/marko-php/marko/pull/696
* feat: add a twig slot() function so layouts work with twig by @markshust in https://github.com/marko-php/marko/pull/698
### Bug Fixes
* fix(core): reset request state behind a plugin interface proxy by @etienne-scherrer in https://github.com/marko-php/marko/pull/681
* fix(errors-advanced): report warnings as non-fatal instead of rendering a page by @etienne-scherrer in https://github.com/marko-php/marko/pull/682
* fix: refuse plugins on final classes and final methods with a loud error by @markshust in https://github.com/marko-php/marko/pull/684
### Documentation
* docs: explain plugin sort order conflicts by @markshust in https://github.com/marko-php/marko/pull/688
* docs: lead argument substitution with a simple literal example by @markshust in https://github.com/marko-php/marko/pull/689
* docs: coming from magento guide by @markshust in https://github.com/marko-php/marko/pull/690
* docs: list every docs page in the sidebar and lint for it by @markshust in https://github.com/marko-php/marko/pull/695
* docs: fix layout template names and use self-closing slot tags by @markshust in https://github.com/marko-php/marko/pull/697
* docs: add a coming from laravel guide by @markshust in https://github.com/marko-php/marko/pull/700
* docs: one param and one check per line in code examples by @markshust in https://github.com/marko-php/marko/pull/701
* docs: run plans from the current session with copied plans by @markshust in https://github.com/marko-php/marko/pull/704
* docs: say where plans live now that worktrees hold a copy by @markshust in https://github.com/marko-php/marko/pull/705
### Testing
* test: replace the flaky gmail smtp socket test with a loopback test by @markshust in https://github.com/marko-php/marko/pull/710
* test: run the roadrunner end-to-end suite on every pull request by @markshust in https://github.com/marko-php/marko/pull/711
### CI
* ci: announce each release in slack by @markshust in https://github.com/marko-php/marko/pull/679
* ci: queue docs deploys so close pushes never race by @markshust in https://github.com/marko-php/marko/pull/702
### Maintenance
* chore: run every change in its own worktree by @markshust in https://github.com/marko-php/marko/pull/699
* feat: enforce one check per line in compound conditions by @markshust in https://github.com/marko-php/marko/pull/703


## [0.13.0] - 2026-11-03

### Breaking Changes
* feat: expose the queue name on job processing events by @markshust in https://github.com/marko-php/marko/pull/672
* feat: add read-only password reset token check to the broker by @markshust in https://github.com/marko-php/marko/pull/673
* fix: keep config keys overridden with null and add an explicit RemoveKey marker by @markshust in https://github.com/marko-php/marko/pull/674
* feat: accept remember on attempt() and carry it through login challenges by @markshust in https://github.com/marko-php/marko/pull/676
* feat: per-queue retry_after by @markshust in https://github.com/marko-php/marko/pull/677
* fix: refuse options a command does not declare, and give --help a meaning by @markshust in https://github.com/marko-php/marko/pull/678
### New Features
* feat: add a first-party sqlite database driver by @markshust in https://github.com/marko-php/marko/pull/663
* feat: standardize how drivers handle unsupported features by @markshust in https://github.com/marko-php/marko/pull/665
### Bug Fixes
* fix: rebuild symbol index after composer changes and index root config by @markshust in https://github.com/marko-php/marko/pull/650
* fix: install and verify claude code plugins in devai:install by @markshust in https://github.com/marko-php/marko/pull/651
* fix: unregister app error handlers after testing boot by @markshust in https://github.com/marko-php/marko/pull/652
* fix: keep a failed migration's original exception and harden sqlite batch keys by @markshust in https://github.com/marko-php/marko/pull/669
* fix: send one set-cookie header per cookie on a response by @markshust in https://github.com/marko-php/marko/pull/670
* fix: index only marko modules from vendor in codeindexer by @markshust in https://github.com/marko-php/marko/pull/671
* fix: read the request body lazily and refuse bodies over post_max_size by @markshust in https://github.com/marko-php/marko/pull/675


## [0.12.0] - 2026-11-01

### Breaking Changes
* feat: gate before hooks, policy-level before and an ability-checked event by @markshust in https://github.com/marko-php/marko/pull/571
* feat!: add remember, add, pull and forever to the cache by @markshust in https://github.com/marko-php/marko/pull/572
* feat!: add marko/redis shared connection package and move cache-redis onto it by @markshust in https://github.com/marko-php/marko/pull/573
* feat!: engine-agnostic template functions, shared view data and precompile contract by @markshust in https://github.com/marko-php/marko/pull/577
* feat!: streamed and file responses with http range support by @markshust in https://github.com/marko-php/marko/pull/578
* feat!: relationship existence filters with exists, column comparison and not-in query primitives by @markshust in https://github.com/marko-php/marko/pull/579
* feat!: queue job contract changes (per-job state, release(JobInterface), PushResult, shared JobRunner) by @markshust in https://github.com/marko-php/marko/pull/580
* feat!: log handler contract, handler stacking and a stdout/stderr stream handler by @markshust in https://github.com/marko-php/marko/pull/581
* feat!: schedule console commands and run them in the background by @markshust in https://github.com/marko-php/marko/pull/582
* feat!: end a user's other sessions and remember-me devices by @markshust in https://github.com/marko-php/marko/pull/587
* feat!: job failure hook, one final-failure path, and job lifecycle events by @markshust in https://github.com/marko-php/marko/pull/591
* feat: run scheduled tasks on one server with onOneServer() and a lock-backed TaskMutex by @markshust in https://github.com/marko-php/marko/pull/592
* feat!: queue retry deadline (RetryUntilInterface), maxExceptions and self-release by @markshust in https://github.com/marko-php/marko/pull/597
* feat!: per-job timeout, worker --max-time, and one worker stop-reason mechanism by @markshust in https://github.com/marko-php/marko/pull/602
* feat!: redis queue driver (marko/queue-redis) by @markshust in https://github.com/marko-php/marko/pull/603
* feat!: queue:restart for graceful worker restarts after deploys by @markshust in https://github.com/marko-php/marko/pull/605
* feat: make marko/cache optional for marko/queue by @markshust in https://github.com/marko-php/marko/pull/607
* refactor!: set the module loader once in the latte and twig engine factories by @markshust in https://github.com/marko-php/marko/pull/628
* refactor!: move SleeperInterface into marko/core by @markshust in https://github.com/marko-php/marko/pull/629
* feat: detect changes to the discovery environment variables in the config cache by @markshust in https://github.com/marko-php/marko/pull/630
* fix: resolve a relative cache path against the project root by @markshust in https://github.com/marko-php/marko/pull/631
* feat!: log queue worker output through LoggerInterface instead of error_log() by @markshust in https://github.com/marko-php/marko/pull/633
### New Features
* feat: scheduler time helpers, per-task time zones and when/skip conditions by @markshust in https://github.com/marko-php/marko/pull/568
* feat: notification sender interface and FakeNotificationSender by @markshust in https://github.com/marko-php/marko/pull/569
* feat: format, size, date comparison, distinct and enum validation rules by @markshust in https://github.com/marko-php/marko/pull/570
* feat: filesystem fake, swappable disks via FilesystemManagerInterface and shared path rules by @markshust in https://github.com/marko-php/marko/pull/574
* feat: password reset broker with hashed, expiring tokens by @markshust in https://github.com/marko-php/marko/pull/575
* feat: production config caching through discovery:cache by @markshust in https://github.com/marko-php/marko/pull/576
* feat: implicit and presence-aware validation rules by @markshust in https://github.com/marko-php/marko/pull/583
* feat: password confirmation middleware for sensitive routes by @markshust in https://github.com/marko-php/marko/pull/584
* feat: exists and unique validation rules for entities (marko/validation-database) by @markshust in https://github.com/marko-php/marko/pull/585
* feat: session, auth, download and json validation assertions for http tests by @markshust in https://github.com/marko-php/marko/pull/586
* feat: atomic cache locks with redis, file and array stores by @markshust in https://github.com/marko-php/marko/pull/588
* feat: login challenge hook and two-factor authentication package by @markshust in https://github.com/marko-php/marko/pull/589
* feat: current password and password strength validation rules by @markshust in https://github.com/marko-php/marko/pull/590
* feat: passkey (webauthn) sign-in and management package (marko/authentication-passkey) by @markshust in https://github.com/marko-php/marko/pull/593
* feat: latte and twig template precompilers for view:cache by @markshust in https://github.com/marko-php/marko/pull/594
* feat: signed and temporary signed urls with a valid-signature middleware by @markshust in https://github.com/marko-php/marko/pull/595
* feat: unique queue jobs (UniqueJobInterface) that skip duplicate dispatches by @markshust in https://github.com/marko-php/marko/pull/596
* feat: add marko/forms with redirect-back flash of validation errors and old input by @markshust in https://github.com/marko-php/marko/pull/598
* feat: email verification with signed links and a verified middleware by @markshust in https://github.com/marko-php/marko/pull/599
* feat: flashed validation-error and old-input assertions on TestResponse by @markshust in https://github.com/marko-php/marko/pull/600
* feat: register only named packages with bin/register-packagist.sh by @markshust in https://github.com/marko-php/marko/pull/606
* feat: list URL_SIGNING_KEY in the skeleton .env.example by @markshust in https://github.com/marko-php/marko/pull/622
* feat: serve file and streamed responses through the roadrunner bridge by @markshust in https://github.com/marko-php/marko/pull/626
* feat: add FakeUserPersister to marko/testing by @markshust in https://github.com/marko-php/marko/pull/627
* feat: database-backed password reset token repository (marko/authentication-database) by @markshust in https://github.com/marko-php/marko/pull/635
* feat: cache-backed restart signal for queue workers on several hosts by @markshust in https://github.com/marko-php/marko/pull/637
* feat: ship marko/log with the file and stream handlers in the skeleton by @markshust in https://github.com/marko-php/marko/pull/642
* feat: throw when a failed job can't be stored instead of only logging it by @markshust in https://github.com/marko-php/marko/pull/643
### Bug Fixes
* fix: render validation redirects through http exception responders by @markshust in https://github.com/marko-php/marko/pull/604
* fix: accept the compiled-template cache directory on windows by @markshust in https://github.com/marko-php/marko/pull/623
* fix: declare health's optional packages and fail loudly when one is missing by @markshust in https://github.com/marko-php/marko/pull/634
* fix: resolve relative local disk roots against the project root by @markshust in https://github.com/marko-php/marko/pull/638
* fix: make flaky detached devserver and amphp sse stream timeout tests deterministic by @markshust in https://github.com/marko-php/marko/pull/639
### Documentation
* docs: remove the markotalk example from the readme and docs by @markshust in https://github.com/marko-php/marko/pull/645
### Refactoring
* refactor: verify admin passwords through PasswordVerifierInterface by @markshust in https://github.com/marko-php/marko/pull/624
* refactor: resolve configured paths through ProjectPaths by @markshust in https://github.com/marko-php/marko/pull/632
### Testing
* test: derive the root composer.json package set from packages/ by @markshust in https://github.com/marko-php/marko/pull/625
### CI
* ci: label a pr breaking only for a ! title or BREAKING CHANGE: footer by @markshust in https://github.com/marko-php/marko/pull/644
* ci: bump checkout to v7, setup-node to v7 and composer-install to v4 by @markshust in https://github.com/marko-php/marko/pull/646
### Maintenance
* chore: tests never read documentation by @markshust in https://github.com/marko-php/marko/pull/530


## [0.11.0] - 2026-10-06

### Breaking Changes
* fix!: wire up or remove config keys nothing reads by @markshust in https://github.com/marko-php/marko/pull/520
* fix!: render layouts innermost so route middleware headers and cookies survive by @markshust in https://github.com/marko-php/marko/pull/522
* feat!: add a destructive marker to #[Command] and refuse marked commands in mcp by @markshust in https://github.com/marko-php/marko/pull/524
* feat!: pin webhook connections to the ip the url policy validated by @markshust in https://github.com/marko-php/marko/pull/525
### New Features
* feat: ship a shared FakeEncryptor in marko/testing by @markshust in https://github.com/marko-php/marko/pull/523
* feat: per-device remember-me tokens by @markshust in https://github.com/marko-php/marko/pull/527
### Bug Fixes
* fix: pass csrf token when re-rendering the admin login form after failed credentials by @markshust in https://github.com/marko-php/marko/pull/519
* fix: run a dummy bcrypt check before rejecting unhashable values in BcryptHasher::verify by @markshust in https://github.com/marko-php/marko/pull/521
### Documentation
* docs: update mcp allow_destructive config comment for the destructive marker by @markshust in https://github.com/marko-php/marko/pull/526


## [0.10.0] - 2026-10-06

### Breaking Changes
* fix!: filter when() and missing() in resource collections and nested resources by @markshust in https://github.com/marko-php/marko/pull/441
* fix!: resolve session.path against the project root and refuse public/ by @markshust in https://github.com/marko-php/marko/pull/442
* fix!: equalize login timing and reject non-string login credentials by @markshust in https://github.com/marko-php/marko/pull/444
* fix!: enforce token tokenable_type and api token abilities in the gate by @markshust in https://github.com/marko-php/marko/pull/445
* fix!: validate mail attachment header fields and stuff dots after bare lf by @markshust in https://github.com/marko-php/marko/pull/446
* fix: preserve parameter default values in plugin interceptors by @markshust in https://github.com/marko-php/marko/pull/448
* fix!: hmac-sign file cache entries before unserializing them by @markshust in https://github.com/marko-php/marko/pull/449
* fix!: bind controller params from request input only via explicit attributes by @markshust in https://github.com/marko-php/marko/pull/450
* fix!: keep credentialed requests out of the page cache by @markshust in https://github.com/marko-php/marko/pull/451
* fix!: restrict url validation rule to http and https by default by @markshust in https://github.com/marko-php/marko/pull/452
* fix!: reject empty and short webhook secrets by @markshust in https://github.com/marko-php/marko/pull/453
* fix!: make mcp query_database read-only mode enforceable by @markshust in https://github.com/marko-php/marko/pull/454
* fix!: measure numeric strings by length in min/max/between unless the field is numeric by @markshust in https://github.com/marko-php/marko/pull/455
* fix!: compute amphp subscriber token mac over the encoded payload by @markshust in https://github.com/marko-php/marko/pull/456
* fix!: confine local filesystem to its root and stop deleteDirectory following symlinks by @markshust in https://github.com/marko-php/marko/pull/457
* fix!: restrict channel placeholder charset and refuse uri-template topics by @markshust in https://github.com/marko-php/marko/pull/458
* fix!: register csrf middleware globally and support xsrf-token for spas by @markshust in https://github.com/marko-php/marko/pull/459
* fix!: block ssrf in outgoing webhooks and stop following redirects by @markshust in https://github.com/marko-php/marko/pull/461
* fix!: separate the admin guard and user provider from the frontend by @markshust in https://github.com/marko-php/marko/pull/463
* fix!: sniff image format and set resource limits before imagick decodes input by @markshust in https://github.com/marko-php/marko/pull/464
* fix!: limit database search to declared columns and escape like wildcards by @markshust in https://github.com/marko-php/marko/pull/465
* fix!: stop leaking exception details from /health and enforce health.secret by @markshust in https://github.com/marko-php/marko/pull/466
* fix!: reject bcrypt passwords over 72 bytes or containing nul by @markshust in https://github.com/marko-php/marko/pull/467
* fix!: keep image/* wildcard in mimetypes from admitting svg by @markshust in https://github.com/marko-php/marko/pull/468
* fix!: drop underscore header names in roadrunner request bridge by @markshust in https://github.com/marko-php/marko/pull/469
* fix!: reject traversal values in route parameters by @markshust in https://github.com/marko-php/marko/pull/470
* fix!: harden debugbar redaction, storage permissions and access control by @markshust in https://github.com/marko-php/marko/pull/472
* fix!: give http-guzzle default timeouts, require guzzle ^7.9, and redact urls in exceptions by @markshust in https://github.com/marko-php/marko/pull/473
* fix!: install a safe bootstrap error handler before application boot by @markshust in https://github.com/marko-php/marko/pull/475
* fix!: default compiled-template cache to storage/views and refuse unsafe directories by @markshust in https://github.com/marko-php/marko/pull/477
* fix!: guard mail-log against production and stop logging bodies outside dev by @markshust in https://github.com/marko-php/marko/pull/478
* fix!: escape log control characters, restrict log file permissions, redact sensitive context by @markshust in https://github.com/marko-php/marko/pull/479
* fix!: add owner-scoped markAsReadFor and deleteFor to notification repository by @markshust in https://github.com/marko-php/marko/pull/482
* fix!: use native prepares and single statements on mysql by @markshust in https://github.com/marko-php/marko/pull/484
* fix!: refuse untrusted discovery cache files and randomize temp names by @markshust in https://github.com/marko-php/marko/pull/486
* fix!: return only aggregate counts from the amphp health endpoint by @markshust in https://github.com/marko-php/marko/pull/488
* fix!: verify tls by default for pgsql, mysql, pubsub and rabbitmq transports by @markshust in https://github.com/marko-php/marko/pull/490
* fix!: store media on the configured disk and verify uploaded tmp paths by @markshust in https://github.com/marko-php/marko/pull/491
* fix!: enforce admin section permissions and class-level requirespermission by @markshust in https://github.com/marko-php/marko/pull/496
* fix!: send security headers globally without overriding route headers by @markshust in https://github.com/marko-php/marko/pull/497
* fix!: harden rate limiter against ipv6 rotation, cache fail-open and proxy ranges by @markshust in https://github.com/marko-php/marko/pull/498
* fix!: allowlist mcp console commands, refuse production serving, tail logs by @markshust in https://github.com/marko-php/marko/pull/499
* fix!: bound page cache key flooding and make tag indexing o(1) by @markshust in https://github.com/marko-php/marko/pull/500
* fix!: derive hmac subkeys and bind cache macs to their key by @markshust in https://github.com/marko-php/marko/pull/501
* feat!: add associated data, key rotation and per-cipher key length to encryption by @markshust in https://github.com/marko-php/marko/pull/502
* fix!: expire remember-me tokens server-side and rotate session and csrf token on login and logout by @markshust in https://github.com/marko-php/marko/pull/503
* fix!: remove config keys nothing reads and guard against new ones by @markshust in https://github.com/marko-php/marko/pull/504
* fix!: verify #[WebhookEndpoint] routes and harden webhook replay, queue secrets and body parsing by @markshust in https://github.com/marko-php/marko/pull/505
* fix!: add queue worker timeout, memory and job limits, and graceful shutdown by @markshust in https://github.com/marko-php/marko/pull/507
* fix!: rehash passwords on login and back authentication with marko/hashing by @markshust in https://github.com/marko-php/marko/pull/508
* feat!: throttle login attempts with lockout and exponential backoff by @markshust in https://github.com/marko-php/marko/pull/509
### Bug Fixes
* fix: reject truncated gcm auth tags and wrong-length ivs in openssl decrypt by @markshust in https://github.com/marko-php/marko/pull/439
* fix: pass inner denials through layout middleware by @markshust in https://github.com/marko-php/marko/pull/440
* fix: split sse data on every line terminator and reject nul in fields by @markshust in https://github.com/marko-php/marko/pull/443
* fix: reject path traversal in template names by @markshust in https://github.com/marko-php/marko/pull/447
* fix: enforce dimension and decompression-bomb limits in gd image processor by @markshust in https://github.com/marko-php/marko/pull/460
* fix: read session rows from the primary on read/write split connections by @markshust in https://github.com/marko-php/marko/pull/462
* fix: reject poison rabbitmq messages and ack only after a confirmed republish by @markshust in https://github.com/marko-php/marko/pull/474
* fix: encode s3 copy source, reject unsafe paths, bound temporary url expiry by @markshust in https://github.com/marko-php/marko/pull/476
* fix: resolve rollback migration names against known migration files by @markshust in https://github.com/marko-php/marko/pull/480
* fix: render generated migration sql as escaped string literals by @markshust in https://github.com/marko-php/marko/pull/481
* fix: validate devai orphan-skill names before recursive cleanup by @markshust in https://github.com/marko-php/marko/pull/485
* fix: return 403 from pusher auth for channels with no authorizer by @markshust in https://github.com/marko-php/marko/pull/487
* fix: mask credential headers and harden error handler fallbacks by @markshust in https://github.com/marko-php/marko/pull/489
* fix: strip all secret-looking keys from failed login event credentials by @markshust in https://github.com/marko-php/marko/pull/492
* fix: make discovery skips of files referencing missing marko classes visible by @markshust in https://github.com/marko-php/marko/pull/493
* fix: harden devai supply chain by @markshust in https://github.com/marko-php/marko/pull/494
* fix: quote smtp display names and validate envelope addresses by @markshust in https://github.com/marko-php/marko/pull/495
### Testing
* test: fix amphp token tests after channel charset change by @markshust in https://github.com/marko-php/marko/pull/471
* test: fix csrf rotation encryptor fake after aad interface change by @markshust in https://github.com/marko-php/marko/pull/506
* test: fix roadrunner e2e session-cookie assertion after global csrf by @markshust in https://github.com/marko-php/marko/pull/510
### CI
* fix: send packagist token in authorization header instead of url by @markshust in https://github.com/marko-php/marko/pull/483


## [0.9.0] - 2026-10-06

### Breaking Changes
* fix(mail-smtp): build RFC 5322 conformant messages and repair STARTTLS by @etienne-scherrer in https://github.com/marko-php/marko/pull/158
* fix: mirror real env vars into $_ENV, share config, and add AppEnvironment by @markshust in https://github.com/marko-php/marko/pull/192
* feat: support --name value for long cli options by @markshust in https://github.com/marko-php/marko/pull/196
* fix: harden the rate limiter for redis, ipv6 and per-route limits by @markshust in https://github.com/marko-php/marko/pull/197
* feat: add psr-20 clock with a fake for tests by @markshust in https://github.com/marko-php/marko/pull/200
* feat: wire remember-me and auth events through AuthManager by @markshust in https://github.com/marko-php/marko/pull/201
* fix: stop database queue retrying forever and bind the queue worker by @markshust in https://github.com/marko-php/marko/pull/202
* feat: add entity casts, automatic timestamps and encrypted columns by @markshust in https://github.com/marko-php/marko/pull/206
* feat: route precedence, 405, HEAD, OPTIONS and global cors by @markshust in https://github.com/marko-php/marko/pull/210
* feat: savepoints, after-commit callbacks, row locks and upsert by @markshust in https://github.com/marko-php/marko/pull/213
* fix: record a container-aware job that fails for the last time instead of crashing the worker by @markshust in https://github.com/marko-php/marko/pull/241
* refactor: move the console confirmation prompter into core by @markshust in https://github.com/marko-php/marko/pull/244
* fix: render authorization failures through the exception renderer by @markshust in https://github.com/marko-php/marko/pull/246
* feat: typed exceptions and opt-in retries for database concurrency errors by @markshust in https://github.com/marko-php/marko/pull/247
* feat: resolve the gate and guard lazily in the #[Can] middleware by @markshust in https://github.com/marko-php/marko/pull/249
* feat: require --force for destructive db commands outside development and testing by @markshust in https://github.com/marko-php/marko/pull/259
* feat: skip stateful middleware on unmatched requests and persist sessions lazily by @markshust in https://github.com/marko-php/marko/pull/260
* feat!: wire the authentication-token guard through a guard driver registry by @markshust in https://github.com/marko-php/marko/pull/261
* refactor: read time through the psr-20 clock in database, queue, queue-database and scheduler by @markshust in https://github.com/marko-php/marko/pull/272
* refactor: read time through the psr-20 clock in authentication, admin-auth, errors and log by @markshust in https://github.com/marko-php/marko/pull/274
* fix: run destructive test database helpers only in testing environments by @markshust in https://github.com/marko-php/marko/pull/278
* fix: validate session ids against the store so unknown cookies are never adopted by @markshust in https://github.com/marko-php/marko/pull/285
* feat: start the session lazily on cookieless requests by @markshust in https://github.com/marko-php/marko/pull/299
* fix: store queue, token, notification and webhook timestamps in database.timezone by @markshust in https://github.com/marko-php/marko/pull/300
* fix: throw for guard names missing from authentication.guards by @markshust in https://github.com/marko-php/marko/pull/302
* refactor: render admin-api errors through HttpException instead of an errors envelope by @markshust in https://github.com/marko-php/marko/pull/316
* feat: read database-generated primary keys back on save by @markshust in https://github.com/marko-php/marko/pull/321
* feat: pin the database session time zone to database.timezone on connect by @markshust in https://github.com/marko-php/marko/pull/327
* feat: quote every identifier through ConnectionInterface::quoteIdentifier() by @markshust in https://github.com/marko-php/marko/pull/331
* feat: build admin sections on first use instead of at boot by @markshust in https://github.com/marko-php/marko/pull/333
* feat: update, report and prune unregistered admin permissions on sync by @markshust in https://github.com/marko-php/marko/pull/335
* fix: create the admin-auth tables from entities on db:migrate by @markshust in https://github.com/marko-php/marko/pull/340
* feat: create the queue and session tables from entities with db:migrate by @markshust in https://github.com/marko-php/marko/pull/345
* fix: give admin-auth keys, slugs and emails one canonical form on every driver by @markshust in https://github.com/marko-php/marko/pull/350
* fix: capture warning reasons instead of suppressing them with @ by @markshust in https://github.com/marko-php/marko/pull/359
* refactor: remove the deprecated global env() helper by @markshust in https://github.com/marko-php/marko/pull/361
### New Features
* feat: response decoration api with cookie support by @markshust in https://github.com/marko-php/marko/pull/152
* feat: roadrunner application server support by @markshust in https://github.com/marko-php/marko/pull/153
* feat: validate http client options and add FakeHttpClient by @markshust in https://github.com/marko-php/marko/pull/194
* feat: parse json request bodies and map uploaded files by @markshust in https://github.com/marko-php/marko/pull/198
* feat: map exceptions to http responses and fix errors-advanced by @markshust in https://github.com/marko-php/marko/pull/203
* feat: add broadcasting interface with mercure and pusher drivers by @markshust in https://github.com/marko-php/marko/pull/205
* feat: work queues in priority order and make retry backoff configurable by @markshust in https://github.com/marko-php/marko/pull/207
* feat: throw typed exceptions for database constraint violations by @markshust in https://github.com/marko-php/marko/pull/208
* feat: queue async observers through marko/queue instead of running them inline by @markshust in https://github.com/marko-php/marko/pull/209
* feat: add an in-process HTTP test client to marko/testing by @markshust in https://github.com/marko-php/marko/pull/212
* feat: add native async SSE broadcasting server (marko/broadcasting-amphp) by @markshust in https://github.com/marko-php/marko/pull/214
* feat: add database test refresh and entity factories by @markshust in https://github.com/marko-php/marko/pull/215
* feat: named routes, prefixes, catch-all and constrained parameters, WithoutMiddleware by @markshust in https://github.com/marko-php/marko/pull/216
* feat: cache module discovery and routes so production requests skip re-scanning by @markshust in https://github.com/marko-php/marko/pull/237
* feat: lossless, case-insensitive response header access by @markshust in https://github.com/marko-php/marko/pull/238
* feat: multi-file uploads and a scoped cookie jar in the test client by @markshust in https://github.com/marko-php/marko/pull/240
* feat: add file upload validation rules by @markshust in https://github.com/marko-php/marko/pull/242
* feat: support pusher presence channels by @markshust in https://github.com/marko-php/marko/pull/273
* feat: honour cookie expiry, samesite and public suffixes in the test client jar by @markshust in https://github.com/marko-php/marko/pull/279
* feat: validate array items with wildcard keys like photos.* and items.*.name by @markshust in https://github.com/marko-php/marko/pull/280
* feat: wire token_expiration_days as the default token lifetime by @markshust in https://github.com/marko-php/marko/pull/281
* feat: back off between transaction retries and retry mariadb 1020 conflicts by @markshust in https://github.com/marko-php/marko/pull/284
* feat: fail the boot when #[Can] routes exist but the guard cannot be built by @markshust in https://github.com/marko-php/marko/pull/286
* feat: read config env values through a typed Env reader that rejects invalid input by @markshust in https://github.com/marko-php/marko/pull/334
* feat: read generated keys back on mariadb with insert returning by @markshust in https://github.com/marko-php/marko/pull/339
* feat: deprecate the global env() helper and drop stale marko/env requires by @markshust in https://github.com/marko-php/marko/pull/348
* feat: name the config file in errors thrown while it loads by @markshust in https://github.com/marko-php/marko/pull/349
### Bug Fixes
* fix: retry the packagist update on transient upstream failures by @markshust in https://github.com/marko-php/marko/pull/148
* fix: register marko/testing pest expectations through a pest plugin by @markshust in https://github.com/marko-php/marko/pull/190
* fix: enforce #[Can] authorization via global middleware by @markshust in https://github.com/marko-php/marko/pull/191
* fix: make the scheduler run boot-registered tasks, add overlap protection and schedule:work by @markshust in https://github.com/marko-php/marko/pull/193
* fix: make redis and rabbitmq drivers honor their config by @markshust in https://github.com/marko-php/marko/pull/195
* fix: share the database connection and entity hydrator across repositories by @markshust in https://github.com/marko-php/marko/pull/199
* fix: make db:migrate and db:rebuild safe in production by @markshust in https://github.com/marko-php/marko/pull/211
* fix: apply and reverse column default and nullability changes in migrations by @markshust in https://github.com/marko-php/marko/pull/243
* fix: share one redis connection across pubsub-redis subscriptions by @markshust in https://github.com/marko-php/marko/pull/245
* fix: make devserver process stop deterministic and its tests flake-free by @markshust in https://github.com/marko-php/marko/pull/248
* fix: fail a job with an invalid backoff instead of stopping the worker by @markshust in https://github.com/marko-php/marko/pull/258
* fix: serve never-expiring page cache entries and reject negative ttls by @markshust in https://github.com/marko-php/marko/pull/277
* fix: report 4xx/5xx bodies from mercure, pusher and webhook senders by @markshust in https://github.com/marko-php/marko/pull/283
* fix: keep accepted lengths, defaults and native definitions in mysql column modifications by @markshust in https://github.com/marko-php/marko/pull/287
* fix: detect devserver startup failures without fixed sleeps by @markshust in https://github.com/marko-php/marko/pull/288
* fix: send the stateless guard's challenge on #[Can] 401s by @markshust in https://github.com/marko-php/marko/pull/298
* fix: cast postgresql type changes and support expression column defaults by @markshust in https://github.com/marko-php/marko/pull/301
* fix: apply webhook.timeout to deliveries and cap recorded success bodies by @markshust in https://github.com/marko-php/marko/pull/308
* fix: bind the admin permission registry as a shared singleton by @markshust in https://github.com/marko-php/marko/pull/309
* fix: generate uniqueness changes and settle mysql introspected types and defaults by @markshust in https://github.com/marko-php/marko/pull/310
* fix: roll back started services when marko up fails and support IPv6 hosts by @markshust in https://github.com/marko-php/marko/pull/312
* fix: change the sequence type with a postgresql auto-increment key by @markshust in https://github.com/marko-php/marko/pull/317
* fix: answer admin guests on a stateless guard with a 401 instead of a login redirect by @markshust in https://github.com/marko-php/marko/pull/319
* fix: throw a helpful AdminException when a class lacks #[AdminSection] by @markshust in https://github.com/marko-php/marko/pull/320
* fix: settle expression defaults the database rewrites so db:diff reaches zero by @markshust in https://github.com/marko-php/marko/pull/322
* fix: discover admin sections and permissions at boot by @markshust in https://github.com/marko-php/marko/pull/326
* fix: shorten derived index and foreign key names over 63 bytes by @markshust in https://github.com/marko-php/marko/pull/328
* fix: compile mariadb shared-lock modifiers as lock in share mode by @markshust in https://github.com/marko-php/marko/pull/332
* fix: step mysql batch insert ids by auto_increment_increment and document returning row order by @markshust in https://github.com/marko-php/marko/pull/351
* fix: add primary-key columns to existing tables together with their key by @markshust in https://github.com/marko-php/marko/pull/352
* fix: quote raw sql identifiers through the connection in every package by @markshust in https://github.com/marko-php/marko/pull/353
* fix: sync admin user roles in one transaction with batched inserts by @markshust in https://github.com/marko-php/marko/pull/354
### Documentation
* docs: embed introduction video on the Introduction page by @markshust in https://github.com/marko-php/marko/pull/155
* docs: remove scanlines and default captions from the intro video by @markshust in https://github.com/marko-php/marko/pull/157
* docs: fix wrong snippets in readmes and docs and guard class references by @markshust in https://github.com/marko-php/marko/pull/189
* docs: show env() and Env side by side in the env docs by @markshust in https://github.com/marko-php/marko/pull/360
### Refactoring
* refactor: use query builder row locks and savepoints in DatabaseQueue and RoleRepository by @markshust in https://github.com/marko-php/marko/pull/239
* refactor: read time through the psr-20 clock in the cache drivers and rate limiter by @markshust in https://github.com/marko-php/marko/pull/270
* refactor: read time through the psr-20 clock in notification, broadcasting, media and sse by @markshust in https://github.com/marko-php/marko/pull/271
* refactor: throw http exceptions from admin auth middleware by @markshust in https://github.com/marko-php/marko/pull/282
### Testing
* test: add an integration suite that boots a real app against postgres and redis by @markshust in https://github.com/marko-php/marko/pull/204
* test: use shared fakes in broadcasting and roadrunner tests by @markshust in https://github.com/marko-php/marko/pull/250
* test: run the real-driver suites in ci and turn the known-gap todos into tests by @markshust in https://github.com/marko-php/marko/pull/262
* test: make pest plugin and amphp sse server tests deterministic under parallel load by @markshust in https://github.com/marko-php/marko/pull/311
* test: run the mysql driver integration suite against mariadb 11.8 in ci by @markshust in https://github.com/marko-php/marko/pull/318
* test: fail the suite on notices, deprecations, risky tests and warnings by @markshust in https://github.com/marko-php/marko/pull/357
### CI
* ci(docs): deploy docs when docs-markdown content changes by @markshust in https://github.com/marko-php/marko/pull/156

## New Contributors
* @etienne-scherrer made their first contribution in https://github.com/marko-php/marko/pull/158


## [0.8.5] - 2026-07-26

### New Features
* feat: surface Claude Code multi-instance config-isolation tip on devai:install by @markshust in https://github.com/marko-php/marko/pull/143
* feat: add /release skill for version assessment and release execution by @markshust in https://github.com/marko-php/marko/pull/146
### Bug Fixes
* fix: support union-typed entity columns via explicit Column type by @TuVanDev in https://github.com/marko-php/marko/pull/145
### Documentation
* docs: correct module/plugin naming convention in skills by @markshust in https://github.com/marko-php/marko/pull/142
* docs: correct multi-instance MCP guidance to lead with per-project scoping by @markshust in https://github.com/marko-php/marko/pull/144
### CI
* ci: gate every PR on tests, lint, and static analysis by @markshust in https://github.com/marko-php/marko/pull/147

## New Contributors
* @TuVanDev made their first contribution in https://github.com/marko-php/marko/pull/145


## [0.8.4] - 2026-06-24

### New Features
* feat: make a fresh skeleton work with zero bootstrapping by @markshust in https://github.com/marko-php/marko/pull/139
* feat: self-refreshing mcp/lsp code index by @markshust in https://github.com/marko-php/marko/pull/141
### Bug Fixes
* fix: show devai:install prompt text and stream live progress by @markshust in https://github.com/marko-php/marko/pull/138
* fix: prevent devai:install composer hang on invisible prompt by @markshust in https://github.com/marko-php/marko/pull/140


## [0.8.3] - 2026-06-24

### Bug Fixes
* fix: remove orphaned devai bootstrap shim from skeleton src by @markshust in https://github.com/marko-php/marko/pull/137


## [0.8.2] - 2026-06-24

### New Features
* feat(devai): offer to install a docs search driver during devai:install by @markshust in https://github.com/marko-php/marko/pull/133
* feat: add marko/testing as a skeleton dev dependency by @markshust in https://github.com/marko-php/marko/pull/134
* feat: warm caches on install and add MCP handshake timeout by @markshust in https://github.com/marko-php/marko/pull/135
### Documentation
* docs: clarify discovery cache vs code index and when a reindex is needed by @markshust in https://github.com/marko-php/marko/pull/136
### CI
* ci: retry split-repo pushes on concurrent ref-lock by @markshust in https://github.com/marko-php/marko/pull/131
### Maintenance
* chore: remove deprecated marko/docs-vec driver in favor of docs-fts by @markshust in https://github.com/marko-php/marko/pull/132


## [0.8.1] - 2026-06-24

### New Features
* feat: tier 1 — close six critical/high security audit findings by @markshust in https://github.com/marko-php/marko/pull/116
* feat: tier 2 — fix ten high-severity correctness defects by @markshust in https://github.com/marko-php/marko/pull/117
* feat: tier 3 — fix twenty medium-severity defects by @markshust in https://github.com/marko-php/marko/pull/118
* feat: tier 4 — eliminate N+1 query loops on hot paths by @markshust in https://github.com/marko-php/marko/pull/119
* feat: tier 5 — harden twenty-four low-severity gaps by @markshust in https://github.com/marko-php/marko/pull/120
* feat: compiled discovery cache (+ recovered tier2 tokenizer prerequisite) by @markshust in https://github.com/marko-php/marko/pull/121
* feat: make devai guideline files marker-based and fully user-overridable by @markshust in https://github.com/marko-php/marko/pull/124
### Bug Fixes
* fix: ship a correct .gitignore to generated projects by @markshust in https://github.com/marko-php/marko/pull/123
* fix(marko-skills): derive scaffold vendor from project dir, never marko by @markshust in https://github.com/marko-php/marko/pull/126
* fix(docs-fts): sanitize natural-language queries into safe FTS5 expressions by @markshust in https://github.com/marko-php/marko/pull/127
* fix(docs-vec): make the hybrid driver buildable and runnable on stock PHP by @markshust in https://github.com/marko-php/marko/pull/130
### Documentation
* docs: catalog 0.8.0 packages in main README by @markshust in https://github.com/marko-php/marko/pull/110
* docs: document GitHub Actions version convention by @markshust in https://github.com/marko-php/marko/pull/113
* docs: add audit remediation implementation plans by @markshust in https://github.com/marko-php/marko/pull/114
* docs: fold remaining audit findings into remediation plans by @markshust in https://github.com/marko-php/marko/pull/115
* docs: document devai marker-based override model in agent docs by @markshust in https://github.com/marko-php/marko/pull/125
* docs: improve search_docs ranking for module-system and config queries by @markshust in https://github.com/marko-php/marko/pull/129
### CI
* ci: add README package catalog drift check by @markshust in https://github.com/marko-php/marko/pull/111
* ci: bump actions/checkout to v6 in readme drift check by @markshust in https://github.com/marko-php/marko/pull/112
### Maintenance
* chore: migrate hcf pipeline to agent frontmatter and prune stray docs by @markshust in https://github.com/marko-php/marko/pull/122


## [0.8.0] - 2026-06-03

### New Features
* feat: add marko/codeindexer (with interface subtraction) by @markshust in https://github.com/marko-php/marko/pull/97
* feat: add marko/claude-plugins by @markshust in https://github.com/marko-php/marko/pull/99
* feat: add marko/docs (documentation search contract) by @markshust in https://github.com/marko-php/marko/pull/100
* feat: add marko/docs-markdown (docs content as a module) by @markshust in https://github.com/marko-php/marko/pull/101
* feat: add marko/lsp by @markshust in https://github.com/marko-php/marko/pull/102
* feat: add marko/docs-fts + marko/docs-vec (docs search drivers) by @markshust in https://github.com/marko-php/marko/pull/103
* feat: add marko/mcp (PersistLastErrorPlugin + LastErrorTool dropped, Runtime/Contracts flattened) by @markshust in https://github.com/marko-php/marko/pull/104
* feat: add marko/devai (4 marker interfaces collapsed into single install()) by @markshust in https://github.com/marko-php/marko/pull/105
### Bug Fixes
* fix: raise memory_limit in composer test scripts by @markshust in https://github.com/marko-php/marko/pull/107
* fix: raise memory_limit in release.sh test invocation by @markshust in https://github.com/marko-php/marko/pull/108
* fix: raise memory_limit in IntegrationVerificationTest pest subprocesses by @markshust in https://github.com/marko-php/marko/pull/109
### Documentation
* docs: add marko/codeindexer reference page + fix README doc link by @markshust in https://github.com/marko-php/marko/pull/98
* docs: widen sidebar + fix Claude Code install method + clarify MCP verification by @markshust in https://github.com/marko-php/marko/pull/106
### Other Changes
* rename: rate-limiting → ratelimiter and dev-server → devserver by @markshust in https://github.com/marko-php/marko/pull/96


## [0.7.0] - 2026-05-27

### Breaking Changes
* feat: extract admin-panel templates into engine-specific sibling packages by @markshust in https://github.com/marko-php/marko/pull/94
### New Features
* feat(database): add selectRaw, whereRaw, and orderByRaw to QueryBuilderInterface by @michalbiarda in https://github.com/marko-php/marko/pull/78
* feat(core): allow packages to declare global middleware in module.php by @michalbiarda in https://github.com/marko-php/marko/pull/80
* feat(database-readwrite): add marko/database-readwrite package by @markshust in https://github.com/marko-php/marko/pull/86
* feat: add Twig template engine driver as sibling to Latte by @markshust in https://github.com/marko-php/marko/pull/88
* feat: centralize driver registries with known-drivers.php pattern by @markshust in https://github.com/marko-php/marko/pull/91
### Bug Fixes
* fix(docs): resolve expressive-code build warnings for latte and env by @markshust in https://github.com/marko-php/marko/pull/83
* fix: point split workflow at MARKO_BUILD_PAT secret by @markshust in https://github.com/marko-php/marko/pull/84
* fix: drop workflow-file PUT that 404s on freshly created split repos by @markshust in https://github.com/marko-php/marko/pull/87
* fix: harden 0.7.0 release (lint config, test fixes, dep refresh) by @markshust in https://github.com/marko-php/marko/pull/95
### Documentation
* docs: document boot-callback dialect override pattern for postgres-wire-compatible databases by @markshust in https://github.com/marko-php/marko/pull/85
### Refactoring
* refactor(view): align ViewInterface bindings with Marko's simple-binding preference by @markshust in https://github.com/marko-php/marko/pull/90
* refactor(view): drop mutual conflict; align with multi-driver pattern by @markshust in https://github.com/marko-php/marko/pull/92


## [0.6.1] - 2026-05-26

### Bug Fixes
* fix(database): use SchemaRegistry in DiffCommand and MigrateCommand for extender merge by @michalbiarda in https://github.com/marko-php/marko/pull/67
* fix(database-pgsql): normalise jsonb → json in introspector type map by @michalbiarda in https://github.com/marko-php/marko/pull/69
* fix(database-pgsql): JSON-encode array bindings before passing to PDO by @michalbiarda in https://github.com/marko-php/marko/pull/72
* fix(database): link entity extenders at boot so companions hydrate during HTTP requests by @michalbiarda in https://github.com/marko-php/marko/pull/74
* fix(database-mysql): JSON-encode array bindings before passing to PDO by @markshust in https://github.com/marko-php/marko/pull/82


## [0.6.0] - 2026-05-12

### New Features
* feat(page-cache): full-page HTTP cache with file driver, tag invalidation, and entity bridge by @michalbiarda in https://github.com/marko-php/marko/pull/58
* feat(routing): memoize RouteMatcher and share one instance with Router by @markshust in https://github.com/marko-php/marko/pull/62
* feat: extend existing entity tables via #[Table(extends:)] by @markshust in https://github.com/marko-php/marko/pull/64
### Bug Fixes
* fix(tests): align RepoManagementScriptsTest with batched gh repo list by @markshust in https://github.com/marko-php/marko/pull/60
* fix: auto-create missing split repos and cancel superseded runs by @markshust in https://github.com/marko-php/marko/pull/65
### Maintenance
* chore(release): batch split-repo lookup and auto-create from release.sh by @markshust in https://github.com/marko-php/marko/pull/56

## New Contributors
* @michalbiarda made their first contribution in https://github.com/marko-php/marko/pull/58


## [0.5.0] - 2026-05-01

### New Features
* feat: Add marko/inertia-react package by @ps-carvalho in https://github.com/marko-php/marko/pull/51
* feat: Add marko/inertia-vue package by @ps-carvalho in https://github.com/marko-php/marko/pull/52
* feat: Add marko/inertia-svelte package by @ps-carvalho in https://github.com/marko-php/marko/pull/53
### Bug Fixes
* fix(tests): eliminate uniqid() parallel-flake and PHP 8.5 setAccessible() deprecation by @markshust in https://github.com/marko-php/marko/pull/55
### Maintenance
* chore: sort root composer.json replace and autoload-dev alphabetically by @markshust in https://github.com/marko-php/marko/pull/54


## [0.4.2] - 2026-05-01

### Bug Fixes
* fix: harden release pipeline (deterministic changelog, self-healing Packagist) by @markshust in https://github.com/marko-php/marko/pull/50


## [0.4.1] - 2026-05-01

### Bug Fixes
* fix: push main before generating release notes by @markshust in https://github.com/marko-php/marko/pull/49


## [0.4.0] - 2026-05-01

### New Features
* feat: close database layer gaps for 1.0 by @markshust in https://github.com/marko-php/marko/pull/40
* feat: Add marko/vite package by @ps-carvalho in https://github.com/marko-php/marko/pull/42
* feat: add marko/debugbar package by @ps-carvalho in https://github.com/marko-php/marko/pull/43
* feat: Add marko/inertia package by @ps-carvalho in https://github.com/marko-php/marko/pull/47
### Documentation
* docs: use composer test for faster local test runs by @markshust in https://github.com/marko-php/marko/pull/38
* docs: document integration-destructive group and run it in release script by @markshust in https://github.com/marko-php/marko/pull/39
* docs: expand PR review process with package-PR checklist by @markshust in https://github.com/marko-php/marko/pull/46
### Refactoring
* refactor: preference discovery and class extraction logic by @iamlasse in https://github.com/marko-php/marko/pull/44
* refactor: offload plugin discovery to PluginDiscovery class by @iamlasse in https://github.com/marko-php/marko/pull/45
### Maintenance
* feat: add CHANGELOG.md with release-script automation by @markshust in https://github.com/marko-php/marko/pull/48

## New Contributors
* @ps-carvalho made their first contribution in https://github.com/marko-php/marko/pull/42
* @iamlasse made their first contribution in https://github.com/marko-php/marko/pull/44

## [0.3.1] - 2026-04-21

### Bug Fixes
- `save()` silently skipped update for entities inserted in the same request ([#37](https://github.com/marko-php/marko/pull/37))

### Documentation
- Fix database config examples to use flat format ([#33](https://github.com/marko-php/marko/pull/33))
- Add intro video to README after Why Marko section ([#34](https://github.com/marko-php/marko/pull/34))
- Fix code-standards violations across tutorials and guides ([#35](https://github.com/marko-php/marko/pull/35))

## [0.3.0] - 2026-04-15

### Breaking Changes
- Auto-convert camelCase property names to snake_case column names ([#30](https://github.com/marko-php/marko/pull/30))

### New Features
- Add `route:list` CLI command to `marko/routing` ([#25](https://github.com/marko-php/marko/pull/25))
- Add `doc-updater` to post-implementation pipeline ([#26](https://github.com/marko-php/marko/pull/26))
- Add ORM relationships, collections, and query specifications ([#28](https://github.com/marko-php/marko/pull/28))
- Allow overriding host for dev server up ([#11](https://github.com/marko-php/marko/pull/11))
- Optional TLS for database connections ([#6](https://github.com/marko-php/marko/pull/6))

### Bug Fixes
- Use DI container to instantiate layout components ([#29](https://github.com/marko-php/marko/pull/29))

### Documentation
- Add layout package to README, remove blog reference ([#23](https://github.com/marko-php/marko/pull/23))

## [0.2.0] - 2026-04-10

### New Features
- Add issue type to bug report and feature request templates ([#19](https://github.com/marko-php/marko/pull/19))
- Attribute-driven layout system ([#20](https://github.com/marko-php/marko/pull/20))

### Bug Fixes
- Issue template dropdown validation errors ([#16](https://github.com/marko-php/marko/pull/16))
- Restore package options to issue template dropdowns ([#22](https://github.com/marko-php/marko/pull/22))

### Refactoring
- Remove `marko/blog` package from framework ([#21](https://github.com/marko-php/marko/pull/21))

## [0.1.3] - 2026-04-06

### Bug Fixes
- Derive repo from git remote for `gh release create` ([#14](https://github.com/marko-php/marko/pull/14))
- Replace `PluginProxy` with generated interceptor classes ([#15](https://github.com/marko-php/marko/pull/15))

## [0.1.2] - 2026-04-05

### Breaking Changes
- Preload project autoloader in `bin` ([#10](https://github.com/marko-php/marko/pull/10))
- Add missing `QueryBuilderFactoryInterface` implementation in `marko/database-mysql` ([#7](https://github.com/marko-php/marko/pull/7))

### New Features
- Integrate plugin interception into container resolution ([#12](https://github.com/marko-php/marko/pull/12))

### Documentation
- Add PR review process guide ([#13](https://github.com/marko-php/marko/pull/13))

## [0.1.1] - 2026-04-05

### Maintenance
* fix(split): notify Packagist after tag push to prevent missed updates by @markshust in https://github.com/marko-php/marko/pull/2
* feat(release-workflow): add automated release workflow and contribution conventions by @markshust in https://github.com/marko-php/marko/pull/5

## [0.1.0] - 2026-03-30

Initial public-ready release. Improved first-application guide flow and clarity, added `marko open` command, and clarified `app/foo` directory creation.

## [0.0.2] - 2026-03-26

Standardized `NoDriverException` across all interface packages. Each interface package ships its own `NoDriverException` with a `DRIVER_PACKAGES` constant listing known implementations; the container detects and throws these specific exceptions instead of the generic `BindingException`.

## [0.0.1] - 2026-03-25

First tagged release. Established `integration-destructive` test group with `--parallel` execution to prevent OOM, and configured the release script to exclude that group during normal test runs.
