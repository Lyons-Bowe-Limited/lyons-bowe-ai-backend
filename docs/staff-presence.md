# Authenticated dashboard presence

`StaffUserResource.is_active_now` means an active, verified staff account has
at least one authenticated dashboard WebSocket subscription (or is within the
short reconnect grace period). Login alone does not establish a connection.
There is no interaction timeout: an idle connected dashboard remains active.
`last_active_at` is separate historical activity, updated on login and existing
meaningful actions. Polling, socket traffic and logout do not refresh or clear it.

## Dashboard integration

Use the existing Reverb/Echo configuration and Bearer-token authorizer at
`POST /api/staff/broadcasting/auth`. After login, subscribe in every dashboard
connection:

```js
echo.private(`staff-presence.${staff.id}`);
```

The wire channel is `private-staff-presence.<staff ID>`. Authorization only
signs the current staff member's channel. A signature alone does not mark the
account active: Reverb must accept the subscription. No new HTTP endpoint or
client heartbeat is required.

Team managers with the existing `team.view` permission may also subscribe:

```js
echo.private('staff-presence-managers')
  .listen('.staff.presence.changed', ({ staff_id, is_active_now }) => {
    // Apply the boolean to the matching staff row.
  });
```

Fetch the staff list for initial state and after reconnect; events report
transitions, not a replay or snapshot. Each event contains only `staff_id` and
a JSON boolean `is_active_now`. Leave channels and disconnect on logout or
account switch. The existing staff notification channel and notification system
are unchanged.

## Connection lifecycle and operations

Reverb's server event loop checks subscriptions every 5 seconds, using the live
connection registry and existing Reverb ping/pong pruning. Successful signed
subscriptions bind a socket to its authenticated Sanctum token. Connected
sockets renew a 20-second server lease; this is a connection health check, not
user interaction. The API and Reverb must use the same persistent Laravel cache
store/prefix (the existing database cache supports locks). Do not use `array`
or `null` cache in deployment. Multiple Reverb nodes require shared cache and
the existing Reverb scaling/pubsub configuration.

Closing/unsubscribing the last connection starts a 15-second grace period,
observed on the next monitor tick. Reconnecting within it avoids an offline
transition. Network failures are first detected by Reverb's existing heartbeat
and pruning, then receive the grace period. If a Reverb process dies, its leases
expire within 20 seconds without further writes; another running node or the
restarted server publishes the transition. No worker or scheduler is needed.

Logout invalidates that token's sockets immediately for API presence, with no
grace. Other tokens/devices remain active. Revoked/expired tokens and inactive
or unverified accounts cannot sustain presence. The monitor terminates revoked
subscriptions and rechecks managers' `team.view` permission before broadcasting.
Status events are emitted inside Reverb, including its configured scaling
transport, avoiding synchronous HTTP requests into the same event loop.

Deploy the backend and restart Reverb (`php artisan reverb:restart`) to load the
monitor. Deploy the dashboard subscriptions above for presence to be recorded.
No migration, new dependency, notification changes or new endpoint is required.
