#!/usr/bin/env bash
set -euo pipefail

docker compose --profile prepare run --rm osrm-prepare
