# GPS Car-Track Website (PHP + JS + Self-Hosted OSRM)

This app uploads Android GPS `.xlsx` logs, removes stationary jitter/noise, map-matches to roads (car profile), draws the path, and reports distance in kilometers.

## Requirements

- Docker Engine / Docker Desktop (with Docker Compose)
- `curl` (for the OSM download script)

## Features

- Upload `.xlsx` with columns:
  - `UserID`
  - `Longitude`
  - `Latitude`
  - `UpdatedOn`
- Group tracks by `UserID + local day` (`Asia/Colombo` by default)
- Balanced filtering pipeline:
  - Ping-pong jump removal
  - Stationary stop compression
  - Dense local scatter-loop compression (for long stationary GPS drift)
  - Car-speed outlier removal
- OSRM map matching in chunks (for large files)
- Distance output in kilometers (2 decimals)
- Route map + optional raw-path overlay
- API health endpoint

## Project Structure

- `public/index.php` - web UI
- `public/api/upload.php` - upload/process API
- `public/api/health.php` - health API
- `src/` - parser, filtering, matching, geospatial logic
- `config/config.php` - env-driven runtime config
- `docker-compose.yml` - web + OSRM stack
- `scripts/download-osm.sh` - default Sri Lanka extract download
- `scripts/prepare-osrm.sh` - one-time OSRM graph prep

## OSM Data (Required)

The OSRM extract file `sri-lanka-latest.osm.pbf` is required but **not included** in this repository because it exceeds GitHub file size limits. Use the download script to fetch it into `osrm-data/`:

```bash
./scripts/download-osm.sh
```

By default this downloads the Sri Lanka extract from Geofabrik. To use a different country/region, set `OSM_URL` to the `.osm.pbf` for your area (from Geofabrik or another provider) and optionally pass an output directory:

```bash
OSM_URL="https://download.geofabrik.de/asia/india-latest.osm.pbf" ./scripts/download-osm.sh ./osrm-data
```

If you want to use any country, just point `OSM_URL` to that country/region’s `.osm.pbf`, re-run the download, then run `./scripts/prepare-osrm.sh` again to rebuild the OSRM graph for the new map.

## Quick Start

1. Copy env defaults:

```bash
cp .env.example .env
```

If ports are already in use, edit `.env` and change `APP_PORT` / `OSRM_HOST_PORT`.

2. Download the Sri Lanka map extract (not stored in this repo due to GitHub size limits):

```bash
./scripts/download-osm.sh
```

3. Prepare OSRM data (one-time per extract):

```bash
./scripts/prepare-osrm.sh
```

4. Start services:

```bash
docker compose up -d --build
```

5. Open:

- Web: `http://localhost:8080`
- Health: `http://localhost:8080/api/health.php`

## Run Algorithm Tests

```bash
docker compose run --rm web php tests/algorithm_test.php
```

## API

### Upload

`POST /api/upload.php` (`multipart/form-data`)

- field name: `file`
- accepts: `.xlsx`

Response:

```json
{
  "ok": true,
  "tracks": [
    {
      "track_id": "APM0002_2026-02-03",
      "executive_code": "APM0002",
      "date": "2026-02-03",
      "timezone": "Asia/Colombo",
      "stats": {
        "raw_points": 4960,
        "filtered_points": 2478,
        "matched_points": 1800,
        "distance_km": 182.46
      },
      "route_geojson": { "type": "LineString", "coordinates": [] },
      "raw_geojson": { "type": "LineString", "coordinates": [] },
      "start": { "lat": 6.74, "lon": 79.93, "time": "2026-02-03T00:13:08+05:30" },
      "end": { "lat": 6.88, "lon": 79.95, "time": "2026-02-03T23:58:17+05:30" },
      "warnings": []
    }
  ],
  "warnings": []
}
```

### Health

`GET /api/health.php`

Returns app + OSRM connectivity status.

## Config (Environment)

- `APP_TIMEZONE` (default `Asia/Colombo`)
- `OSRM_BASE_URL` (default `http://osrm:5000`)
- `OSRM_MATCH_CHUNK_SIZE` (default `90`)
- `OSRM_MATCH_OVERLAP` (default `10`)
- `OSRM_MATCH_RADIUS_M` (default `80`)
- `CHUNK_OVERLAP_JOIN_TOLERANCE_M` (default `40`)
- `ROAD_BRIDGE_GAP_MIN_M` (default `120`)
- `STOP_RADIUS_M` (default `100`)
- `STOP_MIN_DURATION_S` (default `300`)
- `PINGPONG_RETURN_RADIUS_M` (default `35`)
- `PINGPONG_JUMP_MIN_M` (default `80`)
- `PINGPONG_CYCLE_MAX_S` (default `180`)
- `MAX_CAR_SPEED_KMH` (default `150`)
- `MERGE_DEDUP_TOLERANCE_M` (default `5`)
- `UPLOAD_MAX_MB` (default `20`)
- `OSRM_REQUEST_TIMEOUT_S` (default `15`)

## Notes

- Public OSRM demo servers are not suitable for large day tracks; use self-hosted OSRM from this stack.
- If OSRM matching fails for a chunk, that chunk falls back to filtered raw coordinates and a warning is returned.

## Troubleshooting

- Download script fails or is slow: retry the command, or set a different `OSM_URL` to another Geofabrik mirror/region. Make sure `curl` is available in your PATH.
- `prepare-osrm.sh` fails with missing input: confirm `osrm-data/sri-lanka-latest.osm.pbf` exists and is fully downloaded.
- OSRM container exits during prepare: ensure Docker has enough memory/CPU, then re-run `./scripts/prepare-osrm.sh`.

## Contributing

Issues and pull requests are welcome. For functional changes, please run the tests shown above.
