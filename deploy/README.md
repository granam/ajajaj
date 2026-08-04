# Deployment

Production runs on **jaroslavtyc.com** (`37.205.15.46`), a Debian 11 LXC container that also hosts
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

| Secret | What |
|---|---|
| `DEPLOY_HOST` | `jaroslavtyc.com` |
| `DEPLOY_USER` | SSH user (currently `root`) |
| `DEPLOY_SSH_KEY` | Private key whose public half is in the server's `authorized_keys` |
| `DEPLOY_KNOWN_HOSTS` | Output of `ssh-keyscan jaroslavtyc.com` — pins the host key so a MITM cannot impersonate the server |

`GITHUB_TOKEN` is provided automatically and is what authenticates the GHCR pull.

## First-time server setup

```bash
scp deploy/setup-server.sh jaroslavtyc.com:/tmp/
ssh jaroslavtyc.com 'bash /tmp/setup-server.sh'   # creates /srv/ajajaj/.env with fresh secrets
```

`setup-server.sh` refuses to overwrite an existing `.env`: regenerating `POSTGRES_PASSWORD` would
orphan the database that still expects the old one.

## Public access — BLOCKED, needs a DNS decision

The stack is deployed and healthy, reachable on the server at `127.0.0.1:19080`. It is **not yet
reachable from the internet**, and deliberately so:

```
*.jaroslavtyc.com  ->  81.2.196.19   (a different server)
*.drdplus.info     ->  37.205.15.46  (this server)
```

`ajajaj.jaroslavtyc.com` resolves to a machine we did not deploy to — a wildcard record, since
`anything-random.jaroslavtyc.com` resolves the same way. The live Caddyfile has
`import Caddyfile.jaroslavtyc.com` commented out, consistent with that domain having moved away.

Caddy v1 obtains certificates at startup, so pointing a site block at a domain that resolves
elsewhere means a failed ACME challenge — and on v1 that can take down the reload for *every* site
on the host. `deploy/Caddyfile.ajajaj.jaroslavtyc.com` is therefore installed on the server but
**not imported**, and Caddy has not been reloaded.

To finish, one of:

- **Point a record at `37.205.15.46`** — an A record for `ajajaj.jaroslavtyc.com` overriding the
  wildcard, or use a `drdplus.info` subdomain, which already points here.
- **Deploy to `81.2.196.19` instead**, if that is the intended production host.

Then import the block and reload:

```bash
ssh jaroslavtyc.com
echo 'import Caddyfile.ajajaj.<domain>' >> /etc/caddy/Caddyfile
caddy -validate -conf /etc/caddy/Caddyfile   # v1 flag syntax
systemctl reload caddy
```

A backup of the pre-change Caddyfile is at `/etc/caddy/Caddyfile.bak.before-ajajaj`.

## Known gaps

- **No Elasticsearch in production.** Its 512 MB heap is a large share of a 4 GB host with no swap,
  and nothing queries it yet. It joins when the catalogue does; the memory budget needs rechecking
  then, not assuming.
- **No database backups.** Before real data exists this costs nothing; the moment it does, it is
  the most important missing piece here.
- **No migrations step.** `deploy.sh` deliberately does not run migrations — with several replicas
  they would race. There is one replica and no Doctrine yet; revisit when both change.
- **Caddy v1.0.4 is 5+ years EOL.** Not touched here on purpose: upgrading means rewriting every
  site block on the host.
