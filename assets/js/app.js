// ---------------------------------------------------------------
// Drive sync UI logic. Talks to /api/sync.php (see api/sync.php).
// Shows: current status, last sync time, and a manual "Sync Now" button.
// ---------------------------------------------------------------

let isSyncing = false;

window.addEventListener('online', function () {
    setSyncStatus('Back online, syncing...');
    syncWithDrive();
});

window.addEventListener('offline', function () {
    setSyncStatus('Offline — changes will be saved locally');
});

document.addEventListener('DOMContentLoaded', function () {
    showLastSyncTime();

    const btn = document.getElementById('sync-now-btn');
    if (btn) {
        btn.addEventListener('click', function () {
            syncWithDrive();
        });
    }

    // First sync on page load, if online
    if (navigator.onLine) {
        syncWithDrive();
    } else {
        setSyncStatus('Offline — showing last saved data');
    }
});

function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : null;
}

function setSyncStatus(text) {
    const el = document.getElementById('sync-status');
    if (el) el.innerText = text;
}

function showLastSyncTime() {
    const last = localStorage.getItem('pharmacy_last_sync');
    if (last) setSyncStatus('Last synced: ' + last);
}

function syncWithDrive() {
    if (isSyncing) return; // avoid overlapping requests
    const token = getCsrfToken();
    if (!token) {
        console.error('Sync skipped: no CSRF token found on this page.');
        return;
    }

    isSyncing = true;
    const btn = document.getElementById('sync-now-btn');
    if (btn) btn.disabled = true;
    setSyncStatus('Syncing...');

    fetch('/api/sync.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': token
        }
    })
        .then(response => response.json())
        .then(data => {
            if (data.status === 'success') {
                localStorage.setItem('pharmacy_last_sync', data.time);
                setSyncStatus('Synced at ' + data.time);
            } else if (data.status === 'partial') {
                const failedTables = Object.entries(data.tables || {})
                    .filter(([, v]) => v !== 'ok')
                    .map(([k]) => k)
                    .join(', ');
                setSyncStatus('Synced with issues (' + failedTables + ')');
            } else {
                setSyncStatus('Sync failed — will retry automatically');
            }
        })
        .catch(error => {
            console.error('Sync failed:', error);
            setSyncStatus('Sync failed — check connection');
        })
        .finally(() => {
            isSyncing = false;
            if (btn) btn.disabled = false;
        });
}

// Auto sync every 5 minutes
setInterval(function () {
    if (navigator.onLine) syncWithDrive();
}, 300000);
