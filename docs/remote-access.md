# Remote access over HTTPS (preparation for Phase 4)

Phase 1 runs fine on the phone alone. Claude (claude.ai / Claude mobile)
connects to MCP servers **from Anthropic's infrastructure**, not from your
phone, so it can't reach `127.0.0.1` or your Wi-Fi. Phase 4 therefore needs a
public **HTTPS** URL that forwards to the phone. This page covers how to get
one safely; the MCP endpoint itself is built in Phase 4.

## Recommended: an outbound tunnel

A tunnel client on the phone opens an outbound connection to a tunnel
provider, which serves your public HTTPS hostname. No port forwarding, no
public IP, works on mobile data and behind CGNAT.

| Option | Stable URL | Cost | Notes |
|---|---|---|---|
| **Cloudflare Tunnel (named)** | Yes, your own (sub)domain | Free, needs a domain on Cloudflare | Best long-term option. `cloudflared` runs in Termux (`pkg install cloudflared`, then `cloudflared tunnel login/create/run`). |
| **ngrok** | Yes: one auto-assigned `*.ngrok-free.dev` domain on the free plan | Free tier | Easiest. Free plan shows an interstitial page to *browsers*; API clients aren't affected. |
| Cloudflare quick tunnel (`trycloudflare.com`) | **No**, random each start | Free | Testing only: the URL changes, so a saved connector breaks. |

Both cloudflared and ngrok run on the phone (Termux) and connect from
`127.0.0.1`, which is why `security.trusted_proxies` contains localhost by
default.

### Point the tunnel at the API only

Expose the API folder, nothing else on the phone's web server. Example for
cloudflared (`~/.cloudflared/config.yml`):

```yaml
tunnel: <tunnel-id>
credentials-file: /data/data/com.termux/files/home/.cloudflared/<tunnel-id>.json
ingress:
  - hostname: al.example.com
    path: ^/azurlane/(api|index\.php)
    service: http://127.0.0.1:8080
  - service: http_status:404
```

## Server settings once the tunnel works

In `config/config.php`:

```php
'security' => [
    'require_https' => true,                       // plain HTTP from the LAN is refused (403)
    'https_exempt_ips' => ['127.0.0.1', '::1'],    // apps on the phone itself may still use http://127.0.0.1
    'trusted_proxies' => ['127.0.0.1', '::1'],     // the tunnel client
],
```

How the server decides:

- Request from a trusted proxy (the tunnel) → client IP from
  `CF-Connecting-IP`/`X-Forwarded-For`, HTTPS from `X-Forwarded-Proto`.
- Direct request from `127.0.0.1` without forwarding headers → exempt
  (local apps).
- Anything else over plain HTTP → `403 https_required`.

Verify through the public URL with an admin token:

```bash
curl -H "Authorization: Bearer $ADMIN" https://al.example.com/azurlane/api/system/info
```

`data.request` must show `"proxied": true`, `"secure": true` and your
real public IP as `client_ip`. If `proxied` is false, the tunnel isn't sending
forwarding headers: every remote client then looks like `127.0.0.1`, shares
one rate-limit bucket and is exempt from `require_https`. Fix that before
relying on it.

## Hardening checklist before exposing the API

- [ ] `app.debug` = `false`.
- [ ] Protection check from [installation-ksweb.md](installation-ksweb.md#6-verify)
      passes **through the public URL** (`install.sql`, logs → 403/404).
- [ ] `install.php` returns 403 (install lock present).
- [ ] Separate tokens per client; Claude gets a **read** token only.
- [ ] Public URL is plain `https://<host>/…` on port 443 (tunnels do this by default).
- [ ] Rate limits left on (`security.rate_limit`).
- [ ] MySQL bound to `127.0.0.1`; KSWEB admin password changed.
- [ ] KSWEB and the tunnel app excluded from battery optimisation.

## What Claude's custom connectors require (checked 2026-12-11)

From Anthropic's connector documentation
(<https://claude.com/docs/connectors/custom/remote-mcp>):

- Claude connects **from Anthropic's cloud**, on every client (web, desktop,
  mobile). The server must be reachable from the public internet over
  **HTTPS on port 443**; URLs with another port (`https://host:8443/…`) are refused.
- Sign-in options: OAuth, **API key / fixed request headers**, or none. A
  fixed credential can be sent as `Authorization` or `X-API-Key`, which is
  exactly what this API already accepts. So Phase 4 can use a dedicated
  **read**-scoped token; no OAuth server is needed for a single-user setup.
- Header values are sent verbatim: enter `Bearer alc_…` (or pick the
  "Authorization: Bearer" option where offered).
- Authentication settings can't be changed after the connector is added
  (remove and re-add it to rotate the token).
- Free plans are limited to one custom connector.

Phase 4 will re-check this against the then-current documentation and MCP
specification before building the endpoint.

## Uptime reality check

A phone is a fragile server: Doze/battery optimisation, app kills, OS
updates, network changes and reboots will take the API offline, and Claude
will then simply report that the connector is unreachable. The backend is
plain PHP + MySQL, so it can be moved to a small VPS or NAS later without
code changes if this becomes annoying.
