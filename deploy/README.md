# Deployment

Production runs on **jaroslavtyc.com** (`37.205.15.46`), served at **ajajaj.drdplus.info**, a Debian 11 LXC container that also hosts
several unrelated sites behind an existing Caddy.

## Layout

```
/srv/ajajaj/
├── compose.yaml   ← from compose.prod.yaml, copied by the workflow
├── deploy.sh      ← from deploy/deploy.sh
└── .env           ← secrets, mode 600, created ONCE by setup-server.sh, never in git
```

**`/srv/ajajaj`, not `/var/www/ajajaj`.** `/var/www` on this host is owned by `www-data` and holds
document roots served directly off disk by Caddy and PHP-FPM 7.4. This app serves nothing from
disk — Caddy only reverse-proxies to a container port — so putting it there would invite something
to serve its files, and would sit its secrets next to world-readable web roots. `/srv` is the
FHS-designated place for service data and is where the rest of the industry puts a compose stack.

## How a deploy runs

1. Push to `main` → **build** job builds the `frankenphp_prod` target and pushes it to GHCR tagged
   with the commit SHA (and `latest`).
2. **deploy** job copies `compose.prod.yaml` to the server and runs `deploy.sh` over SSH.
3. `deploy.sh` pulls the exact SHA, writes it to `.env`, recreates the stack, and waits for health.
4. If health never arrives it prints the logs and **rolls back to the previous image**, which it
   reads from `.env`.

Tagging by SHA rather than only `latest` is what makes rollback a deploy of a known-good tag rather
than a rebuild-and-hope.

### By hand

```bash
ssh jaroslavtyc.com
IMAGE=ghcr.io/granam/ajajaj:<sha> bash /srv/ajajaj/deploy.sh
```

## Required GitHub secrets

| Secret | Value |
|---|---|
| `DEPLOY_HOST` | `drdplus.info` — **not** `jaroslavtyc.com`, see below |
| `DEPLOY_USER` | `root` |
| `DEPLOY_SSH_KEY` | Private half of a key dedicated to deploys, whole file including the `BEGIN`/`END` lines |
| `DEPLOY_KNOWN_HOSTS` | `ssh-keyscan -t ed25519,rsa drdplus.info` — pins the host key so a MITM cannot impersonate the server |

`GITHUB_TOKEN` is provided automatically and is what authenticates the GHCR pull.

**`DEPLOY_HOST` is `drdplus.info`.** A local `~/.ssh/config` here rewrites `jaroslavtyc.com` to
`drdplus.info`, so `ssh jaroslavtyc.com` works from this workstation and would fail from a GitHub
runner: the name still resolves to `81.2.196.19`, a different machine. The secret must carry a name
that resolves correctly with no local config — which today means `drdplus.info`. Revisit once
`jaroslavtyc.com` finishes repointing.

**Use a dedicated key, not a personal one.** It sits in GitHub's secret store and grants root on
the server, so it should authorise exactly one thing and be revocable without disturbing anything
else:

```bash
ssh-keygen -t ed25519 -N '' -C 'github-actions-deploy@ajajaj' -f ./ajajaj_deploy
ssh-copy-id -i ./ajajaj_deploy.pub root@drdplus.info
gh secret set DEPLOY_SSH_KEY --repo granam/ajajaj < ./ajajaj_deploy
```

Verify the scanned host keys against the server's own before trusting them — otherwise the pin
records whatever answered, which defeats the point:

```bash
ssh root@drdplus.info 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub'
ssh-keyscan -t ed25519 drdplus.info | ssh-keygen -lf -    # fingerprints must match
```

Root over SSH from CI is more privilege than a deploy needs. A `deploy` user in the `docker` group,
owning `/srv/ajajaj`, would be the better shape once this settles.

## First-time server setup

```bash
scp deploy/setup-server.sh jaroslavtyc.com:/tmp/
ssh jaroslavtyc.com 'bash /tmp/setup-server.sh'   # creates /srv/ajajaj/.env with fresh secrets
```

`setup-server.sh` refuses to overwrite an existing `.env`: regenerating `POSTGRES_PASSWORD` would
orphan the database that still expects the old one.

## Public access

**Live at <https://ajajaj.drdplus.info/health>** — HTTP/2, Let's Encrypt certificate, HSTS, and a
301 from HTTP.

The domain is `ajajaj.drdplus.info` rather than `ajajaj.jaroslavtyc.com` because only
`drdplus.info` resolved to this server (`37.205.15.46`) when it was set up. `jaroslavtyc.com` is
being repointed here; once its 1800s TTL has expired and it resolves to `37.205.15.46`, moving is
one new site block plus one import line — nothing in the app is domain-aware.

Traffic path: Caddy (:443, host) → `proxy transparent` → `127.0.0.1:19080` → app container. The
app publishes on loopback only and is not reachable from outside except through Caddy.

### Two Caddy traps on this host

**Validate as `www-data`, not as root.** The unit runs Caddy as `www-data`, so its certificate
store is `/home/www-data/.caddy`. Running `caddy -validate` as root reads root's empty store and
therefore tries to obtain *fresh* certificates for every site — which burns Let's Encrypt failed
authorizations and can trip the rate limit (5 per hour per identifier) for the whole domain:

```bash
cd /etc/caddy   # imports are relative
sudo -u www-data HOME=/home/www-data /usr/local/bin/caddy -validate -conf /etc/caddy/Caddyfile
```

The trailing `Listen: listen tcp :80: bind: address already in use` is expected — the running
Caddy holds the port. Certificate lines above it are what matters.

**`systemctl reload caddy` does not work** — the unit defines no reload, so it must be
`systemctl restart caddy`. That briefly drops every site on the host, so validate first.

Backups of the Caddyfile from before each change are at `/etc/caddy/Caddyfile.bak.*`.

## Known gaps

- **No OpenSearch in production.** Its 512 MB heap is a large share of a 4 GB host with no swap,
  and nothing queries it yet. It joins when the catalogue does; the memory budget needs rechecking
  then, not assuming.
- **No database backups.** Before real data exists this costs nothing; the moment it does, it is
  the most important missing piece here.
- **No migrations step.** `deploy.sh` deliberately does not run migrations — with several replicas
  they would race. There is one replica and no Doctrine yet; revisit when both change.
- **Caddy v1.0.4 is 5+ years EOL.** Not touched here on purpose: upgrading means rewriting every
  site block on the host.
