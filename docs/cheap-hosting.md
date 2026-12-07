# Cheap shared hosting: what it offers, and what installing there takes

**The Docker stack stays the main target.** FrankenPHP in worker mode, Valkey, OpenSearch, a
real cron and whatever else a container makes possible are what this core is developed, tested
and tuned on. Nothing here weakens a rule that stack relies on, worker mode's included.

**Cheap shared hosting becomes a supported floor beside it.** A first-time user must be able to
install the core on a plan that offers PHP and an SQL server, and nothing else: no shell, no
Composer on the server, no cron that can run `bin/console`, and in the worst case only FTP to
upload with. So every optional service must become a seam whose default needs PHP and SQL
alone, and a deployment repoints the seam's alias to the faster implementation
([Issue #140](https://github.com/granam/ajajaj/issues/140)). That is a container setting, never a
runtime switch. None of this is built yet: today the `Idempotency-Key` store needs Valkey, and
the engine is PostgreSQL alone.

This document records what cheap hosting actually offers (a survey of 21 providers on
2026-12-07), what that implies for the core, and the questions it leaves open.

## What the floor is

What the core may assume, read from the 21 plans surveyed below. It is partly inferred: the
survey confirms each item for most hosts, not for all of them.

- **PHP 8.4.** Confirmed on a fetched page at 12 hosts, seen in excerpts at 6 more, and several
  already offer 8.5. The core's PHP 8.4 requirement is not a constraint. Extensions are another
  matter: only Namecheap publishes a list, so even `pdo_mysql` is an assumption.
- **MySQL or MariaDB.** Confirmed on a fetched page at 19 of the 21, seen in an excerpt at
  InMotion; GoDaddy's pages refused the fetch. Where a
  version is given: MySQL 8.0 or 8.4, MariaDB 10.11 or 11.4.
- **`.htaccess` with `mod_rewrite`**, on Apache or LiteSpeed at most hosts; InMotion runs nginx
  with PHP-FPM, and Webglobe offers nginx among others. Across the whole web nginx is ahead
  (W3Techs, 2026-12-07: nginx 29.6 %, Apache 20.2 %, LiteSpeed 12.9 %), so `.htaccess` is not
  assumed.
- **Upload over FTP or SFTP.**
- **A request is cut off**, anywhere from 30 s (a Websupport setting) or 90 s (WEDOS's default)
  to 1500 s (Namecheap); Webglobe advertises no limit. Long work must fit a few tens of seconds.

Everything else is missing somewhere:

| | How many of the 21 | Detail |
|---|---|---|
| PostgreSQL on the plan itself | 7–8 | Often only on upper tiers. Versions seen: 10 (Namecheap, end of life 2022), 14 (Websupport, end of life 2026-11), 15 (Web4U). None of the three largest Czech hosts offers a supported version. |
| Redis or Valkey an application can reach | none on a cheapest plan | Only upper tiers or add-ons: OVH's paid add-on, Hetzner L and XL (unclear whether a server comes with it), DreamHost's DreamPress Pro. |
| Elasticsearch or OpenSearch | 0 | |
| A long-running process | 0 | DreamHost and Bluehost forbid one explicitly. |
| SSH on the cheapest plan | about half | None at WEDOS or Váš Hosting; a one-hour web console at Websupport and Webglobe; upper tiers only at All-Inkl, Hetzner and OVH. |
| A cron that can run a command | most | Forpsi only pings a URL. Strato's new-platform packages have none. Bluehost runs one every 15 minutes at most. |
| A document root that can point at `public/` | not everywhere | Not at WEDOS or Forpsi, the top two in Czechia; reportedly not at Hostinger, the second largest host worldwide (seen only in an excerpt). |

## What it means for the core

Each consequence is its own issue under [Issue #140](https://github.com/granam/ajajaj/issues/140).

- **MySQL/MariaDB is the cheap-hosting engine, not an optional port.** PostgreSQL is offered by a
  minority of hosts, mostly in versions without the `uuidv7()` the entity ids come from (native
  only since PostgreSQL 18). Both engine families must run the suite on every pull request.
- **Nothing that needs Valkey may be on the default path.** The write rate limit counts in the
  database once [PR #141](https://github.com/granam/ajajaj/pull/141) lands; the `Idempotency-Key`
  store is next. Every cache pool and the session handler must work on the filesystem or the
  database, without APCu, which only Namecheap lists, and off by default.
- **The install is built elsewhere and uploaded.** No Composer and often no shell on the host, so
  `vendor/` (without dev packages), the warmed production cache and the environment file come
  from a release archive built off-host.
- **Migrations need a way to run without a console: an HTTP webhook, as the fallback.** A host
  with SSH or a deploy machine keeps using `ajajaj:migrations:continue`. With FTP alone, a
  secret-protected webhook applies what is pending. It must survive the request time limit, and
  on MySQL/MariaDB every DDL statement commits by itself, so a migration cut off half way is not
  rolled back there.
- **The first admin needs a way in without a console too**, and so will anything else a console
  command sets up, such as the JWT key pair [Issue #71](https://github.com/granam/ajajaj/issues/71)
  brings.
- **Scheduled work needs a trigger that is not cron.** Some hosts can only call a URL on a
  schedule, and none keeps a worker running, so anything Messenger would consume must also be
  consumable in time-boxed slices from an HTTP trigger.
- **Every common web server must be supported and tested: nginx, Apache with and without `.htaccess`,
  LiteSpeed, OpenLiteSpeed and Caddy**, in two families that each share one setup. The
  `.htaccess` readers (Apache, LiteSpeed, OpenLiteSpeed) share one set of `.htaccess` files. The
  others (nginx, Caddy, Apache without `.htaccess`) share one structure: the web root is `public/`,
  or only its contents sit in the web root and the rest of the project beside it, so nothing
  secret is reachable and their configs reduce to the same three rules. On WEDOS and Forpsi (and
  reportedly Hostinger) the web root is fixed, so either the split layout, or a root `.htaccess`
  that sends every request into `public/` and refuses `.env`, `config/`, `var/` and `vendor/`,
  keeps them out of reach.
- **No worker mode there.** Shared hosting runs PHP-FPM or `mod_php`, one request per process
  life. Code that is correct in worker mode is correct there too; the reverse is what
  `WorkerStateGuardPass` exists to stop, and it stays.
- **The floor is to be proven, not promised.** A CI job is to install the release archive on
  each of those web servers with MariaDB and no optional service, migrate it through the
  webhook, and run a smoke test against the API.

## Open questions

- **PostgreSQL's minimum version.** Either the PostgreSQL path requires 18 (and cheap hosting
  means MySQL/MariaDB), or older versions get a PHP-side UUIDv7 generator. `docs/database-engine.md`
  explains what a PHP-side generator gives up: ordering across several containers is only as good
  as NTP, which matters to the Docker stack and not to a single shared host.
- **MySQL's minimum version.** MySQL 8.0 is still what Forpsi and HostGator run. It has no
  `INSERT … RETURNING` (MariaDB has it since 10.5), and JSON and UUID handling differ between the
  two engines.
- **Web installer or webhooks.** A one-page installer (requirements check, database, first admin)
  is friendlier than separate webhooks, and costs more to secure. The webhooks come first, because
  FTP-only hosting cannot install without them.

## The survey

Checked on 2026-12-07 from the providers' own plan, pricing and help pages, for each provider's
cheapest and a typical mid shared plan (never a VPS).

**How popularity was judged.** These count domains or sites, not customers or revenue:

- **Czech:** share of the .cz zone by DNS operator, webhosting.today's snapshot of 2026-10-24
  ([article](https://webhosting.today/2026/12/02/hosting-groups-vs-independent-hosts-across-five-cee-domain-markets/),
  [.cz top 20](https://webhosting.today/market-insights/tld/cz/)): WEDOS 18.7 %, Forpsi
  (Aruba) 15.0 %, team.blue mostly through Websupport 14.8 %, group.one (Webglobe, ONEbit,
  IGNUM) 8.3 %, then ZONER 3.6 %, THINline 3.1 % and Web4U 2.3 %.
- **Europe:** share of the installed base of European country-code domains, ShareShift through
  [Domain Name Wire, June 2026](https://domainnamewire.com/2026/06/23/europe-market-share-top-20-chart/):
  IONOS 8.2 %, Strato 4.9 %, OVHcloud 3.5 %, one.com 2.0 %, All-Inkl 2.0 %, Aruba 1.9 %,
  Hetzner 1.6 %, Hostinger 1.4 %, Infomaniak 0.9 %.
- **Global:** share of websites,
  [W3Techs](https://w3techs.com/technologies/overview/web_hosting): Hostinger #2, GoDaddy and
  Newfold (Bluehost, HostGator) #9–10, SiteGround #13, Namecheap #30. DreamHost and InMotion
  are outside the top 30 and were kept as well-known names.

**Not covered:** Aruba (its hosting page answered 404), ZONER (no official source found), IGNUM
and THINline (skipped for time).

**How the cells read:** **Y** is stated on a page that was fetched; **N** is an explicit no;
**n/m** is not mentioned on the pages fetched; **?** is not found. **(snip)** was seen only in a
search engine's excerpt, because the page itself refused the fetch: it is unverified. No cell is
guessed. A page that refused the fetch is cited as code, not as a link.

### Czech providers

| Provider | Plan, price excl. VAT | Newest PHP; 8.4? | MySQL / MariaDB | PostgreSQL | Redis / Memcached | SSH | Composer | Cron | Long-running | Web server, `.htaccess` | Document root → `public/` |
|---|---|---|---|---|---|---|---|---|---|---|---|
| **WEDOS / VEDOS** | LowCost 33 Kč, NoLimit 39 Kč a month, promo [c1] | 8.0–8.5; **Y** [c2] | MariaDB, version n/m [c3] | n/m | **N**: only OPcache, "these extensions cannot be added" [c2] | **N** [c4] | none (no shell) | Y, runs a PHP file [c1][c3] | `max_execution_time` 90 s by default, 5–300 s [c2] | Apache [c1]; `.htaccess` Y in subfolders [c5] | **N**: the root "is always www" [c5] |
| **Forpsi** | Easy 32.50 → 65 Kč; Advanced 55 → 150 Kč [c6] | 8.5 / 8.4 / 8.3; **Y** [c6] | MySQL 8.0 [c6] | n/m | n/m | Y on all plans [c7]; port 2222, new platform only [c8] | n/m | **only "Timer"**: an HTTP ping every 5–60 min, 4 min timeout; no crontab found [c9] | 900 s, 1024 MB [c6] | Apache 2.4; `.htaccess` Y [c6] | **N**: the web root is `<domain>/www`, "Do not modify the directory structure" [c10] |
| **Websupport** (team.blue) | from 73 Kč [c11] (its hosting page says 49 Kč) | 8.5–8.2 [c11] (8.6 on the hosting page); **Y** | MariaDB 11.4, MySQL 8.4 [c11] | **Y, PostgreSQL 14** (end of life 2026-11-12) [c11] | n/m | **limited**: a one-hour console; permanent access paid [c11] | ? | Y, a PHP script or URL [c12] | 30–600 s; 25 PHP workers [c11] | Apache + nginx [c11] | **Y**, in WebAdmin [c13] |
| **Webglobe** (group.one, incl. ONEbit) | Easy 79 Kč, Power 189 Kč, annual [c14] | 8.5 default, 8.2–8.4 too; **Y** [c14] | MariaDB + MySQL, versions n/m [c14] | **Y on all plans**, version n/m [c14] | n/m | **limited**: a web console for one hour per activation; permanent console paid [c15] | Y, from that console [c15] | Y [c16] | "unlimited" execution time; 20–40 workers [c14] | nginx / Apache / OpenLiteSpeed [c14] | ? |
| **Web4U** (Miss Group) | MINI 37 Kč (no PHP, no database); BASIC 79; OPTIMAL 169 [c17] | 7.4 / 8.4 / 8.5 from BASIC; **Y** [c17] | MariaDB 10.11 from BASIC [c17] | **Y from OPTIMAL, PostgreSQL 15.18** [c17] | n/m | n/m | n/m | 1 job on BASIC, unlimited from HIT [c17] | n/m | n/m | ? |
| **Váš Hosting** | Lite 22 → 55 Kč; Profi 125 → 235 Kč [c18] | "PHP 5.6, 7.X and 8.X"; 8.4 **?** [c18] | MySQL / MariaDB [c18][c19] | **Y on WordPress and Profi, not on Lite** [c20] | n/m on web hosting (listed for servers only [c21]) | **N**: "K serveru nemáte přístup přes SSH" [c20] | none (no shell) | Y, unlimited [c18] | n/m | Apache / nginx; `mod_rewrite` unrestricted, other directives limited [c19] | ? |

No Czech provider lists `intl`, `pdo_pgsql`, `redis` or `apcu`. Forpsi names only ionCube, WEDOS
only OPcache.

- [c1] https://vedos.cz/webhosting
- [c2] https://kb.vedos.cz/en/webhosting-php/
- [c3] https://kb.vedos.cz/en/webhosting-manual/
- [c4] https://help.wedos.cz/otazka/pristup-pres-ssh-na-webhosting/72510/ (a support answer, about
  five years old)
- [c5] https://kb.vedos.cz/en/webhosting-subdomeny/
- [c6] https://www.forpsi.com/webhosting/
- [c7] https://www.forpsi.com/webhosting/easy/?lang=en-us
- [c8] https://support.forpsi.com/kb/a4400/
- [c9] https://support.forpsi.com/kb/a3166/timer.aspx (an old article)
- [c10] https://support.forpsi.com/kb/a4692
- [c11] https://www.websupport.cz/webhosting/specifikace/
- [c12] https://www.websupport.cz/podpora/kb/cron-ulohy/
- [c13] https://www.websupport.cz/podpora/kb/php-frameworky-laravel-a-symfony-na-hostingu/
- [c14] https://www.webglobe.cz/webhosting
- [c15] https://www.webglobe.cz/poradna/jak-se-dostanu-do-webove-ssh-konzole
- [c16] https://www.webglobe.cz/poradna/cron
- [c17] https://www.web4u.cz/webhosting
- [c18] https://www.vas-hosting.com/webhosting
- [c19] https://www.vas-hosting.com/help/basic-information-about-webhosting
- [c20] https://www.vas-hosting.cz/napoveda/jak-webhosting-funguje
- [c21] https://www.vas-hosting.com/server-params

### European providers

| Provider | Plan, price | Newest PHP; 8.4? | MySQL / MariaDB | PostgreSQL | Redis / Valkey | SSH | Composer | Cron | Long-running | Web server, `.htaccess` | Document root |
|---|---|---|---|---|---|---|---|---|---|---|---|
| **IONOS** | DE: Standard 7 €, Plus 9–11 € a month [e1]; US: Essential $4 → $8 [e2] | 8.6 / 8.5 / 8.4; **Y** [e1] | MariaDB, version n/m [e1] | n/m | n/m | Y: an "SFTP + SSH" account on tariffs from 2024-08-29 [e3] | Y, over SSH [e4] | 10 / 25 / 50 / 100 by plan [e1] | n/m | container based [e2]; `.htaccess` Y [e5] | **Y**: a domain can target any folder [e6] |
| **Strato** | Starter 6 €, Basic 10 €, offers vary [e7] | 8.3–8.6; **Y** [e7][e8] | MySQL 8 / MariaDB 10.11 [e9] | n/m | n/m | Y on all four plans [e7] | n/m | **legacy platform only, from Hosting Plus**; 15 min cap [e10] | 15 min (cron) [e10] | `mod_rewrite` Y [e7] | ? |
| **OVHcloud** | Starter €1.59, Personal €2.99 excl. VAT [e11]; Agency $15.39 [e12] | 8.5 newest [e13] | MySQL, version fixed per plan [e14] | **only in the paid Web Cloud Databases add-on**, from €6.59 a month; included in Agency [e15][e12] | Valkey in that same add-on [e15] | **from the Pro plan up** [e16]; outgoing traffic blocked during SSH [e14] | ? | ? | `max_execution_time` 165 s [e14] | Apache 2.4 [e13] | **Y**: a root folder per site [e17] |
| **one.com** | prices not extractable [e18] | 8.x; 8.4 (snip) | MariaDB [e18] | n/m | n/m | listed, per-plan cells unreadable [e18] | n/m | ? | n/m | Apache [e19] | ? |
| **All-Inkl** | Privat 4.95, Privat+ 7.95, Premium 9.95, Business 24.95 € [e20] | several; 8.4 (snip) | MySQL / MariaDB + SQLite [e21] | **N**: "PostgreSQL or MSSQL, is not provided" [e21] | n/m | **Premium and Business only** [e20][e21] | on SSH plans (snip) | Premium: 50 [e22]; lower tiers n/m | n/m | `.htaccess` "full access" [e22] | ? |
| **Hetzner** | S €1.60, M €4.12, L €8.32, XL €16.72 [e23] | up to 8.5; **Y** [e24] | MariaDB [e23] | "Postgres including extensions"; per plan n/m [e23] | listed for L / XL [e23]; documented as a PHP extension [e25], so whether a server comes with it is unclear | **L and XL only** [e26] | n/m | 1 / 5 / 10 / 20 [e23] | `max_execution_time` 120–360 s [e25] | Apache / nginx; `mod_rewrite` [e25] | Y, per a community tutorial |
| **Infomaniak** | prices not extractable | 8.5 default (snip) | MySQL [e27]; MariaDB 10.11 (snip) | **N on the host**: the `pgsql` module reaches a remote server only (snip) | only on Managed Cloud (snip) | Y [e27] | n/m | a task scheduler on all plans; crontab only on Managed Cloud (snip) | n/m | n/m | Y (snip) |

- [e1] https://www.ionos.de/hosting/webhosting
- [e2] https://www.ionos.com/hosting/web-hosting
- [e3] https://www.ionos.com/help/hosting/setting-up-and-managing-ftp-access/creating-an-sftp/ssh-account/
- [e4] https://www.ionos.com/help/hosting/using-php-for-web-projects/installing-php-composer-in-ionos-web-hosting/
- [e5] https://www.ionos.com/help/hosting/htaccess/notes-on-creating-rewrite-rules/
- [e6] https://www.ionos.com/help/domains/connecting-a-domain-to-your-webspace/connecting-a-domain-to-a-webspace-directory/
- [e7] https://www.strato.de/hosting/
- [e8] https://www.strato.de/faq/hosting/wie-aendere-ich-meine-php-einstellungen-im-hosting-paket/
- [e9] https://www.strato.de/faq/hosting/so-nutzen-sie-unsere-datenbank/
- [e10] https://www.strato.de/faq/hosting/so-einfach-richten-sie-ihre-cron-jobs-ein/
- [e11] https://www.ovhcloud.com/en-ie/web-hosting/personal-offer/
- [e12] https://www.ovhcloud.com/en/web-hosting/performance-offer/
- [e13] https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/web-hosting-main-info
- [e14] https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/hosting-technical-specificities
- [e15] https://www.ovhcloud.com/en-ie/web-cloud/databases/
- [e16] https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/ssh-on-webhosting
- [e17] https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/my-websites-modify-root-folder
- [e18] https://www.one.com/en/hosting
- [e19] https://www.one.com/en/hosting/php
- [e20] https://all-inkl.com/webhosting/uebersicht/
- [e21] https://all-inkl.com/en/support
- [e22] https://all-inkl.com/webhosting/premium/
- [e23] https://www.hetzner.com/webhosting/
- [e24] https://docs.hetzner.com/managed/webserver/php-configuration/
- [e25] https://docs.hetzner.com/konsoleh/general/webhosting/overview
- [e26] https://docs.hetzner.com/managed/webhosting/overview/
- [e27] https://www.infomaniak.com/en/support/faq/2019/discover-web-hosting-offers-from-infomaniak

### Global providers

| Provider | Plan, price | Newest PHP; 8.4? | MySQL / MariaDB | PostgreSQL | Redis / Memcached | SSH | Composer | Cron | Long-running | Web server, `.htaccess` | Document root |
|---|---|---|---|---|---|---|---|---|---|---|---|
| **Hostinger** | Premium $1.99 → 10.99; Unlimited $2.79 → 16.99 [g1] | 8.2 up to 8.5 (snip) | MySQL [g2] | **N**: VPS only [g2] | **N**: VPS only [g2]; a WordPress-only object cache [g1] | Y on all plans [g1] | Composer 1 and 2 preinstalled (snip); the CLI runs the plan's default PHP, not the site's | Y, unlimited [g1] | n/m | LiteSpeed [g1]; `.htaccess` Y | **N**: "cannot be changed on our Web, WordPress, and Cloud hosting packages" (snip) [g3] |
| **GoDaddy** | every page refused the fetch | 8.4 listed, 8.3 default (snip) | ? | ? | ? | a row exists, values unreadable (snip) | ? | ? | ? | cPanel | ? |
| **Bluehost** | Starter $4.24 → 13.79; Business $6.79 [g4] | 8.5; **Y** [g5] | **MySQL 8 only** [g6] | **N** [g6] | **N** [g6] | Y once enabled; no root or sudo [g6][g4] | n/m | Y, **15 min minimum; 25 processes per account** [g6] | **N**: persistent or long-running processes are not supported [g6] | ? | ? |
| **HostGator** | prices not rendered [g7] | 8.2.27 default; 8.4 only implied [g8] | MySQL 8.0.41 [g8] | **N** [g9] | **N** [g9] | "SSH2 (included)" [g9] | **N**: removed with cPanel 130 [g9] | Y [g9] | n/m | Apache 2.4.63 [g8] | ? |
| **SiteGround** | StartUp €2.99 → 15.99; GrowBig €5.49 → 27.99 [g10] | 8.4 (snip) | MySQL [g11] | **Y**: "UNLIMITED MySQL and Postgres databases" [g11] | Memcached (snip) | Y on all plans [g10] | preinstalled (snip) | ? | n/m | ? | a subdomain's root can be `public/` (snip) |
| **Namecheap** | the shared hosting page refused the fetch | 7.0–8.5; **Y** [g12] | MariaDB 11.4.9 [g12] | **Y but PostgreSQL 10.23** (end of life 2022-11-10), upper tiers only [g12][g13] | Memcache not supported [g12]; Redis n/m | a jailed shell, off until enabled in cPanel [g12] | n/m | ? | `max_execution_time` 1500 s [g14] | LiteSpeed [g12] | ? |
| **DreamHost** | Launch €2.89 → 10.99 [g15] | 8.2–8.6; **Y** [g16] | MySQL [g17] | **N**: not on shared hosting [g17] | Redis only on DreamPress Pro; Memcached needs sudo [g17] | Y, a shell user [g17] | n/m | Y, needs a shell user [g18] | **N**: persistent processes are killed without warning [g19] | ? | **Y**, in the panel [g20] |
| **InMotion** | every page refused the fetch | 8.4 on all shared plans since 2025-01-17 (snip) | MySQL (snip) | MySQL / PostgreSQL databases (snip) | Redis only inside its own stack; Memcached VPS only (snip) | Y (snip) | ? | Y (snip) | ? | nginx + PHP-FPM (snip) | ? |

Only Namecheap publishes a table per extension [g14], and its newest column is PHP 8.1: `intl`,
`pdo_pgsql`, `pgsql` and `pdo_mysql` on by default; `redis`, `apcu` and `opcache` off but
available.

- [g1] https://www.hostinger.com/pricing?content=web-hosting
- [g2] https://www.hostinger.com/support/which-databases-and-data-tools-are-supported-at-hostinger/
- [g3] `https://www.hostinger.com/support/1583494-what-is-the-path-to-your-website-s-root-home-directory-and-how-to-change-it-in-hostinger/`
  (refused the fetch on 2026-12-07; seen in an excerpt)
- [g4] https://www.bluehost.com/hosting/shared
- [g5] https://www.bluehost.com/help/article/php-config
- [g6] https://www.bluehost.com/help/article/bluehost-ai-coded-pick-server-type
- [g7] https://www.hostgator.com/web-hosting
- [g8] https://www.hostgator.com/help/article/what-software-and-program-versions-does-hostgator-offer
- [g9] https://www.hostgator.com/help/article/hg-compatible-technologies
- [g10] https://eu.siteground.com/web-hosting.htm
- [g11] https://www.siteground.com/kb/what_databases_can_i_use_with_my_account
- [g12] https://www.namecheap.com/support/knowledgebase/article.aspx/129/22/what-version-of-the-software-is-used-on-your-servers/
- [g13] https://www.namecheap.com/support/knowledgebase/article.aspx/10112/22/shared-hosting-plans-comparison/
- [g14] https://www.namecheap.com/support/knowledgebase/article.aspx/9697/2219/php-modules-limits-and-extensions-on-shared-hosting-servers/
- [g15] https://www.dreamhost.com/hosting/shared/
- [g16] https://help.dreamhost.com/hc/en-us/articles/215082337-What-versions-of-PHP-are-available-at-DreamHost
- [g17] https://help.dreamhost.com/hc/en-us/articles/217141627-Supported-and-unsupported-technologies
- [g18] https://help.dreamhost.com/hc/en-us/articles/215088668-Create-a-cron-job
- [g19] https://help.dreamhost.com/hc/en-us/articles/214869648-Persistent-processes
- [g20] https://help.dreamhost.com/hc/en-us/articles/360041534491-Changing-the-web-directory-assigned-to-a-domain

### Catches worth knowing per host

- **WEDOS, Forpsi, and reportedly Hostinger:** the web root is fixed, so Symfony's `public/` is reached through
  an `.htaccess` rewrite, and `.env`, `config/`, `var/` and `vendor/` sit inside the web root
  unless that file refuses them.
- **OVH:** outgoing traffic is blocked during an SSH session, so `composer install` there
  probably cannot reach Packagist.
- **HostGator:** Composer was removed with cPanel 130.
- **Hostinger:** the Composer CLI runs the plan's default PHP, not the version set for the site.
- **Web4U:** the cheapest plan has neither PHP nor a database.
- **Strato:** whether cron exists depends on whether the package is on the legacy or the new
  platform.
