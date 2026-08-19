#!/usr/bin/env bash
# Installs the daily Docker cleanup timer on drdplus.info. Run as root. Idempotent.
set -euo pipefail

install -D -m 755 "$(dirname "$0")/docker-cleanup.sh" /usr/local/sbin/docker-cleanup.sh

cat > /etc/systemd/system/docker-cleanup.service <<'UNIT'
[Unit]
Description=Reclaim Docker disk (build cache, dangling images, old deploy tags)
Documentation=https://github.com/granam/ajajaj
After=docker.service
Requires=docker.service

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/docker-cleanup.sh
# The prune competes for I/O with whatever is serving requests; this box also hosts
# other sites. Niced so a cleanup never makes the live app slow.
Nice=10
IOSchedulingClass=idle
UNIT

cat > /etc/systemd/system/docker-cleanup.timer <<'UNIT'
[Unit]
Description=Daily Docker cleanup

[Timer]
OnCalendar=daily
# Spread across an hour so the prune does not land at the same instant as every other
# daily job, and run a missed one after a reboot rather than skipping to tomorrow.
RandomizedDelaySec=1h
Persistent=true

[Install]
WantedBy=timers.target
UNIT

systemctl daemon-reload
systemctl enable --now docker-cleanup.timer

echo
systemctl list-timers docker-cleanup.timer --no-pager
