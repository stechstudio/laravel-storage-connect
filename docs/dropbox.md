# Dropbox

If you want to use Dropbox as a storage provider option go through these steps to create a Dropbox App and configure it in your application.

## Create your Dropbox app

 1. Login to your Dropbox account, head over to the My apps page, and create a new app
 2. Choose the Dropbox API (not the Business API)
 3. Select "App folder" as the access
 4. Give your app a name
 
## Register your redirect URIs

Dropbox requires you to pre-register the exact URI used to redirect back to your app. You will need to register the redirect URI for each environment (development, production, etc).

This package uses `/storage-connect/callback/dropbox` as the path for the Dropbox redirect URI.

## Copy your credentials

Copy the App key and the App secret, store them as `DROPBOX_KEY` and `DROPBOX_SECRET` in your .env file, respectively.

## Access tokens and refresh

Dropbox stopped issuing long-lived access tokens in September 2021. This package requests **offline access** during authorization (`token_access_type=offline`), so the stored token includes a `refresh_token` alongside the short-lived (~4 hour) `access_token`. Expired access tokens are refreshed automatically — proactively when the expiration is known, or reactively on a 401 — and the refreshed token is persisted back to the `CloudStorage` record.

Connections authorized before September 2021 hold legacy long-lived tokens and keep working as-is until Dropbox revokes them. Re-authorizing such a connection upgrades it to a refreshable token.