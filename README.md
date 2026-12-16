# External Storage pCloud

A Nextcloud 35 external-storage backend for pCloud, using the bundled official pCloud PHP SDK. The app has no standalone page or frontend; configure its mounts in **Administration settings → External storage**. Since 0.1.3 the app also provides an interactive pCloud OAuth sign-in flow (see below).

## Requirements

- Nextcloud 35
- PHP 8.3–8.5 (the Nextcloud 35-supported PHP range; PHP 8.5 is supported)
- The `files_external` app enabled
- A pCloud OAuth access token and the region where the account is hosted

## Install and configure

1. Install this app in `custom_apps/externalstoragepcloud`, then enable it. The pCloud SDK is bundled; no Composer install is required:
   ```sh
   php occ app:enable files_external
   php occ app:enable externalstoragepcloud
   ```
2. As an administrator, open **Administration settings → External storage**.
3. Add a **pCloud** mount and provide the pCloud access token. Select region `1` for US or `2` for EU. Optionally set a folder ID to mount a subfolder; `0` mounts the account root.
4. Save and check the mount status.

## Connecting a pCloud account (OAuth)

The app includes a complete OAuth 2.0 authorization-code flow for connecting a pCloud account:

1. Create a pCloud application at <https://my.pcloud.com/appliances/register> and note its **Client ID** and **Client Secret**.
2. In the pCloud developer app, register this exact redirect URI (shown on the Nextcloud settings page below the credentials form): `<your-nextcloud>/apps/externalstoragepcloud/oauth/callback`.
3. In Nextcloud, open **Administration settings → External storage** and enter the pCloud Client ID and Client Secret, then save. The secret is stored as a sensitive value in the app configuration.
4. Click **Connect pCloud account** on the same page. This starts the interactive flow: a random `state` parameter is generated and stored server-side, then you are redirected to pCloud to authorize the app.
5. After authorization, pCloud redirects back to the callback URL, where the state parameter is validated (constant-time comparison) before the authorization code is exchanged for an access token via the pCloud API. The token and region are stored in the app configuration and shown as **Connected** on the settings page.

The OAuth callback validates the `state` parameter and the returned authorization code and region before completing the connection. There is no automatic refresh-token handling: a revoked or expired access token must be replaced by repeating the connection flow.

### Using a manually obtained token

Alternatively, you can paste an access token you obtained yourself into a pCloud mount (Administration settings → External storage) and select region `1` (US) or `2` (EU).

The storage supports directory listing, download, upload/overwrite, append, create, rename (within the same directory), delete, and recursive folder deletion. pCloud quota is not exposed by the SDK's storage operations, so available space is reported as unknown.

The official pCloud SDK is bundled in `lib/ThirdParty/pcloud-sdk`, so the app can be installed and used without a separate Composer install.

## PHP checks

PHP syntax and composer metadata can be checked without installing PHP locally:

```sh
docker run --rm -v "$PWD:/app" -w /app php:8.5-cli sh -lc \
  'find appinfo lib tests -name "*.php" -print0 | xargs -0 -n1 php -l'
```
