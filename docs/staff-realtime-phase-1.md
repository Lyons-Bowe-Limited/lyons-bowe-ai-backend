# Staff realtime infrastructure — Phase 1

This document describes the original infrastructure. [Staff presence](staff-presence.md)
extends authorization with dedicated dashboard presence and manager channels,
adds status events, and revalidates those subscriptions during the connection lifecycle.

Implemented on `develop` using PHP 8.3.22, Laravel 13.33.0 and Reverb 1.14.0
(`^1.14`). Reverb supports Illuminate 12/13 and PHP 8.2+, compatible with this
project's PHP ^8.3 requirement.

## Scope and existing infrastructure

Staff notifications remain database records created transactionally by
`InternalEnquiryService`. Assignment, My Work, notification listing, unread
counts and read updates are unchanged. This phase adds no assignment events,
email notifications, Web Push or frontend components.

The existing queue defaults to `database` with `after_commit=false`; this is
unchanged. Reverb is a separate long-running server, not a queue worker.
Authorization is synchronous. Future queued broadcasts will require workers
and explicit after-commit dispatch so rolled-back changes cannot be published.
This phase emits no events.

## Authorization contract

`POST /api/staff/broadcasting/auth`

Send the existing staff Bearer token, `Accept: application/json`, and:

```json
{"socket_id":"123.456","channel_name":"private-staff.42"}
```

The channel definition is `staff.{staffId}`. Echo adds `private-` on the wire.
Use the staff ID from `/api/staff/auth/me`, not a client-facing account ID.

The route reuses `auth:staff_sanctum` and `staff.active`. Its channel callback
also checks StaffUser identity, active status, verified email and exact
ownership. Super Admin has no bypass. Client tokens are rejected even if their
numeric account ID matches. Only this POST route is registered; there is no
default `/broadcasting/auth` or `/api/broadcasting/auth` endpoint.

Responses: 200 with a Pusher-compatible `auth` signature; 401 for missing/invalid
or client tokens; 403 for inactive/unverified accounts or forbidden channels;
422 for malformed input; 503 for missing Reverb credentials. Existing inactive
account middleware still revokes the presented token. Authorization always uses
the Reverb connection even when event delivery is disabled with
`BROADCAST_CONNECTION=log` or `null`.

An authorization signature grants a subscription for the current socket.
Deactivation rejects future authorization but does not disconnect an already
subscribed socket. Immediate disconnection of existing sockets must be addressed
before introducing sensitive broadcasts.

## Environment configuration

Generate different app IDs, keys and secrets for local, staging and production.
Store these in each server's private `.env` or secret manager. Do not commit
credentials, copy staging secrets to production or expose secrets via Vite.

| Variable | Local | Staging | Production |
| --- | --- | --- | --- |
| `APP_ENV` | `local` | `staging` | `production` |
| `BROADCAST_CONNECTION` | `reverb` | `reverb` | `reverb` |
| `REVERB_APP_ID` | local ID | distinct staging ID | distinct production ID |
| `REVERB_APP_KEY` | local key | distinct staging key | distinct production key |
| `REVERB_APP_SECRET` | local secret | distinct staging secret | distinct production secret |
| `REVERB_HOST` | `localhost` | `staging-realtime.lyonsbowe.ai` | `realtime.lyonsbowe.ai` |
| `REVERB_PORT` | `8080` | `443` | `443` |
| `REVERB_SCHEME` | `http` | `https` | `https` |
| `REVERB_SERVER_HOST` | `127.0.0.1` | `127.0.0.1` | `127.0.0.1` |
| `REVERB_SERVER_PORT` | `8080` | `8080` | `8080` |
| Browser origin | `http://localhost:3000` | `https://staging-team.lyonsbowe.ai` | `https://team.lyonsbowe.ai` |

`REVERB_HOST/PORT/SCHEME` describe the public service used by Laravel's
broadcaster. `REVERB_SERVER_HOST/PORT` describe the internal listener. Do not
expose the internal port publicly. Scaling stays disabled; Redis is not required.

`StaffRealtimeOrigins` selects the explicit origin by `APP_ENV`; unknown
environments have no staff origins. Reverb has no wildcard origins. API CORS
adds the current staff origin to the existing client allowlist without changing
client authentication or Victoria traffic. Existing `FRONTEND_URL` and
`CORS_ALLOWED_ORIGINS` still control additional API origins: use explicit values,
never `*`, on deployed environments.

Reverb 1.14 compares origin **hostnames**, ignoring scheme and port. Its config
uses `localhost`, `staging-team.lyonsbowe.ai` or `team.lyonsbowe.ai`, while API CORS
uses full origins. The Nginx example enforces exact WebSocket browser origins.

If staging and production share a host, give them separate application
directories, listener ports, Supervisor names, credentials and cache stores or
prefixes. The examples assume separate servers. Laravel and Reverb must load
matching credentials within each environment.

## Local setup

1. Run `composer install` with PHP 8.3 or a compatible later version.
2. Keep existing database settings and set the local values above. The existing
   `.env.example` defaults to staging, so explicitly set `APP_ENV=local` locally.
3. Generate an ID, key and secret privately. For each value, for example run
   `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. A fresh Laravel install
   also needs `php artisan key:generate`.
4. Run `php artisan config:clear`.
5. Start the API: `php artisan serve --host=127.0.0.1 --port=8000`.
6. In another terminal run `php artisan reverb:start`. Add `--debug` only for
   local diagnosis because it may print connection/event data.
7. Log in as active, verified staff and authorize that account's own channel.

`php artisan route:list --path=broadcasting -v` must show only
`POST api/staff/broadcasting/auth`. No notifications arrive over the socket yet:
Phase 1 deliberately dispatches no events.

## Nginx and SSL

Operations must provision DNS and trusted certificates for each WebSocket
hostname. This implementation does not execute remote changes or modify DNS.
HTTPS staff pages require `wss://`; browsers reject mixed-content `ws://`.

Terminate TLS at Nginx and proxy to the loopback Reverb listener. Put the maps in
the Nginx `http` context, once per host:

```nginx
map $http_upgrade $reverb_connection {
    default upgrade;
    '' close;
}

# Production must use https://team.lyonsbowe.ai instead.
map $http_origin $reverb_origin_allowed {
    default 0;
    "https://staging-team.lyonsbowe.ai" 1;
}
```

Staging virtual host:

```nginx
server {
    listen 443 ssl;
    server_name staging-realtime.lyonsbowe.ai;
    ssl_certificate /etc/letsencrypt/live/staging-realtime.lyonsbowe.ai/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/staging-realtime.lyonsbowe.ai/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    location /app/ {
        if ($reverb_origin_allowed = 0) { return 403; }
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $reverb_connection;
        proxy_set_header Origin $http_origin;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 600s;
        proxy_send_timeout 600s;
        proxy_buffering off;
    }

    # Signed publishing API; Laravel does not send a browser Origin header.
    location /apps/ {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location / { return 404; }
}
```

For production change the hostname, certificate paths and exact allowed origin.
Keep `/api/staff/broadcasting/auth` on the existing API hostname, not Reverb.
Validate with `sudo nginx -t` before an operator reloads Nginx. Verify trusted
certificates, upgrade response 101, rejected foreign origins and environment key
isolation. Never disable TLS verification.

## Supervisor and process lifecycle

Example `/etc/supervisor/conf.d/lyons-bowe-reverb.conf`; adjust PHP path, OS user,
application path and log permissions for the server:

```ini
[program:lyons-bowe-reverb]
directory=/var/www/lyons-bowe-ai-backend
command=/usr/bin/php /var/www/lyons-bowe-ai-backend/artisan reverb:start
user=www-data
autostart=true
autorestart=true
stopsignal=TERM
stopasgroup=true
killasgroup=true
stopwaitsecs=60
redirect_stderr=true
stdout_logfile=/var/log/supervisor/lyons-bowe-reverb.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
```

Operators install Supervisor, then run `sudo supervisorctl reread`,
`sudo supervisorctl update` and `sudo supervisorctl status lyons-bowe-reverb`.
The process user needs `.env` read access and storage/cache access. Configure
appropriate file descriptor limits for expected load; the default stream event
loop is intended for modest connection counts.

Startup: `php artisan reverb:start`. Graceful restart:
`php artisan reverb:restart`; Supervisor restarts the exiting process.
Restart signalling uses Laravel's cache, so the deploy CLI and Reverb must share
the same store/prefix and permissions. Database-backed cache/queues need their
migrated tables. If changing cache store/prefix, use
`sudo supervisorctl restart lyons-bowe-reverb` so the old process cannot miss
the signal. Restarting PHP-FPM alone does not restart Reverb.

## Deployment pipeline integration

The existing `.github/workflows/deploy.yml` deploys `develop` to staging and
`main` to production over SSH, installs locked dependencies, rebuilds caches,
migrates and restarts PHP-FPM. Both deployment steps now optionally call
`php artisan reverb:restart` after the config/route caches and migrations.

Before enabling this integration, operators must:

- Provision the environment-specific `.env` credentials and settings above.
- Configure DNS, TLS, Nginx, firewall rules and Supervisor.
- Start Reverb with Supervisor and verify shared cache access.
- Set repository Actions variable `STAGING_REVERB_ENABLED=true` for staging and,
  independently, `PROD_REVERB_ENABLED=true` for production.

Unset/false flags preserve current deployment behavior. These are non-secret
enablement flags; credentials stay on the corresponding server. No deployment
or remote restart was executed during implementation. This phase needs no queue
restart; future queued broadcasting deployments should also use
`php artisan queue:restart` or the existing equivalent worker lifecycle.

After deployment verify the single cached route, staff own-channel authorization,
cross-staff/client rejection and WebSocket connectivity with the matching key.

## Vue connection requirements (future work)

The Vue app will need `laravel-echo` and `pusher-js` with the `reverb` broadcaster.
Provide the public key and WebSocket location using `VITE_REVERB_APP_KEY`,
`VITE_REVERB_HOST`, `VITE_REVERB_PORT` and `VITE_REVERB_SCHEME`. Configure
`wsHost`, `wsPort`, `wssPort`, `forceTLS` and `ws`/`wss` enabled transports for
the environment. No frontend dependencies/components were added here.

Use custom authorization endpoint
`<API_BASE_URL>/api/staff/broadcasting/auth`, with
`Authorization: Bearer <staff access_token>` and `Accept: application/json`.
The existing API uses token authentication, not cross-origin cookie credentials.
A future custom Echo authorizer can use the existing authenticated API client
to pick up token refresh.

Subscribe with `echo.private('staff.' + staff.id)` using the authenticated staff
ID. Do not add `private-` to the Echo argument. Leave the channel and disconnect
on logout/account changes; never retain another staff member's token. Only the
public app key belongs in the browser, never `REVERB_APP_SECRET` or server `.env`.
Frontend builds must match their environment's public key and WebSocket host.

HTTP notification endpoints remain the source of read/unread state. Event names
and notification listeners are deferred to later phases.

## Verification and references

Feature tests use actual Sanctum tokens and locally computed auth signatures
with fixture credentials; they require no running socket server. Run
`php artisan test --filter=StaffBroadcastAuthorizationTest`, then
`php artisan test` for full regression coverage.

- [Laravel 13 broadcasting](https://laravel.com/docs/13.x/broadcasting)
- [Reverb configuration and operations](https://laravel.com/docs/13.x/reverb)
