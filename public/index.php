<?php
declare(strict_types=1);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GPS Car Track Analyzer</title>
    <link
        rel="stylesheet"
        href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
        integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY="
        crossorigin=""
    >
    <link rel="stylesheet" href="/assets/styles.css">
</head>
<body>
<div class="app-shell">
    <header class="topbar">
        <h1>GPS Car Track Analyzer</h1>
        <p>Upload Excel GPS logs, remove stop jitter, map-match to roads, and calculate total distance.</p>
    </header>

    <section class="upload-card">
        <form id="upload-form">
            <label for="file-input">Upload GPS XLSX</label>
            <div class="upload-row">
                <input id="file-input" name="file" type="file" accept=".xlsx" required>
                <button id="upload-button" type="submit">Process File</button>
            </div>
            <p class="hint">Required columns: UserID, Longitude, Latitude, UpdatedOn</p>
        </form>
        <div id="form-message" class="message" role="status" aria-live="polite"></div>
    </section>

    <section class="content-grid">
        <aside class="sidebar">
            <h2>Tracks</h2>
            <div id="track-list" class="track-list empty">Upload a file to see tracks.</div>

            <div class="toggles">
                <label>
                    <input id="show-raw-toggle" type="checkbox" checked>
                    Show raw pre-clean path
                </label>
            </div>

            <div id="summary" class="summary hidden">
                <h3>Selected Track</h3>
                <dl>
                    <div><dt>Executive</dt><dd id="sum-exec">-</dd></div>
                    <div><dt>Date</dt><dd id="sum-date">-</dd></div>
                    <div><dt>Distance</dt><dd id="sum-distance">-</dd></div>
                    <div><dt>Raw Points</dt><dd id="sum-raw">-</dd></div>
                    <div><dt>Filtered Points</dt><dd id="sum-filtered">-</dd></div>
                    <div><dt>Matched Points</dt><dd id="sum-matched">-</dd></div>
                </dl>
                <div id="warning-list" class="warnings"></div>
            </div>
        </aside>

        <main class="map-panel">
            <div id="map"></div>
        </main>
    </section>
</div>

<script
    src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
    integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo="
    crossorigin=""
></script>
<script src="/assets/app.js"></script>
</body>
</html>
