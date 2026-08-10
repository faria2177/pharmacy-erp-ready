// Live medicine/barcode search for the POS screen.
// Talks to /api/medicine_search.php and lets the cashier click (or press
// Enter after a barcode scan) to add an item straight into the cart.

document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('medicine-search');
    const resultsList = document.getElementById('search-results');
    if (!input || !resultsList) return;

    const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    let debounceTimer = null;

    input.addEventListener('input', function () {
        clearTimeout(debounceTimer);
        const query = input.value.trim();
        if (query.length < 2) {
            resultsList.innerHTML = '';
            return;
        }
        debounceTimer = setTimeout(() => runSearch(query), 250);
    });

    // Barcode scanners usually behave like fast keyboard input ending in Enter.
    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            clearTimeout(debounceTimer);
            runSearch(input.value.trim(), true);
        }
    });

    function runSearch(query, autoAddIfSingleMatch) {
        if (!query) return;
        fetch('/api/medicine_search.php?q=' + encodeURIComponent(query))
            .then(res => res.json())
            .then(items => {
                if (autoAddIfSingleMatch && items.length === 1) {
                    addToCart(items[0].id);
                    input.value = '';
                    resultsList.innerHTML = '';
                    return;
                }
                renderResults(items);
            })
            .catch(err => console.error('Medicine search failed:', err));
    }

    function renderResults(items) {
        resultsList.innerHTML = '';
        items.forEach(item => {
            const li = document.createElement('li');
            li.textContent = item.name + ' — stock: ' + item.stock + ' — price: ' + item.price;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = 'Add';
            btn.addEventListener('click', () => addToCart(item.id));
            li.appendChild(btn);
            resultsList.appendChild(li);
        });
    }

    function addToCart(medicineId) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.innerHTML =
            '<input type="hidden" name="csrf_token" value="' + csrfToken + '">' +
            '<input type="hidden" name="medicine_id" value="' + medicineId + '">' +
            '<input type="hidden" name="qty" value="1">' +
            '<input type="hidden" name="add_item" value="1">';
        document.body.appendChild(form);
        form.submit();
    }

    // -----------------------------------------------------------------
    // Camera barcode scanning (spec section 14: "Mobile camera barcode
    // scanner যেখানে browser support করে"). Uses the native BarcodeDetector
    // API — supported in Chrome/Edge on Android/desktop, requires HTTPS.
    // Safari/iOS doesn't support it yet, so we detect and fall back to a
    // clear message telling the cashier to type/use a USB scanner instead.
    // -----------------------------------------------------------------
    const scanBtn = document.getElementById('camera-scan-btn');
    const scanContainer = document.getElementById('camera-scan-container');
    const scanVideo = document.getElementById('camera-scan-video');
    const scanStopBtn = document.getElementById('camera-scan-stop');
    const scanStatus = document.getElementById('camera-scan-status');
    let scanStream = null;
    let scanLoopHandle = null;

    if (scanBtn) {
        scanBtn.addEventListener('click', startCameraScan);
        scanStopBtn.addEventListener('click', stopCameraScan);
    }

    async function startCameraScan() {
        if (!('BarcodeDetector' in window)) {
            scanStatus.textContent = 'Camera barcode scanning is not supported in this browser. Please type the barcode, or use a USB scanner.';
            scanContainer.style.display = 'block';
            return;
        }
        if (!window.isSecureContext) {
            scanStatus.textContent = 'Camera scanning requires HTTPS. Please access this site over a secure connection.';
            scanContainer.style.display = 'block';
            return;
        }

        try {
            scanStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
            scanVideo.srcObject = scanStream;
            await scanVideo.play();
            scanContainer.style.display = 'block';
            scanStatus.textContent = 'Point the camera at a barcode...';

            const detector = new BarcodeDetector({ formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39'] });

            const scanFrame = async () => {
                if (!scanStream) return;
                try {
                    const barcodes = await detector.detect(scanVideo);
                    if (barcodes.length > 0) {
                        const value = barcodes[0].rawValue;
                        scanStatus.textContent = 'Found: ' + value;
                        stopCameraScan();
                        input.value = value;
                        runSearch(value, true);
                        return;
                    }
                } catch (err) {
                    console.error('Barcode detection error:', err);
                }
                scanLoopHandle = requestAnimationFrame(scanFrame);
            };
            scanLoopHandle = requestAnimationFrame(scanFrame);
        } catch (err) {
            scanStatus.textContent = 'Could not access camera: ' + err.message;
            scanContainer.style.display = 'block';
        }
    }

    function stopCameraScan() {
        if (scanLoopHandle) cancelAnimationFrame(scanLoopHandle);
        if (scanStream) {
            scanStream.getTracks().forEach(track => track.stop());
            scanStream = null;
        }
        scanContainer.style.display = 'none';
    }
});
