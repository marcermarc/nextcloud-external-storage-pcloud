# External Storage pCloud

A Nextcloud 35 external-storage backend for pCloud, using the bundled official pCloud PHP SDK.

## Requirements

- Nextcloud 35
- PHP 8.3–8.5 (the Nextcloud 35-supported PHP range; PHP 8.5 is supported)
- The `files_external` app enabled
- A pCloud OAuth access token and the region where the account is hosted

## Install and configure

1. Install this app in `custom_apps/externalstoragepcloud`. Install PHP dependencies from inside the app directory (`composer install --no-dev -a`) and enable it:
   ```sh
   php occ app:enable files_external
   php occ app:enable externalstoragepcloud
   ```
2. As an administrator, open **Administration settings → External storage**.
3. Add a **pCloud** mount and provide the pCloud access token. Select region `1` for US or `2` for EU. Optionally set a folder ID to mount a subfolder; `0` mounts the account root.
4. Save and check the mount status.

Get an OAuth access token via a pCloud application configured at <https://docs.pcloud.com/>. Keep the token secret: Nextcloud stores it as a password field. This app currently does not provide an interactive OAuth authorization flow or refresh tokens; a revoked/expired token must be replaced in the mount configuration.

The storage supports directory listing, download, upload/overwrite, append, create, rename (within the same directory), delete, and recursive folder deletion. pCloud quota is not exposed by the SDK's storage operations, so available space is reported as unknown.

The bundled SDK is kept in `lib/ThirdParty/pcloud-sdk` so the app can be packaged and installed independently; pCloud SDK licenses are included in that directory.

## Development tests

PHP and the Nextcloud 35 OCP dependencies can be checked without installing PHP locally:

```sh
docker run --rm -v "$PWD:/app" -w /app php:8.5-cli sh -lc \
  'apt-get update -qq && apt-get install -y -qq unzip git >/dev/null && \
   curl -fsSL https://getcomposer.org/installer | php -- --install-dir=/tmp --filename=composer && \
   php /tmp/composer install --no-interaction --prefer-dist --no-progress && \
      php /tmp/composer run test:unit'
```
