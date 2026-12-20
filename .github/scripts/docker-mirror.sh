#!/usr/bin/env bash
# CI only: Docker Hub's images come from Google's mirror of it, mirror.gcr.io,
# which does not count toward Docker Hub's pull limits. Docker asks Docker Hub
# itself for anything the mirror lacks. On 2026-12-16 Docker Hub refused the
# runners for 25 minutes (429, "authentication required"): developer runs died
# at their start and checks went red on code that was fine.
#
# Run it before the job's first pull. It never fails a job: without the mirror,
# pulls go to Docker Hub as before.
#   https://docs.cloud.google.com/artifact-registry/docs/pull-cached-dockerhub-images
set -uo pipefail

MIRROR=https://mirror.gcr.io
CONFIG="${DOCKER_DAEMON_JSON:-/etc/docker/daemon.json}"

[ "${GITHUB_ACTIONS:-}" = true ] || exit 0
if docker info --format '{{.RegistryConfig.Mirrors}}' 2>/dev/null | grep -q "$MIRROR"; then
	exit 0
fi
current="$(sudo cat "$CONFIG" 2>/dev/null || true)"
if next="$(jq --arg m "$MIRROR" '."registry-mirrors" = [ $m ]' <<<"${current:-{\}}")" &&
	printf '%s\n' "$next" | sudo tee "$CONFIG" >/dev/null && sudo systemctl restart docker; then
	echo "Docker Hub mirror: $(docker info --format '{{.RegistryConfig.Mirrors}}')"
else
	echo "::warning::Docker Hub mirror not set up; images come from Docker Hub."
fi
exit 0
