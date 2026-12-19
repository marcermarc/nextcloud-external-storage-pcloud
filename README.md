# External Storage pCloud

Version 0.6.0 integrates pCloud with Nextcloud 35 and the built-in files_external app. PHP 8.3–8.5 is supported. Runtime classes load through Nextcloud. No Composer installation is required on the server.

## Install

Extract the release archive into custom_apps so the app is in custom_apps/externalstoragepcloud. From a Git checkout run `make appstore` first and use `build/artifacts/externalstoragepcloud.tar.gz`. Run the following commands as the Nextcloud web user.

```sh
php occ app:enable files_external
php occ app:enable externalstoragepcloud
```

Open **Administration settings → External storage**. Choose either a saved pCloud account or **pCloud (manual token)**. Test the mount before using it. An empty folder ID or 0 selects the whole account. A positive integer selects a specific folder. Values such as negative IDs, text or leading zeros are rejected.

## Shared OAuth through Cloudflare Workers Free

Follow the [German GitHub deployment guide](oauth-service/README.md#2-worker-direkt-mit-github-verbinden) for a new or existing Worker. Connect Cloudflare Workers Builds directly to the GitHub repository. Use production branch `main`, root directory `/oauth-service/`, build command `npm test` and deploy command `npm run deploy`. Set the [two runtime secrets in Cloudflare](oauth-service/README.md#3-laufzeit-secrets-in-cloudflare-hinterlegen). GitHub Actions only tests the Worker. Install the Nextcloud app separately.

Upgrade both components to 0.6.0 together. In-progress 0.5.0 logins must be restarted. Existing mounts retain their credentials.

1. Deploy the optional Worker with `PCLOUD_CLIENT_ID` and `PCLOUD_CLIENT_SECRET`. Register only `https://your-worker.example/callback` for this flow in pCloud. No list of Nextcloud callbacks is needed.
2. On each instance, save `https://your-worker.example` under **pCloud connections → OAuth Worker URL**. Choose **Connect pCloud account**.
3. Open the pairing link in the same browser. Check the displayed Nextcloud origin, enter your own eight-character code, confirm the request and authorize in pCloud. Never use a code someone else sent you. Return to the Nextcloud tab within five minutes to finish automatically.
4. Select the verified account in the external storage list. Reconnecting uses the configured Worker. Clear and save the URL to return to direct OAuth.

The Worker accepts requests from any instance. The pairing link sends the browser origin (scheme, host and port) to the Worker. It does not need inbound access to Nextcloud. Use HTTPS and a trusted Worker. The Worker is trusted with authorization codes and new bearer tokens during exchange. Existing tokens, account checks and file transfers remain between Nextcloud and pCloud. A Worker outage prevents new logins through the Worker. Manual tokens and existing mounts continue to work.

## Direct OAuth

1. Register an application at [pCloud](https://my.pcloud.com/appliances/register). Copy the exact callback URL displayed under **pCloud connections** into the pCloud application settings.
2. Enter the Client ID and secret, then save them. Leaving the secret blank retains it for the same Client ID.
3. Choose **Connect pCloud account** and authorize the application. Start and finish in the same administrator session within ten minutes.
4. Choose the resulting **pCloud · account (region)** entry from the external storage list. Set the mount name, folder ID and applicable users or groups. No token needs to be copied.

Repeat for additional accounts. Only system mounts can use these connections. Anyone assigned to a system mount acts with that pCloud account's permissions inside the selected folder. Use Nextcloud's read-only mount option when appropriate.

**Test connection** verifies account access. The mount check also queries the configured folder. **Reconnect** renews the token for the same pCloud user and region without changing its storage ID. **Disconnect** deletes local credentials and disables dependent mounts. Authorize the same account again to restore them. Revoke authorization separately in pCloud if needed. No automatic token refresh is performed.

## Upgrading from 0.1.x

Existing manual mounts keep their token-based storage IDs. Select **Verify and import previous connection** to import the old application-wide OAuth token after a successful profile check. This leaves manual mounts untouched. Creating a saved-account mount alongside a manual mount creates a separate Nextcloud storage identity. Review existing shares and caches before switching.

Manual mounts need an access token and region (1 for US, 2 for EU, default US). They do not inherit an administrator's connection. Replacing a manual token changes the storage ID.

## Storage behavior

- Listings use a per-mount index cleared after changes. Remote changes are visible on the next fresh listing. Set the Nextcloud external change check policy to match the desired scan behavior.
- Files and folders can move between directories in the same mount. A file can replace another file. Existing folders are never replaced. Incoming share permissions are applied separately for reading, creating, modifying and deleting.
- Transfers use the Nextcloud HTTP client. Downloads and staged writes need free server temporary space for the file. The upload uses [pCloud uploadfile](https://docs.pcloud.com/methods/file/uploadfile.html) with nopartial and checks returned metadata. Uploads are not resumable. A timeout after a remote commit can leave the result uncertain. Check the remote copy before retrying.
- The free-space value uses the account quota, not an individual folder quota. Updating modification times via touch is unsupported. Exclusive creation checks the current listing and cannot prevent a simultaneous write from another pCloud client.

## Tests

Use a disposable Nextcloud installation. Tests write temporary account configuration. No real credentials or online pCloud access are needed.

```sh
# Requires Docker, make, rsync, tar and a verified PHPUnit 13 PHAR
bash tests/docker.sh /path/to/phpunit-13.phar
```

This builds the archive, installs it in an isolated Nextcloud 35 container with SQLite, runs PHPUnit and tests pairing with local HTTPS fixtures before stopping the container. The test-only certificate and local address policy stay in this disposable container. For Worker tests use `npm ci`, `npm test` and `npm run check` inside `oauth-service` with Node 24 and system CA certificates. The Worker tests use Miniflare and simulated pCloud responses.

PHP syntax checks are available through `composer run lint`. Static analysis uses `composer install`, `composer install --working-dir=vendor-bin/psalm` and `composer run psalm`.
