# Self-service remote ("My PC")

Staff open `/my` on a public address behind Cloudflare Access and connect, unattended, to the
devices IT assigned to them, in the built-in web client. Nobody has to be at the device.
Off by default.

## How it works

1. Cloudflare Access signs the person in (with your IdP and MFA) and adds a signed token,
   `Cf-Access-Jwt-Assertion`, to every request it lets through.
2. CortenDesk verifies that token on **every** `/my` request: RS256 signature against the team's
   keys (`https://<team>.cloudflareaccess.com/cdn-cgi/access/certs`, cached, refetched on an unknown
   key id at most every 30 s), `iss`, `aud`, `exp` (required), `nbf`/`iat`, and an `email` claim.
   The `Cf-Access-Authenticated-User-Email` header and the `CF_Authorization` cookie are never used.
   Anything that does not verify, or a missing setting, is refused (403). No console account,
   session or cookie is created.
   The person's **Entra object ID** is what owners are matched on, never the email text (the same
   person may sign in with their mail, `first.last@...`, and be known to IT by their UPN, `first@...`).
   Add `oid` to the Access identity provider's **OIDC claims**: Access then puts it in the token's
   `custom` claims (best effort), and otherwise CortenDesk asks the team's
   `/cdn-cgi/access/get-identity` server-side with the same verified token (cached up to 10 minutes,
   must name the same email). No object ID: refused, `missing_oid` (403), audited. `/my` never calls
   Microsoft Graph.
3. `GET /my` lists the devices that have that object ID among their **owners** (a device may have
   several, a person several devices) **and** whose **remote access** is on. One device connects at once; several show a list with online/offline; none shows
   "No PC assigned, contact IT".
4. `POST /my/start` opens a session (like a share link's viewer, never shown or reusable): one per
   device. If another owner is connected, the device shows "In use by <email>" and start is refused
   (409 `in_use`); the same person connecting again replaces their own session. At most `CORTENDESK_SELF_SERVICE_MAX_MINUTES`
   long. The web client connects as `web-self-<session>` (so an ID whitelist of `web-*` admits it),
   with an ID-server ticket bound to that device.
5. When the device asks for its password, the web client posts the salt to `/my/password` and gets
   h1 = SHA256(password || salt) of the device's escrowed password from a shared address book, never
   the password itself. No accept prompt.
6. The page pings `/my/ping` every 30 s. Each ping re-verifies the token, that it is the same
   person, the owner, the remote flag, the feature flag and the maximum length; otherwise the
   session ends. Ending a session also asks the device, at its next heartbeat, to close every
   connection that session's client opened, whatever the browser does. A scheduled sweep
   (`cortendesk:self-service-sweep`, every minute) ends sessions that stopped pinging (for example
   because the Access session ended) or ran out of time, the same way.

## Routes (the reverse proxy should allow exactly these)

| Method | Path | |
|---|---|---|
| GET | `/my` | list, or the client for `?d=<id>` / the only device |
| POST | `/my/start` | `{device}` → session + client config |
| POST | `/my/ping` | `{session}` → fresh ticket, or 410 |
| POST | `/my/end` | `{session}` |
| POST | `/my/password` | `{id, salt, session}` → `{hash}` |

The page loads only `/rdclient/*`, `/assets/images/cortendesk-sm.svg` and
`/assets/vendor/remixicon/*`, and dials `/ws/id` and `/ws/relay` on the public address. POSTs must
come from that origin (`Origin` header) as JSON. `/` is the console: redirect it to `/my` at the
proxy.

## Settings

| Variable | |
|---|---|
| `CORTENDESK_SELF_SERVICE` | `true` to turn it on (default `false`). Also the kill switch. |
| `CORTENDESK_SELF_SERVICE_ACCESS_TEAM` | Access team name: `<team>.cloudflareaccess.com` |
| `CORTENDESK_SELF_SERVICE_ACCESS_AUD` | The Access application's AUD tag |
| `CORTENDESK_PUBLIC_URL` | The public address, e.g. `https://rd.example.org`. `APP_URL` stays the console's. |
| `CORTENDESK_SELF_SERVICE_MAX_MINUTES` | Longest session (default 480) |
| `CORTENDESK_SELF_SERVICE_OWNER_DOMAIN` | Domain for the `<Windows user>@domain` owner suggestion fallback (optional) |
| `CORTENDESK_DIRECTORY_SCOPE` | Delegated Graph scope added at console SSO sign-in for the owner picker, e.g. `https://graph.microsoft.com/User.Read.All` (admin-consented on the SSO app). Empty: no picker, so no owners can be added |

The origin must not be reachable except through Cloudflare: the token proves who the person is,
the network path keeps everything else (`/login`, `/api`, …) away from the internet.

## Console

- Devices list → the **Remote access** icon on a row (device write access; green when on), or the
  device page card **Remote access (My PC)**: on/off and the owners. Owners are Entra users, looked
  up with the signed-in admin's own delegated token (from their SSO sign-in, kept encrypted in the
  session; missing or expired: "sign in again"): type three or more letters of a name, UPN or mail
  and pick from the matches (enabled members only, top 8), or type a full UPN/mail and press Add. The object ID is stored, with UPN, mail and name as
  labels. Disabled accounts, guests and unknown names are refused. When the device's signed-in
  Windows user is known, a chip offers its Entra user (`onPremisesSamAccountName`, else
  `<user>@<domain>` with `CORTENDESK_SELF_SERVICE_OWNER_DOMAIN` or the domain most owners have).
  Nothing is saved until Save. Remote access needs at least one owner. Warns when there is no
  escrowed password.
- An owner row without an object ID grants nothing and shows "no Entra ID": pick the person again.
- Every change is in the console log: `device.remote-owner.add`, `device.remote-owner.remove`,
  `device.remote-access` (on/off). Owner lines name the email and `(oid …)`. Turning access off ends the device's open session; removing an
  owner ends theirs.

## What the self-service client allows

File transfer and clipboard: yes. Remote terminal: no. The menu item is not shown, `?mode=terminal`
is ignored, and the client code refuses to open a terminal connection or send terminal data. This
is enforced **in the browser only**: someone who rewrites the page's JavaScript holds the session's
h1 and could open a terminal connection. Turn the terminal off in the device's strategy if that
matters. The client also turns on RustDesk's "Lock after session end", so the device locks its
screen when the session closes, however it closes; this too is requested by the client.

## Audit

Console log rows and, with `CORTENDESK_AUDIT_LOG=true`, one JSON line each on the audit stream,
`"source":"self_service"`:

- `self_service.connect`, `self_service.end` (`reason`: closed, replaced, no_ping, max_duration,
  remote_disabled, not_owner, identity_changed, console_change, …), `self_service.password`
- `self_service.denied` with `reason` (missing_token, bad_signature, unknown_key, wrong_audience,
  wrong_issuer, expired, no_email, bad_origin, missing_oid, not_owner, remote_disabled, no_devices, …)

Fields: `email`, `oid` (Entra object ID, once known), `device` (RustDesk ID), `device_name` (the PC's
hostname, else its alias, else the RustDesk ID; on every line that names a device), `session`, `reason`, `ip`, `cf_ip` (Cf-Connecting-IP),
`country` (Cf-IPCountry), `path`.
