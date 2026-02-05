#!/usr/bin/env bash
set -euo pipefail

OUT_DIR="${1:-./osrm-data}"
OSM_URL="${OSM_URL:-https://download.geofabrik.de/asia/sri-lanka-latest.osm.pbf}"

mkdir -p "${OUT_DIR}"
OUTPUT_FILE="${OUT_DIR}/$(basename "${OSM_URL}")"

if [[ -f "${OUTPUT_FILE}" ]]; then
  echo "OSM extract already exists: ${OUTPUT_FILE}"
  exit 0
fi

echo "Downloading: ${OSM_URL}"
curl -L --fail --retry 3 --retry-delay 2 -o "${OUTPUT_FILE}" "${OSM_URL}"

echo "Downloaded OSM extract to ${OUTPUT_FILE}"
