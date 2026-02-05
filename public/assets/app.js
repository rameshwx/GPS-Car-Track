(() => {
  const form = document.getElementById('upload-form');
  const fileInput = document.getElementById('file-input');
  const uploadButton = document.getElementById('upload-button');
  const formMessage = document.getElementById('form-message');
  const trackList = document.getElementById('track-list');
  const showRawToggle = document.getElementById('show-raw-toggle');
  const summaryEl = document.getElementById('summary');
  const warningList = document.getElementById('warning-list');

  const sumExec = document.getElementById('sum-exec');
  const sumDate = document.getElementById('sum-date');
  const sumDistance = document.getElementById('sum-distance');
  const sumRaw = document.getElementById('sum-raw');
  const sumFiltered = document.getElementById('sum-filtered');
  const sumMatched = document.getElementById('sum-matched');

  const map = L.map('map', {
    zoomControl: true,
    preferCanvas: true,
  }).setView([6.9271, 79.8612], 11);

  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap contributors',
  }).addTo(map);

  let tracks = [];
  let selectedTrackIndex = -1;
  let routeLayer = null;
  let rawLayer = null;
  let startMarker = null;
  let endMarker = null;

  const startIcon = L.divIcon({
    className: 'marker-icon marker-start',
    html: '<span>S</span>',
    iconSize: [24, 24],
    iconAnchor: [12, 12],
  });

  const endIcon = L.divIcon({
    className: 'marker-icon marker-end',
    html: '<span>E</span>',
    iconSize: [24, 24],
    iconAnchor: [12, 12],
  });

  const setMessage = (text, level = 'info') => {
    formMessage.textContent = text;
    formMessage.className = `message ${level}`;
  };

  const clearMapLayers = () => {
    if (routeLayer) {
      map.removeLayer(routeLayer);
      routeLayer = null;
    }
    if (rawLayer) {
      map.removeLayer(rawLayer);
      rawLayer = null;
    }
    if (startMarker) {
      map.removeLayer(startMarker);
      startMarker = null;
    }
    if (endMarker) {
      map.removeLayer(endMarker);
      endMarker = null;
    }
  };

  const coordsToLatLng = (coords) => {
    if (!Array.isArray(coords)) {
      return [];
    }

    return coords
      .filter((c) => Array.isArray(c) && c.length >= 2)
      .map((c) => [Number(c[1]), Number(c[0])])
      .filter((c) => Number.isFinite(c[0]) && Number.isFinite(c[1]));
  };

  const renderWarnings = (warnings) => {
    warningList.innerHTML = '';
    if (!warnings || warnings.length === 0) {
      return;
    }

    const title = document.createElement('h4');
    title.textContent = 'Warnings';
    warningList.appendChild(title);

    const list = document.createElement('ul');
    warnings.forEach((warning) => {
      const item = document.createElement('li');
      item.textContent = warning;
      list.appendChild(item);
    });
    warningList.appendChild(list);
  };

  const drawTrack = (track) => {
    clearMapLayers();

    const cleanedLatLngs = coordsToLatLng(track.route_geojson?.coordinates || []);
    const rawLatLngs = coordsToLatLng(track.raw_geojson?.coordinates || []);

    if (showRawToggle.checked && rawLatLngs.length >= 2) {
      rawLayer = L.polyline(rawLatLngs, {
        color: '#6b7280',
        weight: 3,
        opacity: 0.7,
        dashArray: '8 8',
      }).addTo(map);
    }

    if (cleanedLatLngs.length >= 2) {
      routeLayer = L.polyline(cleanedLatLngs, {
        color: '#0a7ff0',
        weight: 5,
        opacity: 0.9,
      }).addTo(map);
    }

    const start = track.start;
    const end = track.end;
    if (start && Number.isFinite(Number(start.lat)) && Number.isFinite(Number(start.lon))) {
      startMarker = L.marker([Number(start.lat), Number(start.lon)], { icon: startIcon }).addTo(map);
      startMarker.bindTooltip(`Start: ${start.time || ''}`);
    }

    if (end && Number.isFinite(Number(end.lat)) && Number.isFinite(Number(end.lon))) {
      endMarker = L.marker([Number(end.lat), Number(end.lon)], { icon: endIcon }).addTo(map);
      endMarker.bindTooltip(`End: ${end.time || ''}`);
    }

    let bounds = null;
    if (routeLayer) {
      bounds = routeLayer.getBounds();
    } else if (rawLayer) {
      bounds = rawLayer.getBounds();
    }

    if (bounds && bounds.isValid()) {
      map.fitBounds(bounds.pad(0.1));
    }
  };

  const updateSummary = (track) => {
    summaryEl.classList.remove('hidden');
    sumExec.textContent = track.executive_code || '-';
    sumDate.textContent = track.date || '-';
    sumDistance.textContent = `${Number(track.stats?.distance_km || 0).toFixed(2)} km`;
    sumRaw.textContent = String(track.stats?.raw_points ?? '-');
    sumFiltered.textContent = String(track.stats?.filtered_points ?? '-');
    sumMatched.textContent = String(track.stats?.matched_points ?? '-');
    renderWarnings(track.warnings || []);
  };

  const selectTrack = (index) => {
    if (index < 0 || index >= tracks.length) {
      return;
    }

    selectedTrackIndex = index;
    const selected = tracks[index];

    const rows = trackList.querySelectorAll('.track-item');
    rows.forEach((row, rowIndex) => {
      row.classList.toggle('active', rowIndex === index);
    });

    drawTrack(selected);
    updateSummary(selected);
  };

  const renderTrackList = () => {
    trackList.innerHTML = '';

    if (tracks.length === 0) {
      trackList.classList.add('empty');
      trackList.textContent = 'No tracks found in the uploaded file.';
      summaryEl.classList.add('hidden');
      clearMapLayers();
      return;
    }

    trackList.classList.remove('empty');

    tracks.forEach((track, index) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'track-item';
      button.innerHTML = `
        <strong>${track.executive_code}</strong>
        <span>${track.date}</span>
        <span>${Number(track.stats?.distance_km || 0).toFixed(2)} km</span>
      `;
      button.addEventListener('click', () => selectTrack(index));
      trackList.appendChild(button);
    });

    selectTrack(0);
  };

  showRawToggle.addEventListener('change', () => {
    if (selectedTrackIndex >= 0 && selectedTrackIndex < tracks.length) {
      drawTrack(tracks[selectedTrackIndex]);
    }
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();

    const file = fileInput.files?.[0];
    if (!file) {
      setMessage('Please choose an .xlsx file before processing.', 'error');
      return;
    }

    const body = new FormData();
    body.append('file', file);

    uploadButton.disabled = true;
    setMessage('Processing file. This may take some time for large tracks...', 'info');

    try {
      const response = await fetch('/api/upload.php', {
        method: 'POST',
        body,
      });

      const payload = await response.json();
      if (!response.ok || !payload.ok) {
        const message = payload?.error?.message || 'Upload failed.';
        throw new Error(message);
      }

      tracks = Array.isArray(payload.tracks) ? payload.tracks : [];
      renderTrackList();

      const globalWarnings = Array.isArray(payload.warnings) ? payload.warnings : [];
      if (globalWarnings.length > 0) {
        setMessage(`Processed with warnings: ${globalWarnings.join(' | ')}`, 'warning');
      } else {
        setMessage(`Processed successfully. ${tracks.length} track(s) ready.`, 'success');
      }
    } catch (error) {
      tracks = [];
      renderTrackList();
      const message = error instanceof Error ? error.message : 'Unexpected error.';
      setMessage(message, 'error');
    } finally {
      uploadButton.disabled = false;
    }
  });
})();
