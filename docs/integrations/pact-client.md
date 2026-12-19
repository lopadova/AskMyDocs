# AskMyDocs PACT Client

AskMyDocs uses the published PACT Laravel and Core packages v0.3.1 and the Core 0.2.0 wire protocol. The master connects by domain through `/.well-known/pact` and public OAuth registration. The client and master must use the same PACT prefix, by default `/pact`.

## Install

Use the existing Laravel authentication and application key. Keep the database, `storage/app/pact`, and the Passport key pair in `storage/oauth-*.key` across releases. The host OAuth service uses its own `oauth_*` tables. The native PACT client uses Passport tables with the `pact_passport_` prefix.

```sh
composer install
php artisan config:clear
php artisan pact:install --role=client --no-interaction
php artisan migrate --path=database/migrations/2026_11_21_000001_create_pact_client_subjects.php --force
php artisan migrate --path=vendor/laravel/passport/database/migrations --force
php artisan config:cache
php artisan route:cache
php artisan pact:work --once
php artisan pact:doctor
```

Run the Passport migration path explicitly because the installer detects the host's existing OAuth table names. The command uses the configured Passport connection and records completed migrations.

Use HTTPS and an `APP_URL` that matches the site. On the first Herd install, pass one `--allow-local-host` per local peer on both sites. The SDK requires these entries for local addresses even over HTTPS. For an existing local installation, add only the required Herd hostnames to `local_hosts` in `storage/app/pact/installation.json`, then rebuild the caches and restart `pact:work`. Local peer entries belong in the local installation only.

Start the PACT protocol worker under the process supervisor.

```sh
php artisan pact:work --no-interaction
```

This worker processes the PACT outbox. With an asynchronous `QUEUE_CONNECTION`, it sends PACT handler jobs to `AGENT_QUEUE`, the queue already served by AskMyDocs chat workers. With `sync`, the PACT worker calls the handler directly. On Herd, `./ops/launchd/install-local.sh --pact-only` installs the protocol worker.

Use `PACT_QUEUE_CONNECTION` or `PACT_QUEUE` only to override this routing for the PACT handler. Rebuild the config cache and restart the workers after changing these settings.

## Laravel Cloud

The existing `pact:work` process receives PACT tasks. New agent runs use the same queues as AskMyDocs chat on `QUEUE_CONNECTION`. When the session and research workers are available, `AGENT_SESSION_QUEUE` handles the conversation and `AGENT_QUEUE` handles research. With the serial chat path, `AGENT_QUEUE` handles the entire turn. If AskMyDocs chat uses Managed Queues, PACT uses them as well.

During Cloud setup, attach a private S3 disk with read, list and write access. AskMyDocs uses `pact-state` if configured, otherwise the private default S3 disk or the sole private S3 disk. `PACT_STATE_DISK` selects a different disk when needed. The object key defaults to `askmydocs/pact/<environment-host>/installation.v1.enc`. Keep `PACT_STATE_OBJECT` if the environment already uses a custom key. For an external bucket, the `pact-state` disk reads `PACT_STATE_S3_*` from `.env.example`.

Use `bash scripts/deploy/laravel-cloud-develop.sh` as the `develop` Deploy Command and `bash scripts/deploy/laravel-cloud.sh` as the production Deploy Command. The first deploy creates the client identity and saves a verified bundle encrypted with `APP_KEY` before running migrations. It uses the existing installation files if present. Each later deploy restores the same bundle and applies pending PACT and isolated Passport migrations. The bundle includes Passport keys stored as files. When supplied through environment variables, use the same Passport pair on every replica.

Keep the same `APP_KEY`, HTTPS origin, disk and object across deploys. Web and workers restore before Laravel registers PACT routes. Composer package discovery and cache builds can run before the first deploy, keeping key material out of the release image. An unavailable or conflicting bundle stops startup. If the PACT schema already exists and both the local installation and S3 bundle are missing, the deploy reports the missing identity so it can be recovered without breaking existing links. [Laravel Cloud deploy commands](https://laravel.com/cloud/docs/environments#deploy-commands)

### Adopt the database store with PACT 0.3.2

Once Composer can resolve `pact-protocol/core` and `pact-protocol/laravel` at 0.3.2 from the configured repositories, update both packages and the lockfile. The database store is opt-in. Set `PACT_STATE_STORE=database` persistently for the Laravel Cloud environment so the build, deploy, web and workers share the setting. Keep the existing S3 restore enabled, the original `APP_KEY`, the persistent application database and the existing Passport configuration.

On the first upgrade, let one deploy run the usual PACT preparation and application migrations. The deploy restores the verified S3 bundle before calling `php artisan pact:install --no-interaction`. The SDK reuses the recorded identity, encrypts it with the existing PACT and file-based Passport keys in the application database, applies its migrations and invalidates its route cache. The deploy still runs the isolated Passport migration path. Confirm the installer reports that the state is encrypted in the application database.

With web and worker replicas on the new release, run `php artisan pact:doctor`. Reuse an existing connection to check the authenticated master roster and complete a task under its active contract. On a chat connection, send a project-scoped search and verify that the answer includes its sources. Keep the S3 restore active until that continuity check passes. A later switch away from S3 also needs to retain the PACT and isolated Passport migration step currently run by `pact-client:deploy`.

## Connect and test

From the master's **Collega agente** form enter `askmydocsdev.test` for local Herd testing. Sign in on AskMyDocs, choose a project, approve the two directions, then return to the master to select a team. The master worker activates the connection. Changing account or active tenant before approval requires fresh consent.

For a connection-only test, set `PACT_CLIENT_DIAGNOSTIC=true` before connecting, refresh the config cache, and restart the PACT worker. The built-in contract returns a ping without invoking the agent. Remove the setting to expose `pact.agent.chat.v1`, refresh the cache and reconnect to refresh the master’s agent card.

The chat contract sends a question to the existing AskMyDocs agent. It can search the project's knowledge base and consult authorized HTTP GET/HEAD routes, Freshdesk reads and MCP connector tools classified as read-only and idempotent. The worker returns the answer and sources, can ask for a clarification or budget confirmation, and checks the current authorization before work and result delivery. Conversation access through the PACT reader remains denied by default.

### Progressive research

`GetTask` includes recent research updates while the task is working. The response includes the extension `https://askmydocs.ai/pact/research/v1` under task `metadata`. It contains `progress` (`total`, `running`, `completed`, `failed`) and ordered `updates`. Each result can include the source, citations and approved structured fields. Send the `AskMyDocs-Research-After: 0` header to read from the beginning. Pass the returned `cursor` as the next header value to receive only newer updates. When `has_more` is true, fetch the next page immediately. The standard task status and final artifact are available as before.

To ask another question in the same AskMyDocs conversation, send a new `SendMessage` with its own idempotency key and put `{"previous_task_id": "<prior PACT task ID>"}` under the same extension in `message.metadata`. The earlier task can still be working. Each task exposes its own updates and keeps its own lifecycle. Both tasks must belong to the same active connection. The session and research queues described above let a new question be processed while research is running.

To revoke a connection, run `php artisan pact:disconnect CONNECTION_ID --user=PACT_SUBJECT_ID`. Use the subject stored as `pact_connections.user_id`, which identifies the authorized AskMyDocs user and project in `pact_client_subjects`. The PACT worker sends the revocation to the master.
