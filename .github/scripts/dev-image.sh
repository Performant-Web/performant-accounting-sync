#!/usr/bin/env bash
# CI helper for the dev-stack workflows: the cm-dev image and a database
# image, present before bin/dev runs, so pulling or building doesn't count
# toward its times.
#
#   .github/scripts/dev-image.sh [SETUP] [DB_IMAGE]
#
# SETUP (default most-common) is pulled at its pin in docker/dev/pins.env.
# This repo has no Dockerfile: it runs Cron Manager's image, so the image is
# always pulled. Only a repo that carries docker/dev/Dockerfile builds it
# when a pull request changes docker/dev/ (other than pins.env: a pin bump
# tests the pinned image), tagged pr-build, with DEV_IMAGE_TAG=pr-build
# written to $GITHUB_ENV so bin/dev runs that build. DB_IMAGE defaults to
# .dev.env's.
set -euo pipefail

"$(dirname "${BASH_SOURCE[0]}")/docker-mirror.sh"

# Three tries: a registry that answers 429 or 5xx once is not a red check.
pull() {
	local try
	for try in 1 2 3; do
		docker pull --quiet "$1" && return 0
		[ "$try" = 3 ] || sleep $((try * 15))
	done
	return 1
}

setup="${1:-most-common}"
db="${2:-$(sed -n 's/^DB_IMAGE=//p' .dev.env)}"
image=ghcr.io/performant-web/cm-dev

git fetch --quiet --depth=1 origin main
if [ -f docker/dev/Dockerfile ] && [ "${GITHUB_EVENT_NAME:-}" = pull_request ] && ! git diff --quiet FETCH_HEAD HEAD -- docker/dev ':(exclude)docker/dev/pins.env'; then
	docker build --quiet -f docker/dev/Dockerfile -t "$image:pr-build" .
	echo "DEV_IMAGE_TAG=pr-build" >>"${GITHUB_ENV:-/dev/null}"
	echo "Built the image from this pull request ($image:pr-build)"
else
	pin="$(awk -F= -v k="$setup" '$1 == k { print $2; exit }' docker/dev/pins.env)"
	[ -n "$pin" ] || {
		echo "No pin for $setup in docker/dev/pins.env" >&2
		exit 1
	}
	start=$(date +%s)
	pull "$image:$pin"
	echo "Pulled $setup ($pin) in $(($(date +%s) - start)) s"
fi
pull "$db"
