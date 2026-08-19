#!/usr/bin/env bash
# Installs a GitHub Actions self-hosted runner for granam/ajajaj on this server.
#
# Run as root on drdplus.info. Idempotent: safe to re-run.
#
# Needs a registration token, which is short-lived (~1 hour) and must be fetched from
#   https://github.com/granam/ajajaj/settings/actions/runners/new
# then passed in:
#   RUNNER_TOKEN=XXXX bash setup-runner.sh
set -euo pipefail

RUNNER_USER=github-runner
RUNNER_HOME=/home/${RUNNER_USER}
RUNNER_DIR=${RUNNER_HOME}/actions-runner
RUNNER_VERSION=2.336.0
REPO_URL=https://github.com/granam/ajajaj

if [ -z "${RUNNER_TOKEN:-}" ]; then
    echo "RUNNER_TOKEN is required. Get one from ${REPO_URL}/settings/actions/runners/new" >&2
    exit 1
fi

# A dedicated unprivileged user. The runner is not a security boundary, so it must not
# be root: a workflow step runs as this user with whatever it can reach.
id "${RUNNER_USER}" >/dev/null 2>&1 || useradd -m -s /bin/bash \
    -c "GitHub Actions self-hosted runner" "${RUNNER_USER}"

# Docker group membership is effectively root on the host — unavoidable for a runner
# that builds images, and the reason this repo must stay private (a fork PR would
# otherwise run arbitrary code here).
usermod -aG docker "${RUNNER_USER}"

install -d -o "${RUNNER_USER}" -g "${RUNNER_USER}" "${RUNNER_DIR}"

if [ ! -x "${RUNNER_DIR}/config.sh" ]; then
    TARBALL=actions-runner-linux-x64-${RUNNER_VERSION}.tar.gz
    curl -fsSL -o "/tmp/${TARBALL}" \
        "https://github.com/actions/runner/releases/download/v${RUNNER_VERSION}/${TARBALL}"
    tar xzf "/tmp/${TARBALL}" -C "${RUNNER_DIR}"
    chown -R "${RUNNER_USER}:${RUNNER_USER}" "${RUNNER_DIR}"
    rm -f "/tmp/${TARBALL}"
fi

# COMPOSE_PROJECT_NAME is the guard that keeps CI away from production. The live stack
# in /srv/ajajaj is project "ajajaj" with volumes ajajaj_postgres-data and
# ajajaj_valkey-data; a checkout directory also named "ajajaj" would derive that same
# project name, so `docker compose down -v` in CI would delete the production database.
# Setting it in the runner's own environment means a workflow cannot forget it.
#
# DOCKER_BUILDKIT=0 matches the Makefile: BuildKit re-resolves base-image metadata
# against Docker Hub even when every layer is cached locally.
cat > "${RUNNER_DIR}/.env" <<'ENV'
COMPOSE_PROJECT_NAME=ajajaj-ci
COMPOSE_FILE=compose.yaml:compose.ci.yaml
DOCKER_BUILDKIT=0
ENV
chown "${RUNNER_USER}:${RUNNER_USER}" "${RUNNER_DIR}/.env"

if [ ! -f "${RUNNER_DIR}/.runner" ]; then
    su - "${RUNNER_USER}" -c "cd ${RUNNER_DIR} && ./config.sh \
        --url ${REPO_URL} \
        --token ${RUNNER_TOKEN} \
        --name drdplus-info \
        --labels self-hosted,linux,x64,docker \
        --work _work \
        --unattended \
        --replace"
fi

# svc.sh resolves its paths relative to the working directory and refuses to run from
# anywhere else ("Must run from runner root or install is corrupt"), so cd rather than
# calling it by absolute path.
cd "${RUNNER_DIR}"
./svc.sh install "${RUNNER_USER}"
./svc.sh start

echo
echo "Runner installed. Status:"
./svc.sh status || true
